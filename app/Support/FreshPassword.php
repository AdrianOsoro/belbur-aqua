<?php

namespace App\Support;

/**
 * For the buttons of the Security page. The password is asked for when the page opens (password.confirm), but the page
 * can stay open for days: without this its buttons went on working after that confirmation had run out.
 */
final class FreshPassword
{
    /** Whether the password was typed recently. When not, send the person to password.confirm; it leads back to the page. */
    public static function confirmed(): bool
    {
        if (now()->getTimestamp() - (int) session('auth.password_confirmed_at', 0) <= (int) config('auth.password_timeout', 10800)) {
            return true;
        }
        session()->put('url.intended', route('security.edit'));

        return false;
    }
}
