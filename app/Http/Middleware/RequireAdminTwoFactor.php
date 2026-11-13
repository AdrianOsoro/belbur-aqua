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
        if (! (bool) config('auth.admin_two_factor') || ! $user instanceof User
            || $request->routeIs(...self::ALLOWED) || ! Staff::permits($user, 'manage') || self::secured($user)) {
            return $next($request);
        }
        if ($request->isMethod('GET')) {
            return redirect()->route('security.edit')->with('two-factor-required', true);
        }
        // Writes too: a page opened before two-factor sign-in was reset could still save changes through
        // Livewire (only page loads were checked). Only the security settings' own components may write.
        if (str_ends_with((string) $request->route()?->getName(), 'livewire.update') && self::onlySettingsComponents($request)) {
            return $next($request);
        }
        abort(403, 'Set up two-factor sign-in on Security settings before making changes.');
    }

    private static function onlySettingsComponents(Request $request): bool
    {
        $components = $request->input('components');
        if (! is_array($components) || $components === []) {
            return false;
        }
        foreach ($components as $component) {
            $snapshot = json_decode((string) data_get($component, 'snapshot', ''), true);
            if (! is_string($name = data_get($snapshot, 'memo.name')) || ! str_starts_with($name, 'pages::settings.')) {
                return false;
            }
        }

        return true;
    }

    public static function secured(User $user): bool
    {
        return $user->hasEnabledTwoFactorAuthentication() || $user->hasPasskeysEnabled();
    }
}
