<?php

namespace Tests\ServiceFeePaymentIdempotency;

use App\Models\ServiceFee;
use App\Models\User;
use App\Services\ServiceFeeService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

// Shared, test-only bootstrap and independent CLI worker; no migrations or schema resets.
function boot(array $connection): Application
{
    if (($connection['driver'] ?? null) !== 'pgsql'
        || ($connection['database'] ?? null) !== 'belbur_aqua_test'
        || ($connection['search_path'] ?? null) !== 'public'
        || ! empty($connection['url']) || isset($connection['read']) || isset($connection['write'])) {
        throw new RuntimeException('Only an explicit belbur_aqua_test PostgreSQL connection is allowed.');
    }

    putenv('APP_ENV=testing');
    $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';
    Facade::clearResolvedInstances();
    $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
    // Override cached/.env connections before any provider can use them.
    $app->beforeBootstrapping(RegisterProviders::class, function ($app) use ($connection) {
        $app->detectEnvironment(fn () => 'testing');
        $app['config']->set('app.env', 'testing');
        $app['config']->set('database.default', 'service_fee_idempotency_test');
        $app['config']->set('database.connections', ['service_fee_idempotency_test' => $connection]);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('session.driver', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('logging.default', 'stderr');
    });
    $app->make(Kernel::class)->bootstrap();
    DB::statement("SET statement_timeout = '10s'");
    DB::statement("SET lock_timeout = '8s'");
    if (DB::selectOne('SELECT current_database() AS name')->name !== 'belbur_aqua_test') {
        throw new RuntimeException('Refusing a non-test database.');
    }
    if (! Schema::hasColumns('payment_allocations', ['service_fee_id'])) {
        throw new RuntimeException('Apply the service fee payment operation-key migration before running these workers.');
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
        stream_set_timeout(STDIN, 10);
        $request = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
        boot($request['connection']);
        $fee = ServiceFee::query()->findOrFail($request['fee']);
        $owner = DB::table('connections')->where('id', $fee->connection_id)->value('customer_id');
        if ((int) $owner !== $request['customer']
            || DB::table('customers')->where('id', $owner)->value('name') !== $request['marker']
            || DB::table('users')->where('id', $request['actor'])->value('name') !== $request['marker']
            || (int) $fee->created_by !== $request['actor']) {
            throw new RuntimeException('Worker fixture ownership does not match.');
        }
        $actor = User::query()->findOrFail($request['actor']);
        $pid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        $held = false;
        DB::listen(function (QueryExecuted $query) use ($request, $pid, &$held): void {
            if ($request['hold'] && ! $held && str_starts_with(strtolower(trim($query->sql)), 'insert into "payments"')) {
                $held = true;
                // Pause with an uncommitted unique-key insert, not merely before the service call.
                emit(['event' => 'inserted', 'pid' => $pid, 'level' => DB::connection()->transactionLevel()]);
                if (trim((string) fgets(STDIN)) !== 'release') {
                    throw new RuntimeException('Worker aborted or timed out before committing its payment.');
                }
            }
        });
        $arguments = [
            'serviceFee' => $fee, 'amount' => $request['hold'] ? '0.295' : '0.3000',
            'paymentDate' => CarbonImmutable::parse('2026-10-12'), 'method' => 'CASH', 'recordedBy' => $actor,
            'transactionReference' => 'REF', 'notes' => $request['marker'], 'operationKey' => $request['key'],
        ];
        $service = app(ServiceFeeService::class);
        emit(['event' => 'attempting', 'pid' => $pid]);
        try {
            $payment = $service->recordPayment(...$arguments);
            DB::connection()->enableQueryLog();
            DB::connection()->flushQueryLog();
            try {
                $retry = $service->recordPayment(...$arguments);
                $writes = array_filter(DB::connection()->getQueryLog(), fn ($query) => preg_match('/^\s*(insert|update|delete)\b/i', $query['query']));
            } finally {
                DB::connection()->disableQueryLog();
                DB::connection()->flushQueryLog();
            }
            $result = ['outcome' => 'recorded', 'payment_id' => $payment->id, 'retry_id' => $retry->id,
                'amount' => $payment->amount, 'retry_writes' => count($writes), 'recovery_id' => null];
        } catch (ValidationException $exception) {
            if (! str_contains($exception->getMessage(), 'already used for a different request')) {
                throw $exception;
            }
            // PostgreSQL rejects all further SQL in a failed transaction until it is rolled back.
            $level = DB::connection()->transactionLevel();
            $probe = (int) DB::selectOne('SELECT 1 AS value')->value;
            if ($level !== 0 || $probe !== 1) {
                throw new RuntimeException('The conflicting operation leaked a failed SQL transaction.');
            }
            $arguments['operationKey'] = $request['recovery_key'];
            // A deliberately different payment that reuses the first one's receipt number.
            $arguments['allowRepeatedReference'] = true;
            $recovery = $service->recordPayment(...$arguments);
            $result = ['outcome' => 'conflict', 'payment_id' => null, 'recovery_id' => $recovery->id,
                'conflict_level' => $level, 'conflict_probe' => $probe];
        }
        emit(array_merge($result, ['event' => 'done', 'pid' => $pid,
            'level' => DB::connection()->transactionLevel(), 'probe' => (int) DB::selectOne('SELECT 1 AS value')->value]));
        DB::disconnect();
    } catch (Throwable $exception) {
        fwrite(STDERR, get_class($exception).': '.$exception->getMessage()."\n");
        exit(1);
    }
}
