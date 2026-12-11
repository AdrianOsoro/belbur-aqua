<?php

use App\Http\Middleware\EnsureUserCan;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\KeepOutOfSearchEngines;
use App\Http\Middleware\RequireAdminTwoFactor;
use App\Support\SystemHealth;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Which proxies may report the client's address: config('app.trusted_proxies'), TRUSTED_PROXIES.
        // '*' trusts any caller's X-Forwarded-For; one server behind nginx should use 127.0.0.1.
        $middleware->replace(TrustProxies::class, App\Http\Middleware\TrustProxies::class);

        // Only answer for APP_URL's host (and its subdomains). Without this, a request with a made-up Host header
        // gets password-reset mails whose link points at that host, handing the reset token to whoever runs it.
        // Laravel skips the check in local and testing.
        $middleware->trustHosts();

        $middleware->web(append: [
            KeepOutOfSearchEngines::class,
            EnsureUserIsActive::class,
            RequireAdminTwoFactor::class,
        ]);

        $middleware->alias([
            'ability' => EnsureUserCan::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Also kept in the database, for the System health page and the staff alert text.
        $exceptions->report(fn (Throwable $e) => SystemHealth::record($e));

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
