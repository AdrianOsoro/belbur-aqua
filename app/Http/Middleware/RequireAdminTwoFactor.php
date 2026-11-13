<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Staff;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Administrators can move money and text every customer, so a stolen password alone must not be enough:
 * in production an administrator without two-factor sign-in (an authenticator app code) or a passkey is
 * sent to Security settings to add one before using any other page. Meter agents are not affected.
 * config('auth.admin_two_factor'), ADMIN_TWO_FACTOR_REQUIRED.
 */
class RequireAdminTwoFactor
{
    /** Pages that must stay reachable while setting it up. */
    private const ALLOWED = ['security.edit', 'profile.edit', 'password.confirm', 'password.confirm.store', 'password.confirmation',
        'logout', 'two-factor.*', 'passkey.*', 'well-known.passkeys', 'verification.*'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! (bool) config('auth.admin_two_factor') || ! $user instanceof User || ! $request->isMethod('GET')
            || $request->routeIs(...self::ALLOWED) || ! Staff::permits($user, 'manage') || self::secured($user)) {
            return $next($request);
        }

        return redirect()->route('security.edit')->with('two-factor-required', true);
    }

    public static function secured(User $user): bool
    {
        return $user->hasEnabledTwoFactorAuthentication() || $user->hasPasskeysEnabled();
    }
}
