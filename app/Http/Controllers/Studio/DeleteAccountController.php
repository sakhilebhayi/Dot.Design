<?php

namespace App\Http\Controllers\Studio;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Contracts\DeletesUsers;

/**
 * "Delete my account" (EA-1 D-01, POPIA s24). Jetstream's own form asks for a password, which a person who signs in through
 * InfoDot never chose, so this one is confirmed by typing the account's email address instead. The deletion itself is the
 * existing DeleteUser action (AccountErasure decides what is removed, transferred or anonymised, and refuses while the
 * person owns a workspace that has other people in it).
 */
class DeleteAccountController extends StudioController
{
    public function destroy(Request $request, DeletesUsers $deleter): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $request->validate(['confirm_email' => ['required', 'string', 'max:255']]);

        if (mb_strtolower(trim((string) $request->input('confirm_email'))) !== mb_strtolower((string) $user->email)) {
            throw ValidationException::withMessages(['confirm_email' => __('That is not the email address of this account.')])
                ->redirectTo(route('profile.show').'#delete-account');
        }

        try {
            // A fresh copy: logout below cycles the remember token on the guard's own instance, and saving an instance
            // that was just deleted would insert the row again.
            $deleter->delete($user->fresh());
        } catch (ValidationException $e) {
            // AccountErasure refuses while the person owns a workspace with other members; say so on the same field.
            throw ValidationException::withMessages(['confirm_email' => collect($e->errors())->flatten()->first()])
                ->redirectTo(route('profile.show').'#delete-account');
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/')->with('status', __('Your Dot.Design account has been deleted.'));
    }
}
