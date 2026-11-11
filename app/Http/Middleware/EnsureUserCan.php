<?php

namespace App\Http\Middleware;

use App\Support\Staff;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Route guard by ability (see App\Support\Staff::ABILITIES), re-reading the user on every request. */
class EnsureUserCan
{
    public function handle(Request $request, Closure $next, string $ability): Response
    {
        $user = $request->user()?->fresh();

        if (! $user) {
            abort(401);
        }
        if (! $user->active) {
            abort(403, 'This account is inactive.');
        }
        if (! Staff::permits($user, $ability)) {
            abort(403, 'You are not authorized to access this area.');
        }

        return $next($request);
    }
}
