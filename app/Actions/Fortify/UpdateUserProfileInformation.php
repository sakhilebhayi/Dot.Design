<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Support\InfoDotIdentity;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;

class UpdateUserProfileInformation implements UpdatesUserProfileInformation
{
    public const EMAIL_FROM_INFODOT = 'Your email address comes from your InfoDot account. Change it in InfoDot and it updates here the next time you sign in.';

    /**
     * Validate and update the given user's profile information.
     *
     * When InfoDot owns the person's identity (InfoDotIdentity), only the name can change here: the email address is
     * InfoDot's, kept in step at each sign-in (DesignProvisioner::afterSignIn). EA-1 S-01.
     *
     * @param  array<string, mixed>  $input
     */
    public function update(User $user, array $input): void
    {
        $managed = InfoDotIdentity::manages($user);

        Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => $managed ? ['nullable'] : ['required', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'photo' => ['nullable', 'mimes:jpg,jpeg,png', 'max:1024'],
        ])->validateWithBag('updateProfileInformation');

        if ($managed) {
            $asked = mb_strtolower(trim((string) ($input['email'] ?? $user->email)));

            if ($asked !== mb_strtolower((string) $user->email)) {
                throw ValidationException::withMessages(['email' => self::EMAIL_FROM_INFODOT])->errorBag('updateProfileInformation');
            }
        }

        if (isset($input['photo'])) {
            $user->updateProfilePhoto($input['photo']);
        }

        if ($managed) {
            $user->forceFill(['name' => $input['name']])->save();

            return;
        }

        if ($input['email'] !== $user->email &&
            $user instanceof MustVerifyEmail) {
            $this->updateVerifiedUser($user, $input);
        } else {
            $user->forceFill([
                'name' => $input['name'],
                'email' => $input['email'],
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
