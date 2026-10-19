<?php

namespace Tests\IdentityExecutionWorker;

use App\Imports\Customers\CustomerIdentityExecution;
use App\Models\CustomerIdentityApproval;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use RuntimeException;
use Throwable;

function emit(array $event): void
{
    echo json_encode($event, JSON_THROW_ON_ERROR)."\n";
    flush();
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require dirname(__DIR__, 2).'/vendor/autoload.php';
    try {
        stream_set_timeout(STDIN, 15);
        $request = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
        $connection = $request['connection'];
        if (($connection['driver'] ?? '') !== 'pgsql' || ($connection['database'] ?? '') !== 'belbur_aqua_test'
            || ($connection['host'] ?? '') !== '127.0.0.1' || (string) ($connection['port'] ?? '') === '5432'
            || ! empty($connection['url']) || getenv('BELBUR_ISOLATED_ROOT') !== dirname(__DIR__, 2)) {
            throw new RuntimeException('Worker requires the owned isolated test database.');
        }
        Facade::clearResolvedInstances();
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $app->beforeBootstrapping(RegisterProviders::class, function ($app) use ($connection): void {
            $app->detectEnvironment(fn () => 'testing');
            $app['config']->set('app.env', 'testing');
            $app['config']->set('database.default', 'identity_execution_test');
            $app['config']->set('database.connections', ['identity_execution_test' => $connection]);
            $app['config']->set('customer-imports.identity_execution_enabled', true);
            $app['config']->set('cache.default', 'array');
            $app['config']->set('session.driver', 'array');
            $app['config']->set('logging.default', 'stderr');
        });
        $app->make(Kernel::class)->bootstrap();
        DB::statement("SET statement_timeout = '15s'");
        DB::statement("SET lock_timeout = '12s'");
        if (DB::selectOne('SELECT current_database() AS name')->name !== 'belbur_aqua_test') {
            throw new RuntimeException('Unexpected worker database.');
        }
        $approval = CustomerIdentityApproval::query()->findOrFail($request['approval']);
        $actor = User::query()->findOrFail($request['actor']);
        if ($actor->name !== $request['marker'] || $approval->approved_by !== $actor->id) {
            throw new RuntimeException('Synthetic worker ownership does not match.');
        }
        $pid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        $held = false;
        DB::listen(function (QueryExecuted $query) use ($request, $pid, &$held): void {
            $sql = strtolower($query->sql);
            $matches = ($request['pause'] === 'created' && str_starts_with($sql, 'insert into "customers"'))
                || ($request['pause'] === 'checked' && str_starts_with($sql, 'select') && str_contains($sql, 'from "customers"')
                    && str_contains($sql, '"legacy_customer_id" =') && str_contains($sql, 'for update'));
            if (! $held && $matches) {
                $held = true;
                emit(['event' => 'held', 'pid' => $pid, 'level' => DB::connection()->transactionLevel()]);
                if (trim((string) fgets(STDIN)) !== 'release') {
                    throw new RuntimeException('Synthetic worker interrupted before commit.');
                }
            }
        });
        emit(['event' => 'attempting', 'pid' => $pid]);
        $counts = app(CustomerIdentityExecution::class)->execute($approval, $actor, 1);
        emit(['event' => 'done', 'pid' => $pid, 'counts' => $counts,
            'level' => DB::connection()->transactionLevel(), 'probe' => (int) DB::selectOne('SELECT 1 AS value')->value]);
        DB::disconnect();
    } catch (Throwable $exception) {
        fwrite(STDERR, $exception::class.': synthetic worker failed; SQLSTATE '.($exception instanceof QueryException ? ($exception->errorInfo[0] ?? 'unknown') : 'not-sql')."\n");
        exit(1);
    }
}
