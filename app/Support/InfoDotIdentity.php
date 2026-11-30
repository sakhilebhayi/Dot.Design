<?php

namespace App\Support;

use App\Models\User;

/**
 * Whether a person's identity (email address, password, second factor) belongs to InfoDot rather than to this app.
 *
 * True whenever central sign-in is on, and for any account already linked to an InfoDot user. Such a person signs in only
 * through InfoDot, so this app must not let them change their email address here (membership changes and account linking
 * look people up by it, EA-1 S-01), and must not offer password features for a password they never chose (EA-1 S-04).
 */
final class InfoDotIdentity
{
    public static function manages(?User $user): bool
    {
        return (bool) config('dotsso.enabled') || ($user !== null && filled($user->infodot_user_uuid));
    }
}
