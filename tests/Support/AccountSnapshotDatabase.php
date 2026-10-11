<?php

namespace Tests\Support;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use RuntimeException;

final class AccountSnapshotDatabase
{
    public static function configuration(): array
    {
        $env = fn (string $key) => $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        if ($env('APP_ENV') !== 'testing' || $env('DB_CONNECTION') !== 'pgsql'
            || $env('DB_DATABASE') !== 'belbur_aqua_test' || ! empty($env('DB_URL'))
            || ! $env('DB_HOST') || ! $env('DB_PORT') || ! $env('DB_USERNAME')) {
            throw new RuntimeException('Requires explicit APP_ENV=testing, DB_CONNECTION=pgsql, DB_DATABASE=belbur_aqua_test, DB_HOST, DB_PORT, DB_USERNAME and empty DB_URL.');
        }

        return [
            'driver' => 'pgsql', 'url' => null, 'host' => $env('DB_HOST'), 'port' => $env('DB_PORT'),
            'database' => 'belbur_aqua_test', 'username' => $env('DB_USERNAME'),
            'password' => $env('DB_PASSWORD') ?: '', 'charset' => 'utf8', 'prefix' => '',
            'search_path' => 'public', 'sslmode' => 'prefer',
        ];
    }

    public static function boot(array $configuration, int $timeoutSeconds = 20): Application
    {
        if (($configuration['driver'] ?? null) !== 'pgsql'
            || ($configuration['database'] ?? null) !== 'belbur_aqua_test'
            || ! empty($configuration['url']) || isset($configuration['read']) || isset($configuration['write'])
            || ($configuration['prefix'] ?? '') !== '' || ($configuration['search_path'] ?? '') !== 'public'
            || $timeoutSeconds < 1 || $timeoutSeconds > 120) {
            throw new RuntimeException('Refusing a non-explicit belbur_aqua_test PostgreSQL connection.');
        }

        putenv('APP_ENV=testing');
        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';
        Facade::clearResolvedInstances();
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        // Override cached/.env database configuration before any provider can boot.
        $app->beforeBootstrapping(RegisterProviders::class, function ($app) use ($configuration): void {
            $app->detectEnvironment(fn () => 'testing');
            $app['config']->set('app.env', 'testing');

            $app['config']->set('database.default', 'account_snapshot_test');
            $app['config']->set('database.connections', ['account_snapshot_test' => $configuration]);
            $app['config']->set('cache.default', 'array');
            $app['config']->set('session.driver', 'array');
            $app['config']->set('queue.default', 'sync');
            $app['config']->set('logging.default', 'stderr');
            foreach (['pulse', 'telescope', 'nightwatch'] as $observer) {
                $app['config']->set($observer.'.enabled', false);
            }
        });
        $app->make(Kernel::class)->bootstrap();

        DB::statement("SET statement_timeout = '".$timeoutSeconds."s'");
        DB::statement("SET lock_timeout = '5s'");

        if (DB::selectOne('SELECT current_database() AS name')->name !== 'belbur_aqua_test') {
            throw new RuntimeException('Connected database is not belbur_aqua_test.');
        }

        return $app;
    }
}
