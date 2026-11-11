<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;

/**
 * Trusts forwarded client addresses only from the proxies in config('app.trusted_proxies')
 * (TRUSTED_PROXIES). Read from configuration so it still applies when the config is cached.
 */
class TrustProxies extends Middleware
{
    /** @return array<int, string>|string|null */
    protected function proxies()
    {
        $proxies = trim((string) config('app.trusted_proxies', '*'));

        return $proxies === '*' ? '*' : array_values(array_filter(array_map('trim', explode(',', $proxies))));
    }
}
