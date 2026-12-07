<?php

namespace App\Sso;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Http\Middleware\FollowBusinessContext;
use App\Mail\SsoClaimCodeMail;
use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Support\Connect;
use Dot\SsoClient\Contracts\UserProvisioner;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * What the shared sign-in package needs to know about Ehail's users table. Matching rules and the claim flow live in the
 * package; this class only reads and writes users. It never touches a password, two-factor settings or tokens. With Dot
 * Connect switched on (R-81) the person joins the companies InfoDot lists for them after signing in, through the same sync
 * the older sign-in uses; with it off no team membership is touched.
 */
class EhailProvisioner implements UserProvisioner
{
    public function findByUuid(string $uuid): ?Authenticatable
    {
        return User::query()->where('infodot_user_uuid', $uuid)->whereNull('closed_at')->first();
    }

    public function findByEmail(string $email): ?Authenticatable
    {
        return User::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->whereNull('closed_at')->first();
    }

    public function uuidOf(Authenticatable $user): ?string
    {
        return $user instanceof User ? $user->infodot_user_uuid : null;
    }

    public function hasVerifiedEmail(Authenticatable $user): bool
    {
        return $user instanceof User && $user->email_verified_at !== null;
    }

    public function link(Authenticatable $user, string $uuid): void
    {
        $user->forceFill(['infodot_user_uuid' => $uuid])->save();
    }

    public function confirmEmail(Authenticatable $user): void
    {
        if ($user instanceof User && $user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }
    }

    public function create(array $claims): ?Authenticatable
    {
        return app(ProvisionUserFromInfoDot::class)->create($claims['email'], $claims['name'], $claims['sub']);
    }

    public function afterSignIn(Authenticatable $user, array $claims): void
    {
        // The session's `ehail.signed_in_at` (RequireRecentSignIn) and the known-device record are set by the Login event.
        // EA-4 (U-04): the name and email are InfoDot's, and local edits are refused, so InfoDot's current values are
        // copied here at each sign-in. An email another local account already uses is left alone (and logged).
        if (! $user instanceof User || $user->closed_at !== null) {
            return;
        }

        $name = trim((string) ($claims['name'] ?? ''));
        $email = mb_strtolower(trim((string) ($claims['email'] ?? '')));
        $changes = [];

        if ($name !== '' && $name !== $user->name) {
            $changes['name'] = mb_substr($name, 0, 255);
        }

        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && $email !== mb_strtolower((string) $user->email)) {
            if (User::whereRaw('lower(email) = ?', [$email])->whereKeyNot($user->id)->exists()) {
                Log::warning('InfoDot email not copied: another local account uses it.', ['user_id' => $user->id]);
            } else {
                $changes['email'] = $email;
                $changes['email_verified_at'] = now();
            }
        }

        if ($changes !== []) {
            $user->forceFill($changes)->save();
        }

        $this->followBusinessContext($user);
    }

    /**
     * R-81: with Connect on, the companies InfoDot lists are joined now and the person opens in the business they are
     * working in. With Connect off this reads nothing. If InfoDot cannot be asked the sign-in completes as it always
     * did and the person lands where they were; the back office asks again. A person InfoDot has suspended is not
     * signed out here (InfoDot's own sign-in is what refuses them). Someone who signs in again with a trip in progress,
     * or as a driver who is online, is not held up by any of this: InfoDot is not asked and nothing is changed for
     * them now; the back office or InfoDot's next event does it once they are off duty. No ride, payment, earning,
     * vehicle or driver record is read or changed by this.
     */
    private function followBusinessContext(User $user): void
    {
        if (blank($user->infodot_user_uuid) || ! Connect::enabled() || FollowBusinessContext::onDuty($user)) {
            return;
        }

        try {
            app(FollowInfoDotContext::class)($user, atSignIn: true);
            $user->unsetRelation('currentTeam');
        } catch (ConnectUnavailable $e) {
            Log::warning('Dot Connect: the business context could not be read at sign-in.', ['reason' => $e->reason]);
        }
    }

    public function sendClaimCode(Authenticatable $user, string $code, int $minutes): void
    {
        Mail::to($user->email)->send(new SsoClaimCodeMail($user->name, $code, $minutes));
    }
}
