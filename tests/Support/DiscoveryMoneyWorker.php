<?php

// Independent service caller for new discovery races; accepts only an explicit test connection.
require dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Models\Customer;
use App\Models\MpesaTransaction;
use App\Models\User;
use App\Mpesa\MpesaPayments;
use App\Services\CashDepositService;
use App\Services\PaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccountSnapshotDatabase;

function discoveryMoneyEmit(array $event): void
{
    echo json_encode($event, JSON_THROW_ON_ERROR)."\n";
    flush();
}

try {
    stream_set_timeout(STDIN, 20);
    $request = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
    AccountSnapshotDatabase::boot($request['connection']);
    DB::statement("SET lock_timeout = '15s'");
    config(['sms.send.payment_received' => false]);
    if (DB::table('users')->where('id', $request['actor'])->value('name') !== $request['marker']) {
        throw new RuntimeException('Fixture actor identity mismatch.');
    }
    foreach ($request['customers'] as $customer) {
        if (DB::table('customers')->where('id', $customer)->value('name') !== $request['marker']) {
            throw new RuntimeException('Fixture customer identity mismatch.');
        }
    }
    $pid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
    $actor = User::query()->findOrFail($request['actor']);
    $held = false;
    if ($request['mode'] === 'cash') {
        DB::connection()->beforeExecuting(function (string $sql) use ($pid, &$held): void {
            if (! $held && str_starts_with(strtolower(trim($sql)), 'insert into "cash_deposits"')) {
                $held = true;
                discoveryMoneyEmit(['event' => 'validated', 'pid' => $pid, 'transaction_level' => DB::connection()->transactionLevel()]);
                if (trim((string) fgets(STDIN)) !== 'release') {
                    throw new RuntimeException('Deposit barrier was not released.');
                }
            }
        });
    } elseif ($request['mode'] === 'split') {
        DB::listen(function (QueryExecuted $query) use ($pid, &$held): void {
            if (! $held && str_starts_with(strtolower(trim($query->sql)), 'insert into "payments"')) {
                $held = true;
                discoveryMoneyEmit(['event' => 'first_share_inserted', 'pid' => $pid, 'transaction_level' => DB::connection()->transactionLevel()]);
                if (trim((string) fgets(STDIN)) !== 'release') {
                    throw new RuntimeException('Split barrier was not released.');
                }
            }
        });
    } elseif ($request['mode'] === 'same_ref') {
        DB::connection()->beforeExecuting(function (string $sql) use ($pid, &$held): void {
            if (! $held && str_contains(strtolower($sql), 'pg_advisory_xact_lock')) {
                $held = true;
                discoveryMoneyEmit(['event' => 'reference_attempt', 'pid' => $pid]);
            }
        });
    }
    try {
        if ($request['mode'] === 'cash') {
            discoveryMoneyEmit(['event' => 'cash_attempt', 'pid' => $pid]);
            $id = app(CashDepositService::class)->record(CarbonImmutable::parse('2026-11-12'), '800.00', $request['marker'].'-'.$request['index'], $actor);
        } elseif ($request['mode'] === 'split') {
            $id = app(MpesaPayments::class)->split(MpesaTransaction::query()->findOrFail($request['receipt']), [
                ['customer' => Customer::query()->findOrFail($request['customers'][0]), 'amount' => '400.00'],
                ['customer' => Customer::query()->findOrFail($request['customers'][1]), 'amount' => '600.00'],
            ], $actor)->id;
        } else {
            $id = app(PaymentService::class)->recordAndAllocate(Customer::query()->findOrFail($request['customers'][1]), null, '50.00', 'MPESA', CarbonImmutable::parse('2026-11-12'), $actor, $request['code'], allowRepeatedReference: true)->id;
        }
        discoveryMoneyEmit(['event' => 'done', 'pid' => $pid, 'outcome' => 'recorded', 'id' => $id]);
    } catch (Throwable $exception) {
        discoveryMoneyEmit(['event' => 'done', 'pid' => $pid, 'outcome' => 'error', 'exception' => $exception::class,
            'sqlstate' => $exception instanceof QueryException ? ($exception->errorInfo[0] ?? null) : null,
            'message' => $exception->getMessage()]);
    }
    DB::disconnect();
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage()."\n");
    exit(1);
}
