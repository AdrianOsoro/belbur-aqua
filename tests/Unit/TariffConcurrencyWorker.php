<?php

namespace Tests\TariffConcurrency;

use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\TariffService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

// Shared bootstrap and CLI worker; not a PHPUnit *Test.php file.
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
    $app->beforeBootstrapping(RegisterProviders::class, function ($app) use ($connection) {
        $app->detectEnvironment(fn () => 'testing');
        $app['config']->set('app.env', 'testing');
        $app['config']->set('database.default', 'tariff_concurrency_test');
        $app['config']->set('database.connections', ['tariff_concurrency_test' => $connection]);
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

function brackets(): array
{
    return [
        ['min_consumption' => '0.0000', 'max_consumption' => '3.9999', 'rate_per_m3' => '95.00'],
        ['min_consumption' => '4.0000', 'max_consumption' => null, 'rate_per_m3' => '125.00'],
    ];
}

function emit(array $event): void
{
    echo json_encode($event, JSON_THROW_ON_ERROR)."\n";
    flush();
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require dirname(__DIR__, 2).'/vendor/autoload.php';

    try {
        $request = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
        boot($request['connection']);
        $actor = User::query()->findOrFail($request['actor']);
        if ($actor->name !== $request['marker']) {
            throw new RuntimeException('Worker fixture ownership does not match.');
        }
        $pid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        $name = $request['marker'].' '.$request['label'];
        TariffSchedule::creating(function (TariffSchedule $tariff) use ($name, $pid) {
            // Reaching the insert proves that the service overlap precheck passed.
            if ($tariff->name === $name) {
                emit(['event' => 'prechecked', 'pid' => $pid]);
            }
        });

        // Exercise the service's nested savepoint as well as independent PostgreSQL sessions.
        DB::beginTransaction();
        $result = ['event' => 'done', 'pid' => $pid];
        try {
            $tariff = app(TariffService::class)->create(
                $name, CarbonImmutable::parse($request['from']), CarbonImmutable::parse($request['to']),
                '200.00', 15, brackets(), $actor,
            );
            $result += ['status' => 'created', 'id' => $tariff->id, 'brackets' => $tariff->brackets->count()];
        } catch (ValidationException $exception) {
            $result += [
                'status' => 'rejected', 'errors' => $exception->errors(),
                'transaction_level_after_rejection' => DB::connection()->transactionLevel(),
                'connection_alive' => (int) DB::selectOne('SELECT 1 AS alive')->alive,
            ];
            if (isset($request['recovery'])) {
                $recovery = app(TariffService::class)->create(
                    $request['marker'].' recovery', CarbonImmutable::parse($request['recovery']['from']),
                    CarbonImmutable::parse($request['recovery']['to']), '0.00', 0, brackets(), $actor,
                );
                $result['recovery_id'] = $recovery->id;
                $result['recovery_brackets'] = $recovery->brackets->count();
            }
        }

        if ($request['hold']) {
            if ($result['status'] !== 'created') {
                throw new RuntimeException('Holding worker did not create a tariff.');
            }
            emit(['event' => 'holding', 'pid' => $pid, 'id' => $tariff->id]);
            stream_set_timeout(STDIN, 12);
            $command = trim((string) fgets(STDIN));
            if (! in_array($command, ['commit', 'rollback'], true)) {
                throw new RuntimeException('Timed out or received an invalid transaction release command.');
            }
            if ($command === 'rollback') {
                DB::rollBack();
                $result['status'] = 'rolled_back';
            } else {
                DB::commit();
            }
        } else {
            DB::commit();
        }

        $result['transaction_level'] = DB::connection()->transactionLevel();
        emit($result);
    } catch (Throwable $exception) {
        fwrite(STDERR, get_class($exception).': '.$exception->getMessage()."\n");
        // Process exit releases any remaining transaction even if rollback itself fails.
        exit(1);
    }
}
