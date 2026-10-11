<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        // Keep logout available to sessions whose account has been deactivated.
        if ($request->routeIs('logout')) {
            return $next($request);
        }

        if ($user = $request->user()) {
            abort_unless($user->fresh()?->active, 403, 'This account is inactive.');
        }

        // Fortify loads challenged users directly, bypassing the user provider.
        if ($request->routeIs('two-factor.login', 'two-factor.login.store') && $request->session()->has('login.id')) {
            $user = User::query()->whereKey($request->session()->get('login.id'))->first();

            if (! $user?->active) {
                $request->session()->forget(['login.id', 'login.remember']);
                abort(403, 'This account is inactive.');
            }
        }

        return $next($request);
    }
}
