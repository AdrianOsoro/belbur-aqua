<?php

// CLI-only writer: explicit test connection and UUID ownership, never a test discovery file.

use Illuminate\Support\Facades\DB;
use Tests\Support\AccountSnapshotDatabase;

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

require dirname(__DIR__, 2).'/vendor/autoload.php';

function accountSnapshotEmit(array $event): void
{
    echo json_encode($event, JSON_THROW_ON_ERROR)."\n";
    flush();
}

try {
    stream_set_timeout(STDIN, 12);
    $request = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
    AccountSnapshotDatabase::boot($request['configuration']);
    $owner = DB::table('customers')->where('id', $request['customer'])->first();
    $actor = DB::table('users')->where('id', $request['actor'])->first();
    $billOwner = DB::table('bills')->join('connections', 'connections.id', '=', 'bills.connection_id')
        ->where('bills.id', $request['bill'])->value('connections.customer_id');
    $paymentOwner = DB::table('payments')->where('id', $request['payment'])->value('customer_id');
    $allocation = DB::table('payment_allocations')->where('id', $request['allocation'])->first();
    if (! str_starts_with($request['marker'], 'AS-') || $owner?->name !== $request['marker']
        || $actor?->name !== $request['marker'] || (int) $billOwner !== $request['customer']
        || (int) $paymentOwner !== $request['customer'] || (int) $allocation?->bill_id !== $request['bill']
        || (int) $allocation?->payment_id !== $request['payment']) {
        throw new RuntimeException('Writer fixture ownership mismatch.');
    }
    $pid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
    accountSnapshotEmit(['event' => 'ready', 'pid' => $pid]);
    if (trim((string) fgets(STDIN)) !== 'commit') {
        throw new RuntimeException('Writer timed out waiting for the scheduled commit.');
    }
    DB::transaction(function () use ($request): void {
        DB::table('bills')->where('id', $request['bill'])->update(['total_charges' => '30.00']);
        DB::table('payments')->where('id', $request['payment'])->update(['amount' => '7.00']);
        DB::table('payment_allocations')->where('id', $request['allocation'])->update(['amount' => '5.00']);
        foreach ([['DEBIT_ADJUSTMENT', '4.00', '1990-01-01'], ['CREDIT_ADJUSTMENT', '3.00', '1989-01-01']] as [$type, $amount, $date]) {
            DB::table('account_adjustments')->insert([
                'customer_id' => $request['customer'], 'type' => $type, 'amount' => $amount,
                'adjustment_date' => $date, 'reason' => $request['marker'], 'created_by' => $request['actor'],
                'created_at' => '2029-01-01 10:00:00', 'updated_at' => '2029-01-01 10:00:00',
            ]);
        }
    });
    accountSnapshotEmit(['event' => 'committed', 'pid' => $pid]);
} catch (Throwable $exception) {
    fwrite(STDERR, get_class($exception).': '.$exception->getMessage()."\n");
    exit(1);
}
