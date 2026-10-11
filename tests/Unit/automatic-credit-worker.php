<?php

// Shared bootstrap and CLI worker; deliberately not a PHPUnit *Test.php file.

namespace Tests\AutomaticCreditPostgres;

use App\Models\Bill;
use App\Services\PaymentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use RuntimeException;

function boot(array $connection): Application
{
    if (($connection['driver'] ?? null) !== 'pgsql'
        || ($connection['database'] ?? null) !== 'belbur_aqua_test'
        || ! empty($connection['url']) || isset($connection['read']) || isset($connection['write'])) {
        throw new RuntimeException('Refusing anything except an explicit belbur_aqua_test PostgreSQL connection.');
    }

    putenv('APP_ENV=testing');
    $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';
    Facade::clearResolvedInstances();
    $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
    // Replace all connections before providers boot, including when config is cached.
    $app->beforeBootstrapping(RegisterProviders::class, function ($app) use ($connection) {
        $app->detectEnvironment(fn () => 'testing');
        $app['config']->set('app.env', 'testing');
        $app['config']->set('database.default', 'automatic_credit_test');
        $app['config']->set('database.connections', ['automatic_credit_test' => $connection]);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('session.driver', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('logging.default', 'stderr');
    });
    $app->make(Kernel::class)->bootstrap();
    DB::statement("SET statement_timeout = '10s'");
    DB::statement("SET lock_timeout = '8s'");
    if (DB::selectOne('SELECT current_database() AS name')->name !== 'belbur_aqua_test') {
        throw new RuntimeException('Connected database is not belbur_aqua_test.');
    }

    return $app;
}

function emit(array $event): void
{
    echo json_encode($event, JSON_THROW_ON_ERROR)."\n";
    flush();
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require dirname(__DIR__, 2).'/vendor/autoload.php';
    try {
        $request = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
        boot($request['connection']);
        $bill = Bill::query()->findOrFail($request['bill']);
        $owner = DB::table('connections')->where('id', $bill->connection_id)->value('customer_id');
        if ((int) $owner !== $request['customer']
            || DB::table('customers')->where('id', $owner)->value('name') !== $request['marker']) {
            throw new RuntimeException('Worker fixture ownership does not match.');
        }
        $pid = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        $held = false;
        DB::listen(function (QueryExecuted $query) use ($request, $pid, &$held) {
            if ($request['hold'] && ! $held && str_contains($query->sql, '"customers"')
                && str_contains(strtolower($query->sql), 'for update')) {
                $held = true;
                emit(['event' => 'locked', 'pid' => $pid]);
                stream_set_timeout(STDIN, 10);
                if (trim((string) fgets(STDIN)) !== 'release') {
                    throw new RuntimeException('Timed out waiting to release customer lock.');
                }
            }
        });
        emit(['event' => 'attempting', 'pid' => $pid]);
        $applied = app(PaymentService::class)->applyAvailableCredit($bill);
        $before = DB::table('payment_allocation_operations')->whereIn('payment_allocation_id',
            DB::table('payment_allocations')->where('bill_id', $bill->id)->select('id'))->count();
        DB::connection()->enableQueryLog();
        $retry = app(PaymentService::class)->applyAvailableCredit($bill);
        $writes = array_filter(DB::connection()->getQueryLog(), fn ($query) => preg_match('/^\s*(insert|update|delete)\b/i', $query['query']));
        DB::connection()->disableQueryLog();
        emit(['event' => 'done', 'pid' => $pid, 'applied' => $applied, 'retry' => $retry,
            'retry_writes' => count($writes), 'operations' => $before]);
    } catch (\Throwable $exception) {
        fwrite(STDERR, get_class($exception).': '.$exception->getMessage()."\n");
        exit(1);
    }
}
