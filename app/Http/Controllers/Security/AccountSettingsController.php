<?php

namespace App\Http\Controllers\Security;

use App\Actions\Jetstream\DeleteUser;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\DriverProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * "Account and sign-in" for people who sign in through InfoDot (EA-4; findings U-01, D-04).
 *
 * Jetstream's profile page asks for a local password to change a password, turn on two-step sign-in, sign out other
 * devices or delete the account, and InfoDot-provisioned accounts have no password of their own. Here the identity is
 * shown as InfoDot's, and the two account actions that matter stand behind the recent-sign-in gate instead
 * (ehail.recent-auth: a fresh InfoDot sign-in satisfies it).
 */
class AccountSettingsController extends Controller
{
    public function show(Request $request): View
    {
        $user = $request->user();
        $current = $request->session()->getId();

        $devices = config('session.driver') === 'database'
            ? DB::table((string) config('session.table', 'sessions'))->where('user_id', $user->id)
                ->orderByDesc('last_activity')->limit(20)->get(['id', 'ip_address', 'user_agent', 'last_activity'])
                ->map(fn ($s) => [
                    'current' => $s->id === $current,
                    'browser' => self::describe((string) $s->user_agent),
                    'last_active' => now()->setTimestamp((int) $s->last_activity),
                ])
            : collect();

        return view('account.settings', [
            'user' => $user,
            'devices' => $devices,
            'infodotUrl' => rtrim((string) config('ecosystem.platforms.infodot.url', 'https://infodot.co.za'), '/'),
            'driver' => DriverProfile::withoutGlobalScope('user')->where('user_id', $user->id)->exists(),
        ]);
    }

    public function signOutOthers(Request $request): RedirectResponse
    {
        $user = $request->user();
        $ended = config('session.driver') === 'database'
            ? DB::table((string) config('session.table', 'sessions'))->where('user_id', $user->id)->where('id', '!=', $request->session()->getId())->delete()
            : 0;

        AuditLog::record('account.signed_out_other_devices', $user, $user, ['sessions' => $ended]);

        return redirect()->route('account.settings')->with('status', $ended === 1 ? 'Signed out 1 other device.' : "Signed out {$ended} other devices.");
    }

    public function close(Request $request, DeleteUser $deleter): RedirectResponse
    {
        $request->validate(['confirm' => ['required', 'string']]);

        if (mb_strtoupper(trim((string) $request->input('confirm'))) !== 'CLOSE') {
            throw ValidationException::withMessages(['confirm' => 'Type CLOSE to confirm.']);
        }

        // Refuses while a ride is under way (AccountClosure::assertClosable): the message says why.
        try {
            // A fresh copy, as Jetstream does: logging out saves the guard's user (remember token), and saving the very
            // instance that was just deleted would insert the account again.
            $deleter->delete($request->user()->fresh());
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['confirm' => collect($e->errors())->flatten()->first() ?? 'Your account could not be closed.']);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/')->with('status', 'Your Dot.Ehail account is closed. A confirmation is on its way to your email.');
    }

    private static function describe(string $agent): string
    {
        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($agent, 'Chrome/') => 'Chrome',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Safari/') => 'Safari',
            default => 'A browser',
        };
        $os = match (true) {
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'iPhone') || str_contains($agent, 'iPad') => 'iOS',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS') => 'macOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };

        return $os ? "{$browser} on {$os}" : $browser;
    }
}
