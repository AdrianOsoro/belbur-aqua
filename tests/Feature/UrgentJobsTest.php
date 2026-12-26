<?php

use App\Health\DataHealthScanner;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\DataHealthAcknowledgement;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\Payment;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\ConnectionChangeService;
use App\Services\ConnectionStatusService;
use App\Services\ReadingService;
use App\Services\UrgentJobs;
use App\Services\WorkOrderService;
use App\Support\Staff;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-26 09:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->tariff = TariffSchedule::create(['name' => 'T', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $this->tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $this->meter = function (string $n, string $openedOn = '2026-12-02'): MeterInstallation {
        $customer = Customer::create(['customer_number' => 'UJ-'.$n, 'name' => 'Urgent '.$n, 'status' => 'ACTIVE', 'phone' => '0714'.str_pad($n, 6, '0', STR_PAD_LEFT)]);
        $connection = Connection::create(['connection_number' => 'UJ-CON-'.$n, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => $openedOn]);

        return MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'UJ-M-'.$n, 'status' => 'INSTALLED'])->id,
            'installed_at' => $openedOn, 'initial_reading' => '0', 'initial_reading_on' => $openedOn, 'created_by' => $this->admin->id]);
    };
    $this->pay = fn (MeterInstallation $m, string $number, string $reference): Payment => Payment::create(['payment_number' => $number, 'customer_id' => $m->connection->customer_id,
        'amount' => '10.00', 'method' => 'MPESA', 'paid_at' => now(), 'recorded_by' => $this->admin->id, 'transaction_reference' => $reference]);
    $this->scan = function (): void {
        app(UrgentJobs::class)->sync(app(DataHealthScanner::class)->run(app(DataHealthScanner::class)->request())->refresh());
        $this->travel(1)->minutes();
    };
    $this->open = fn () => WorkOrder::query()->open()->where('source', 'like', 'health:%')->get();
});

it('closes the job as soon as Data health shows the problem gone, without waiting for the night', function () {
    $meter = ($this->meter)('1');
    ($this->pay)($meter, 'UJ-P1', 'QK7HX2LP9A');
    $second = ($this->pay)($meter, 'UJ-P2', 'QK7HX2LP9A');
    ($this->scan)();
    $job = ($this->open)()->sole();

    $second->forceFill(['reversed_at' => now(), 'reversed_by' => $this->admin->id, 'reversal_reason' => 'Entered twice'])->save();
    app(DataHealthScanner::class)->refresh();
    expect($job->fresh()->status)->toBe('DONE');
});

it('raises one urgent job for a payment entered twice, once, and closes it when it is put right', function () {
    $meter = ($this->meter)('1');
    ($this->pay)($meter, 'UJ-P1', 'QK7HX2LP9A');
    $second = ($this->pay)($meter, 'UJ-P2', 'QK7HX2LP9A');
    Customer::create(['customer_number' => 'UJ-9', 'name' => 'No phone', 'status' => 'ACTIVE']); // to review, not urgent

    ($this->scan)();
    ($this->scan)();
    $job = ($this->open)()->sole();
    expect($job->priority)->toBe('URGENT')->and($job->type)->toBe('BILLING_QUERY')->and($job->customer_id)->toBe($meter->connection->customer_id)
        ->and($job->title)->toContain('Same payment reference recorded twice');

    $second->forceFill(['reversed_at' => now(), 'reversed_by' => $this->admin->id, 'reversal_reason' => 'Entered twice'])->save();
    ($this->scan)();
    expect($job->fresh()->status)->toBe('DONE')->and($job->fresh()->outcome)->toContain('Closed by itself');
});

it('does not raise a job again once someone closed it, or for a finding marked as OK', function () {
    $this->tariff->update(['effective_to' => '2026-12-31']); // January has none
    ($this->scan)();
    app(WorkOrderService::class)->complete(($this->open)()->sole(), 'New tariff agreed for January', $this->admin);
    ($this->scan)();
    expect(($this->open)())->toHaveCount(0);

    $meter = ($this->meter)('1');
    $payments = [($this->pay)($meter, 'UJ-P1', 'QK7HX2LP9A'), ($this->pay)($meter, 'UJ-P2', 'QK7HX2LP9A')];
    ($this->scan)();
    expect(($this->open)())->toHaveCount(1);
    foreach ($payments as $payment) {
        DataHealthAcknowledgement::create(['check_key' => 'duplicate_payment_reference', 'record_id' => (string) $payment->id, 'reason' => 'Both real', 'acknowledged_by' => $this->admin->id]);
    }
    ($this->scan)();
    expect(($this->open)())->toHaveCount(0);
});

it('makes one job of many findings from one check', function () {
    foreach (range(1, 7) as $n) {
        $meter = ($this->meter)((string) $n);
        ($this->pay)($meter, "UJ-A{$n}", 'QK7HX2LP'.$n.'A');
        ($this->pay)($meter, "UJ-B{$n}", 'QK7HX2LP'.$n.'A');
    }
    ($this->scan)();
    expect(($this->open)()->sole()->title)->toBe('Same payment reference recorded twice: 7 to look at');
});

it('keeps one job for a meter not read for months, turns it urgent after three, and closes it when the meter is read', function () {
    config(['billing.estimation.auto_after_days' => 3]);
    $long = ($this->meter)('1', '2026-09-01');
    foreach (range(2, 5) as $n) {
        ($this->meter)((string) $n);
    }
    foreach (['2026-11-29', '2026-12-29'] as $day) { // after October's round, then after November's
        $this->travelTo(Carbon::parse($day.' 06:00:00', 'Africa/Nairobi'));
        Artisan::call('billing:month-end');
        ($day === '2026-11-29') && expect(WorkOrder::query()->sole()->priority)->toBe('NORMAL');
    }
    $job = WorkOrder::query()->sole();
    expect($job->title)->toBe('Read this meter: last read 1 Sep 2026');

    ($this->scan)();
    expect($job->fresh()->priority)->toBe('URGENT')->and(($this->open)())->toHaveCount(0); // not a second job for the same meter

    app(ReadingService::class)->record($long, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-29'), '20', $this->admin);
    expect($job->fresh()->status)->toBe('DONE')->and($job->fresh()->outcome)->toBe('The meter was read.');
});

it('cancels the reading job when the water is off, and leaves a priority someone chose', function () {
    $meter = ($this->meter)('1', '2026-09-01');
    $job = app(WorkOrderService::class)->raise('read-required:'.$meter->connection_id.':2026-10', ['type' => 'METER_CHECK', 'connection_id' => $meter->connection_id, 'title' => 'Read this meter'], Staff::automatic());
    $this->travel(5)->minutes();
    app(WorkOrderService::class)->update($job, ['priority' => 'LOW'], $this->admin);
    ($this->scan)();
    expect($job->fresh()->priority)->toBe('LOW')->and($job->fresh()->status)->toBe('OPEN');

    $meter->connection->update(['status' => 'DISCONNECTED']);
    ($this->scan)();
    expect($job->fresh()->status)->toBe('CANCELLED');
});

it('cancels the reading job as soon as the disconnection or closing is recorded', function (string $how) {
    $meter = ($this->meter)('1', '2026-09-01');
    $other = ($this->meter)('2', '2026-09-01');
    [$job, $kept] = array_map(fn ($m) => app(WorkOrderService::class)->raise('read-required:'.$m->connection_id.':2026-10',
        ['type' => 'METER_CHECK', 'connection_id' => $m->connection_id, 'title' => 'Read this meter'], Staff::automatic()), [$meter, $other]);

    $how === 'disconnect'
        ? app(ConnectionStatusService::class)->disconnect($meter->connection, now(), 'Non-payment', $this->admin)
        : app(ConnectionChangeService::class)->close($meter->connection, '20', now(), 'Moved away', $this->admin);

    // (Closing takes a final reading: the meter was read.)
    expect([$job->fresh()->status, $job->fresh()->outcome])->toBe($how === 'disconnect' ? ['CANCELLED', 'The connection is no longer active.'] : ['DONE', 'The meter was read.'])
        ->and($kept->fresh()->status)->toBe('OPEN');
})->with(['disconnect', 'close']);

it('asks only for the long-unread meter when the month was over before the customers were imported, and again if its reading is reversed', function () {
    config(['billing.estimation.auto_after_days' => 3]);
    $long = ($this->meter)('1', '2026-09-01');
    foreach (range(2, 5) as $n) {
        ($this->meter)((string) $n, '2026-10-20');
    }
    $batch = (string) Str::uuid();
    DB::table('customer_import_batches')->insert(['id' => $batch, 'created_by' => $this->admin->id, 'source_name' => 'x', 'source_type' => 'xlsx', 'storage_path' => 'x', 'source_checksum' => str_repeat('a', 64),
        'policy_version' => '1', 'status' => 'PREVIEWED', 'manifest_hash' => str_repeat('b', 64), 'summary' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('customer_import_results')->insert(['run_id' => (string) Str::uuid(), 'batch_id' => $batch, 'source_row' => 2, 'outcome' => 'CREATED', 'messages' => '[]', 'imported_by' => $this->admin->id, 'created_at' => '2026-12-24 06:00:00', 'updated_at' => now()]);

    $this->travelTo(Carbon::parse('2026-12-28 06:00:00', 'Africa/Nairobi'));
    Artisan::call('billing:month-end');
    $job = WorkOrder::query()->sole();
    expect($job->connection_id)->toBe($long->connection_id);

    $job->update(['status' => 'DONE', 'outcome' => 'Water is off', 'completed_at' => now()]); // closed by hand: stays closed
    Artisan::call('billing:month-end');
    expect(WorkOrder::query()->open()->count())->toBe(0);

    $job->update(['outcome' => UrgentJobs::READ]); // closed by a reading that was then reversed
    Artisan::call('billing:month-end');
    expect(WorkOrder::query()->open()->sole()->connection_id)->toBe($long->connection_id);
});
