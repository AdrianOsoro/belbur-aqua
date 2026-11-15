<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A staff-only system: no page, download or printout should appear in search results. robots.txt asks crawlers
 * not to visit; this header tells any that do (or follow a shared link) not to list what they find.
 */
class KeepOutOfSearchEngines
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
