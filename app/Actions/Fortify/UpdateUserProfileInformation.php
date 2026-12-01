<?php

namespace App\Actions\Fortify;

use App\Models\User;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;

class UpdateUserProfileInformation implements UpdatesUserProfileInformation
{
    /**
     * Validate and update the given user's profile information.
     *
     * @param  array<string, mixed>  $input
     */
    public function update(User $user, array $input): void
    {
        Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'photo' => ['nullable', 'mimes:jpg,jpeg,png', 'max:1024'],
        ])->validateWithBag('updateProfileInformation');

        // Under InfoDot sign-in the name and email are InfoDot's: a local change would drift from the identity and
        // clear the verified address that business invitations rely on (EA-4, U-04). The photo stays local.
        if (config('dotsso.enabled') && $user->infodot_user_uuid !== null
            && ($input['name'] !== $user->name || strtolower((string) $input['email']) !== strtolower((string) $user->email))) {
            throw ValidationException::withMessages(['email' => 'Your name and email come from InfoDot. Change them there; Dot.Ehail picks them up the next time you sign in.'])
                ->errorBag('updateProfileInformation');
        }

        if (isset($input['photo'])) {
            $user->updateProfilePhoto($input['photo']);
        }

        if ($input['email'] !== $user->email &&
            $user instanceof MustVerifyEmail) {
            $this->updateVerifiedUser($user, $input);
        } else {
            // A changed address is no longer proven (R-46 security S-01): email ownership gates business
            // invitations matched by email and InfoDot sign-in matching, so the proof is cleared with the change.
            $user->forceFill([
                'name' => $input['name'],
                'email' => $input['email'],
                'email_verified_at' => strtolower((string) $input['email']) === strtolower((string) $user->email) ? $user->email_verified_at : null,
            ])->save();
        }
    }

    /**
     * Update the given verified user's profile information.
     *
     * @param  array<string, string>  $input
     */
    protected function updateVerifiedUser(User $user, array $input): void
    {
        $user->forceFill([
            'name' => $input['name'],
            'email' => $input['email'],
            'email_verified_at' => null,
        ])->save();

        $user->sendEmailVerificationNotification();
    }
}
