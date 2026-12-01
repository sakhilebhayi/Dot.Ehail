<?php

namespace App\Sso;

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Mail\SsoClaimCodeMail;
use App\Models\User;
use Dot\SsoClient\Contracts\UserProvisioner;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * What the shared sign-in package needs to know about Ehail's users table. Matching rules and the claim flow live in the
 * package; this class only reads and writes users. It never touches a password, a team membership, two-factor settings
 * or tokens.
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
    }

    public function sendClaimCode(Authenticatable $user, string $code, int $minutes): void
    {
        Mail::to($user->email)->send(new SsoClaimCodeMail($user->name, $code, $minutes));
    }
}
