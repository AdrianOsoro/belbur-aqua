<?php

use App\Jobs\SendSms;
use App\Models\AccountAdjustment;
use App\Models\Activity;
use App\Models\BillingPeriod;
use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MpesaTransaction;
use App\Models\PaymentArrangement;
use App\Models\ReconnectionRequest;
use App\Models\RecurringJob;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Models\WorkOrder;
use App\Mpesa\AccountMatcher;
use App\Mpesa\MpesaPayments;
use App\Queries\CollectionsWorklist;
use App\Queries\CustomerDirectory;
use App\Queries\TodayChecklist;
use App\Services\CollectionAgreementService;
use App\Services\ConnectionStatusService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Services\ReconnectionService;
use App\Services\RecurringJobService;
use App\Support\Automation;
use App\Support\Staff;
use App\Support\SystemHealth;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/*
 * The routine work the system does on its own (Settings → Automation, owner's policy of 15 Nov 2026), so the
 * administrator only handles exceptions.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['queue.default' => 'sync', 'billing.reconnection_fee' => '1000.00', 'billing.reconnection_automatic' => true,
        'sms.send.payment_received' => false, 'sms.send.bill_issued' => true, 'sms.bill_review' => true, 'sms.bill_review_flagged_only' => true]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);

    // A customer owing KES 800 of water overdue since September, then disconnected for it.
    $this->disconnected = function (string $reason = 'Non-payment of bills', string $number = 'AUTO-1'): Connection {
        $customer = Customer::create(['customer_number' => $number, 'name' => 'Customer '.$number, 'status' => 'ACTIVE', 'phone' => '0712000'.substr(md5($number), 0, 3)]);
        $connection = Connection::create(['connection_number' => 'CON-'.$number, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
        AccountAdjustment::create([
            'customer_id' => $customer->id, 'connection_id' => $connection->id, 'type' => 'DEBIT_ADJUSTMENT', 'amount' => '800.00',
            'adjustment_date' => '2026-09-01', 'reason' => 'Opening balance', 'created_by' => $this->admin->id,
        ]);
        $this->travelTo(Carbon::parse('2026-11-10 09:00:00', 'Africa/Nairobi'));
        app(ConnectionStatusService::class)->disconnect($connection, Carbon::parse('2026-11-10'), $reason, $this->admin, null, (string) Str::uuid(), null);
        $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));

        return $connection->fresh();
    };
    $this->pay = fn (Connection $connection, string $amount) => app(PaymentService::class)->recordAndAllocate(
        $connection->customer, null, $amount, 'CASH', Carbon::parse('2026-11-20'), $this->admin, null, null, (string) Str::uuid());
});

it('runs a reconnection on its own once the overdue water and the fee are paid in one payment', function () {
    $connection = ($this->disconnected)();

    ($this->pay)($connection, '1800');

    $request = ReconnectionRequest::query()->sole();
    $job = WorkOrder::query()->where('type', 'RECONNECTION')->sole();
    expect($request->status)->toBe('APPROVED')
        ->and($request->requested_by)->toBe(Staff::automatic()->id)
        ->and($job->priority)->toBe('URGENT')->and($job->isOpen())->toBeTrue()
        ->and($connection->fresh()->status)->toBe('DISCONNECTED') // the water goes on when the crew says so
        ->and(Activity::query()->where('action', 'approved automatically')->exists())->toBeTrue();
});

it('requests the reconnection when the water is paid, and approves it when the fee follows', function () {
    $connection = ($this->disconnected)();

    ($this->pay)($connection, '800');
    expect(ReconnectionRequest::query()->sole()->status)->toBe('PENDING')
        ->and(app(ReconnectionService::class)->feeOutstanding(ReconnectionRequest::query()->sole()))->toBe('1000.00')
        ->and(WorkOrder::query()->where('type', 'RECONNECTION')->exists())->toBeFalse();

    ($this->pay)($connection, '1000');
    expect(ReconnectionRequest::query()->sole()->status)->toBe('APPROVED')
        ->and(WorkOrder::query()->where('type', 'RECONNECTION')->count())->toBe(1);
});

it('leaves reconnections alone when part of the water is still owed, the reason was not unpaid bills, or it is switched off', function () {
    $partly = ($this->disconnected)('Non-payment of bills', 'AUTO-2');
    ($this->pay)($partly, '300');

    $movedOut = ($this->disconnected)('Customer moved out', 'AUTO-3');
    ($this->pay)($movedOut, '1800');

    config(['billing.reconnection_automatic' => false]);
    $off = ($this->disconnected)('Non-payment of bills', 'AUTO-4');
    ($this->pay)($off, '1800');

    expect(ReconnectionRequest::query()->count())->toBe(0);
    // Switched on again, the sweep catches the paid-up one, and only that one.
    config(['billing.reconnection_automatic' => true]);
    Artisan::call('reconnections:advance');
    expect(ReconnectionRequest::query()->pluck('connection_id')->all())->toBe([$off->id])
        ->and(ReconnectionRequest::query()->sole()->status)->toBe('APPROVED');
});

it('does not reopen a reconnection staff cancelled when the customer pays again', function () {
    $connection = ($this->disconnected)();
    ($this->pay)($connection, '800');
    app(ReconnectionService::class)->cancel(ReconnectionRequest::query()->sole(), $this->admin, 'Customer is moving out');

    ($this->pay)($connection, '500');
    Artisan::call('reconnections:advance');
    expect(ReconnectionRequest::query()->pluck('status')->all())->toBe(['CANCELLED']);
});

it('records the reconnection from its job, which closes the job', function () {
    $connection = ($this->disconnected)();
    ($this->pay)($connection, '1800');
    $job = WorkOrder::query()->where('type', 'RECONNECTION')->sole();

    $this->actingAs($this->admin);
    Livewire::test('admin.jobs.jobs')->call('open', $job->id)
        ->assertSee('Record reconnection')
        ->set('doneOn', '2026-11-20')->set('outcome', 'Valve opened')
        ->call('recordFieldResult')->assertHasNoErrors();

    expect($connection->fresh()->status)->toBe('ACTIVE')
        ->and($job->fresh()->status)->toBe('DONE')
        ->and(ReconnectionRequest::query()->sole()->status)->toBe('CONFIRMED');
});

it('records a disconnection from its job, and refuses a reconnection job that is not approved', function () {
    $customer = Customer::create(['customer_number' => 'AUTO-9', 'name' => 'Field', 'status' => 'ACTIVE']);
    $connection = Connection::create(['connection_number' => 'CON-AUTO-9', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $job = WorkOrder::create(['type' => 'DISCONNECTION', 'title' => 'Disconnect', 'customer_id' => $customer->id, 'connection_id' => $connection->id,
        'status' => 'OPEN', 'priority' => 'NORMAL', 'created_by' => $this->admin->id]);

    $this->actingAs($this->admin);
    Livewire::test('admin.jobs.jobs')->call('open', $job->id)
        ->assertSee('Record disconnection')->call('recordFieldResult')->assertHasNoErrors();
    expect($connection->fresh()->status)->toBe('DISCONNECTED')
        ->and($job->fresh()->status)->toBe('DONE')
        ->and(ConnectionStatusEvent::query()->where('connection_id', $connection->id)->value('reason'))->toBe('Non-payment of bills');

    $unapproved = WorkOrder::create(['type' => 'RECONNECTION', 'title' => 'Reconnect', 'customer_id' => $customer->id, 'connection_id' => $connection->id,
        'status' => 'OPEN', 'priority' => 'URGENT', 'created_by' => $this->admin->id]);
    Livewire::test('admin.jobs.jobs')->call('open', $unapproved->id)->call('recordFieldResult')->assertHasErrors('outcome');
    expect($connection->fresh()->status)->toBe('DISCONNECTED');
});

it('texts a normal bill straight away and holds only bills worth checking', function () {
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'T', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $meter = function (string $n, array $readings): void {
        $customer = Customer::create(['customer_number' => 'BT-'.$n, 'name' => 'Bill '.$n, 'status' => 'ACTIVE', 'phone' => '07120000'.$n]);
        $connection = Connection::create(['connection_number' => 'BT-CON-'.$n, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
        $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'BT-M-'.$n, 'status' => 'INSTALLED'])->id, 'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
        foreach ($readings as $i => $value) {
            $month = Carbon::parse('2026-07-01')->addMonths($i);
            $this->travelTo($month->copy()->addDays(5));
            app(ReadingService::class)->record($installation, $month, $month->copy()->addDays(4), (string) $value, $this->admin);
        }
    };
    $meter('10', [10, 20, 30, 40]);  // 10 m³ again
    $meter('11', [10, 20, 30, 130]); // 100 m³: probably misread

    $october = fn (string $n) => SmsMessage::query()->whereHas('customer', fn ($q) => $q->where('customer_number', 'BT-'.$n))->where('body', 'like', '%October%')->sole();
    expect($october('10')->status)->not->toBe(SmsMessage::HELD)
        ->and($october('11')->status)->toBe(SmsMessage::HELD)
        // A meter's first bill has nothing to compare with: held.
        ->and(SmsMessage::query()->where('body', 'like', '%July%')->pluck('status')->unique()->all())->toBe([SmsMessage::HELD]);

    // With "only flagged" off, every bill text waits, as before.
    config(['sms.bill_review_flagged_only' => false]);
    $meter('12', [10, 20, 30, 40]);
    expect($october('12')->status)->toBe(SmsMessage::HELD);
});

it('holds smaller misreads too: 1.5 times usual, under half, and an agent reading without a photo', function () {
    $this->actingAs($this->admin);
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'T', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    // Three months of 10 m³, then October's reading by $by (with or without a photo).
    $meter = function (string $n, int $october, User $by, ?string $photo): string {
        $customer = Customer::create(['customer_number' => 'MR-'.$n, 'name' => 'Misread '.$n, 'status' => 'ACTIVE', 'phone' => '07130000'.$n]);
        $connection = Connection::create(['connection_number' => 'MR-CON-'.$n, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
        $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'MR-M-'.$n, 'status' => 'INSTALLED'])->id, 'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
        foreach ([10, 20, 30, 30 + $october] as $i => $value) {
            $month = Carbon::parse('2026-07-01')->addMonths($i);
            $this->travelTo($month->copy()->addDays(5));
            app(ReadingService::class)->record($installation, $month, $month->copy()->addDays(4), (string) $value, $i === 3 ? $by : $this->admin, photoPath: $i === 3 ? $photo : null);
        }

        return SmsMessage::query()->where('customer_id', $customer->id)->where('body', 'like', '%October%')->sole()->status;
    };

    expect($meter('10', 12, $agent, 'readings/dial.jpg'))->not->toBe(SmsMessage::HELD) // a little more: normal
        ->and($meter('11', 18, $agent, 'readings/dial.jpg'))->toBe(SmsMessage::HELD)     // 1.8 times usual
        ->and($meter('12', 4, $agent, 'readings/dial.jpg'))->toBe(SmsMessage::HELD)      // under half
        ->and($meter('13', 10, $agent, null))->toBe(SmsMessage::HELD)                    // agent, no photo
        ->and($meter('14', 10, $this->admin, null))->not->toBe(SmsMessage::HELD);        // an admin's own reading
});

it('learns a payer who pays to the shared account and matches them next time, unless they paid for two customers', function () {
    config(['billing.business.mpesa_account' => '8104670']);
    $jane = Customer::create(['customer_number' => 'CUS-0101', 'name' => 'Jane Wanjiku Mwangi', 'status' => 'ACTIVE', 'phone' => '0712345678']);
    $peter = Customer::create(['customer_number' => 'CUS-0102', 'name' => 'Peter Kiprono', 'status' => 'ACTIVE', 'phone' => '0722000111']);
    $mpesa = app(MpesaPayments::class);
    $upload = function (array $lines): UploadedFile {
        $path = (string) tempnam(sys_get_temp_dir(), 'kcb-');
        file_put_contents($path, "Transaction Date,Transaction Details,Money In\n".implode("\n", $lines)."\n");

        return new UploadedFile($path, 'kcb.csv', 'text/csv', null, true);
    };

    expect(AccountMatcher::payerKey('MPS 2547****678 UGC11BX7C2 JANE W MWANGI 8104670'))->toBe('2547****678|JANE W MWANGI')
        ->and(AccountMatcher::payerKey('JANE W MWANGI'))->toBeNull()
        ->and(AccountMatcher::payerKey('MPS 2547****678 UGC11BX7C2 8104670'))->toBeNull();

    $mpesa->stageStatement($upload(['01/11/2026 10:00:00,MPS 2547****678 UGC11BX7C2 JANE W MWANGI 8104670,800.00']), $this->admin);
    $first = MpesaTransaction::query()->where('trans_id', 'UGC11BX7C2')->sole();
    expect($first->status)->toBe(MpesaTransaction::NEEDS_REVIEW);
    $mpesa->assign($first, $jane, $this->admin);

    $mpesa->stageStatement($upload(['05/11/2026 10:00:00,MPS 2547****678 UHC22CX8D3 JANE W MWANGI 8104670,900.00']), $this->admin);
    $second = MpesaTransaction::query()->where('trans_id', 'UHC22CX8D3')->sole();
    expect($second->status)->toBe(MpesaTransaction::MATCHED)
        ->and($second->customer_id)->toBe($jane->id)
        ->and($second->note)->toContain('every earlier payment from this phone and name was for CUS-0101');

    // The same payer paying for a second customer: no longer theirs alone, so it comes to the admin again.
    $mpesa->assign($second, $peter, $this->admin);
    $mpesa->stageStatement($upload(['09/11/2026 10:00:00,MPS 2547****678 UJD33DY9E4 JANE W MWANGI 8104670,700.00']), $this->admin);
    expect(MpesaTransaction::query()->where('trans_id', 'UJD33DY9E4')->sole()->status)->toBe(MpesaTransaction::NEEDS_REVIEW);
});

it('does not count a disconnection warning still in the queue as sent for the field list', function () {
    config(['billing.collections.disconnect_after_days' => 30, 'billing.collections.disconnect_min_arrears' => '500.00']);
    $customer = Customer::create(['customer_number' => 'W-1', 'name' => 'Warned', 'status' => 'ACTIVE', 'phone' => '0712000999']);
    $connection = Connection::create(['connection_number' => 'CON-W-1', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    AccountAdjustment::create(['customer_id' => $customer->id, 'connection_id' => $connection->id, 'type' => 'DEBIT_ADJUSTMENT', 'amount' => '800.00',
        'adjustment_date' => '2026-09-01', 'reason' => 'Opening balance', 'created_by' => $this->admin->id]);
    $warning = SmsMessage::query()->create(['customer_id' => $customer->id, 'phone' => '254712000999', 'kind' => 'disconnection_warning', 'body' => 'Warning',
        'status' => SmsMessage::QUEUED, 'subject' => 'test-warning']);

    $row = fn () => app(CollectionsWorklist::class)->dueForDisconnection([$customer->id])->first();
    expect($row()->warned_at)->toBeNull();
    $warning->update(['status' => SmsMessage::SENT, 'sent_at' => now()]);
    expect($row()->warned_at)->not->toBeNull();
});

it('estimates unread meters and closes the finished month on its own, only when switched on and complete', function () {
    $this->travelTo(Carbon::parse('2026-11-28 09:00:00', 'Africa/Nairobi')); // October's round ended on 25 Nov
    $tariff = TariffSchedule::create(['name' => 'T', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $customer = Customer::create(['customer_number' => 'E-1', 'name' => 'Estimate', 'status' => 'ACTIVE', 'phone' => '0712000111']);
    $connection = Connection::create(['connection_number' => 'CON-E-1', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'E-M-1', 'status' => 'INSTALLED'])->id, 'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
    foreach ([10, 20, 30] as $i => $value) {
        $month = Carbon::parse('2026-07-01')->addMonths($i);
        app(ReadingService::class)->record($installation, $month, $month->copy()->addDays(4), (string) $value, $this->admin);
    }

    // Off (the default): nothing happens.
    config(['billing.estimation.auto_after_days' => 0, 'billing.auto_close_after_days' => 0]);
    Artisan::call('billing:month-end');
    expect($connection->bills()->whereDate('billing_period', '2026-10-01')->exists())->toBeFalse();

    // Estimating on, closing on: October is estimated, but its estimated bill text waits for review, so it stays open.
    config(['billing.estimation.auto_after_days' => 2, 'billing.auto_close_after_days' => 3]);
    Artisan::call('billing:month-end');
    expect($connection->bills()->whereDate('billing_period', '2026-10-01')->exists())->toBeTrue()
        ->and(BillingPeriod::query()->whereDate('period', '2026-10-01')->where('status', 'CLOSED')->exists())->toBeFalse();

    SmsMessage::query()->where('status', SmsMessage::HELD)->update(['status' => SmsMessage::SENT]);
    Artisan::call('billing:month-end');
    expect(BillingPeriod::query()->whereDate('period', '2026-10-01')->where('status', 'CLOSED')->exists())->toBeTrue();
});

it('raises one job when a month was not read in the app at all, and one a meter when only some were missed', function () {
    $this->travelTo(Carbon::parse('2026-11-28 09:00:00', 'Africa/Nairobi')); // October's round ended on 25 Nov
    $tariff = TariffSchedule::create(['name' => 'T', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    config(['billing.estimation.auto_after_days' => 2, 'billing.auto_close_after_days' => 0]);
    $installations = collect([1, 2, 3])->map(function (int $n) {
        $customer = Customer::create(['customer_number' => "R-{$n}", 'name' => "Round {$n}", 'status' => 'ACTIVE']);
        $connection = Connection::create(['connection_number' => "CON-R-{$n}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-10-01']);

        return MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "R-M-{$n}", 'status' => 'INSTALLED'])->id, 'installed_at' => '2026-10-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
    });

    Artisan::call('billing:month-end');
    $job = WorkOrder::query()->sole();
    expect($job->title)->toBe('Read the meters for October')->and($job->description)->toContain('3 could not be billed');

    // Closed because the month was billed elsewhere: not raised again the next morning.
    $job->update(['status' => 'DONE', 'completed_at' => now()]);
    Artisan::call('billing:month-end');
    expect(WorkOrder::query()->count())->toBe(1);

    // One meter read: the round was done, so the two missed get a job each.
    app(ReadingService::class)->record($installations[0], Carbon::parse('2026-10-01'), Carbon::parse('2026-11-02'), '5', $this->admin);
    Artisan::call('billing:month-end');
    expect(WorkOrder::query()->open()->pluck('source')->all())->toEqualCanonicalizing([
        'read-required:'.$installations[1]->connection_id.':2026-10', 'read-required:'.$installations[2]->connection_id.':2026-10']);
});

it('logs each automation run, and reports one that failed', function () {
    expect(Automation::run('jobs:recurring', fn () => 'Repeating jobs raised: 0.'))->toBe('Repeating jobs raised: 0.')
        ->and(Automation::lastRun('jobs:recurring')->summary)->toBe('Repeating jobs raised: 0.')
        ->and(Automation::problems())->toBe([]);

    expect(fn () => Automation::run('jobs:recurring', fn () => throw new RuntimeException('database gone')))->toThrow(RuntimeException::class);
    expect(Automation::problems())->toHaveKey('automation-jobs:recurring')
        ->and(Automation::problems()['automation-jobs:recurring'])->toContain('database gone')
        ->and(SystemHealth::problems())->toHaveKey('automation-jobs:recurring');

    // Switched off, an automation is not reported even when its last run failed.
    config(['monitoring.digest_phones' => '']);
    try {
        Automation::run('admin:digest', fn () => throw new RuntimeException('x'));
    } catch (RuntimeException) {
    }
    expect(Automation::problems())->not->toHaveKey('automation-admin:digest');
});

it('raises a repeating job once on its due date, and one job for cycles missed while the server was down', function () {
    $service = app(RecurringJobService::class);
    $repeat = $service->save(['type' => 'MAINTENANCE', 'title' => 'Flush the main tank', 'every_days' => 30, 'next_due_on' => '2026-11-20'], $this->admin);

    Artisan::call('jobs:recurring');
    Artisan::call('jobs:recurring');
    $jobs = WorkOrder::query()->where('source', 'like', 'recurring:%')->get();
    expect($jobs)->toHaveCount(1)
        ->and($jobs->first()->title)->toBe('Flush the main tank')
        ->and($repeat->fresh()->next_due_on->toDateString())->toBe('2026-12-20')
        ->and(Automation::lastRun('jobs:recurring')->summary)->toBe('Repeating jobs raised: 0.'); // the rerun raised nothing

    // Down for three cycles: one job, and the next date moves past today.
    $this->travelTo(Carbon::parse('2027-03-01 09:00:00', 'Africa/Nairobi'));
    expect($service->raiseDue())->toBe(1)
        ->and($repeat->fresh()->next_due_on->toDateString())->toBe('2027-03-20');

    $service->setActive($repeat->fresh(), false, $this->admin);
    $this->travelTo(Carbon::parse('2027-04-01 09:00:00', 'Africa/Nairobi'));
    expect($service->raiseDue())->toBe(0);
});

it('adds repeating jobs from the Jobs page', function () {
    $this->actingAs($this->admin);
    Livewire::test('admin.jobs.jobs')->call('openRepeating')
        ->set('repeat.title', '')->call('saveRepeating')->assertHasErrors('repeat.title')
        ->set('repeat.title', 'Service the booster pump')->set('repeat.every_days', '90')->call('saveRepeating')->assertHasNoErrors()
        ->assertSee('Service the booster pump');
    expect(RecurringJob::query()->sole()->every_days)->toBe(90);
});

it('flags connections with repeated faults on the Today list', function () {
    $customer = Customer::create(['customer_number' => 'F-1', 'name' => 'Leaky', 'status' => 'ACTIVE']);
    $connection = Connection::create(['connection_number' => 'CON-F-1', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    foreach (['LEAK', 'LEAK', 'NO_WATER'] as $type) {
        WorkOrder::create(['type' => $type, 'title' => $type, 'customer_id' => $customer->id, 'connection_id' => $connection->id, 'status' => 'DONE', 'priority' => 'NORMAL', 'created_by' => $this->admin->id]);
    }
    $items = collect(app(TodayChecklist::class)->items(0))->keyBy('key');
    expect($items)->toHaveKey('repeat-faults')
        ->and($items['repeat-faults']['rows'][0]['detail'])->toContain('3 fault jobs');
});

it('lists customers whose phone number does not work, until the number is corrected', function () {
    $customer = Customer::create(['customer_number' => 'P-1', 'name' => 'Bad number', 'status' => 'ACTIVE', 'phone' => '0712000555']);
    SmsMessage::query()->create(['customer_id' => $customer->id, 'phone' => '254712000555', 'kind' => 'manual', 'body' => 'Hi', 'status' => SmsMessage::FAILED, 'error' => 'InvalidPhoneNumber']);
    $flagged = fn () => DB::table('customers')->whereIn('id', app(CustomerDirectory::class)->flagged('no_phone'))->pluck('id')->all();

    expect($flagged())->toBe([$customer->id])
        ->and(collect(app(TodayChecklist::class)->items(0))->pluck('key'))->toContain('bad-phones');
    $customer->update(['phone' => '0722000666']);
    expect($flagged())->toBe([]);

    // A failure worth retrying (no credit) is not a bad number.
    SmsMessage::query()->create(['customer_id' => $customer->id, 'phone' => '254722000666', 'kind' => 'manual', 'body' => 'Hi', 'status' => SmsMessage::FAILED, 'error' => 'InsufficientCredit']);
    expect($flagged())->toBe([]);
});

it('texts the morning summary to the staff phones once a day', function () {
    config(['monitoring.digest_phones' => '0712 345 678, 0722 000 111', 'sms.driver' => 'log']);
    $customer = Customer::create(['customer_number' => 'D-1', 'name' => 'Digest', 'status' => 'ACTIVE', 'phone' => '0712000999']);
    SmsMessage::query()->create(['customer_id' => $customer->id, 'phone' => '254712000999', 'kind' => 'manual', 'body' => 'Hi', 'status' => SmsMessage::FAILED, 'error' => 'InvalidPhoneNumber']);

    Artisan::call('admin:digest');
    Artisan::call('admin:digest');
    $digests = SmsMessage::query()->where('subject', 'like', 'digest:%')->get();
    expect($digests)->toHaveCount(2)
        ->and($digests->first()->body)->toContain('needs attention')->toContain('phone number does not work')
        ->and(Automation::lastRun('admin:digest')->summary)->toContain('texted to 0 phones'); // the second run: already sent today
});

it('records a promise to pay that pauses collections and closes itself when paid', function () {
    $connection = ($this->disconnected)('Non-payment of bills', 'PR-1');
    $connection->update(['status' => 'ACTIVE']);
    $this->actingAs($this->admin);
    Livewire::test('admin.customers.customer-collections', ['customerId' => $connection->customer_id])
        ->call('open', 'promise')->assertSet('planCount', '1')->assertSee('Promise to pay')
        ->set('planTotal', '800')->set('planFirstDue', '2026-11-25')->call('createPlan')->assertHasNoErrors();

    $plan = PaymentArrangement::query()->sole();
    expect($plan->instalments()->count())->toBe(1)
        ->and(app(CollectionsWorklist::class)->dueForDisconnection([$connection->customer_id])->exists())->toBeFalse();

    ($this->pay)($connection, '800');
    app(CollectionAgreementService::class)->reviewAll();
    expect($plan->fresh()->status)->toBe(PaymentArrangement::COMPLETED);
});

it('suggests the customers a payer paid for before, even when there are several', function () {
    config(['billing.business.mpesa_account' => '8104670']);
    $a = Customer::create(['customer_number' => 'S-1', 'name' => 'Tenant One', 'status' => 'ACTIVE']);
    $b = Customer::create(['customer_number' => 'S-2', 'name' => 'Tenant Two', 'status' => 'ACTIVE']);
    $mpesa = app(MpesaPayments::class);
    $upload = function (string $line): UploadedFile {
        $path = (string) tempnam(sys_get_temp_dir(), 'kcb-');
        file_put_contents($path, "Transaction Date,Transaction Details,Money In\n".$line."\n");

        return new UploadedFile($path, 'kcb.csv', 'text/csv', null, true);
    };
    foreach (['UA11AA1111' => $a, 'UB22BB2222' => $b] as $code => $customer) {
        $mpesa->stageStatement($upload('01/11/2026 10:00:00,MPS 2547****900 '.$code.' JOHN LANDLORD 8104670,500.00'), $this->admin);
        $mpesa->assign(MpesaTransaction::query()->where('trans_id', $code)->sole(), $customer, $this->admin);
    }
    $mpesa->stageStatement($upload('05/11/2026 10:00:00,MPS 2547****900 UC33CC3333 JOHN LANDLORD 8104670,500.00'), $this->admin);
    $third = MpesaTransaction::query()->where('trans_id', 'UC33CC3333')->sole();

    expect($third->status)->toBe(MpesaTransaction::NEEDS_REVIEW)
        ->and($mpesa->suggestions($third)->pluck('id')->sort()->values()->all())->toBe([$a->id, $b->id]);
});

it('queues again a text whose sending job was lost, once, and never sends it twice', function () {
    Queue::fake();
    $customer = Customer::create(['customer_number' => 'Q-1', 'name' => 'Stuck', 'status' => 'ACTIVE', 'phone' => '0712000444']);
    $stuck = SmsMessage::query()->forceCreate(['customer_id' => $customer->id, 'phone' => '254712000444', 'kind' => 'manual', 'body' => 'Hi',
        'status' => SmsMessage::QUEUED, 'created_at' => now()->subHour(), 'updated_at' => now()->subHour()]);
    $fresh = SmsMessage::query()->create(['customer_id' => $customer->id, 'phone' => '254712000444', 'kind' => 'manual', 'body' => 'Hi again', 'status' => SmsMessage::QUEUED]);

    Artisan::call('sms:recover');
    Artisan::call('sms:recover');
    Queue::assertPushed(SendSms::class, 1);
    Queue::assertPushed(SendSms::class, fn ($job) => $job->messageId === $stuck->id);
    expect(Automation::lastRun('sms:recover')->summary)->toBe('Stuck texts queued again: 0.')
        ->and($fresh->id)->toBeGreaterThan($stuck->id);
});

it('tries failed texts again each morning, but not a number refused for good, nor while sending is paused', function () {
    Queue::fake();
    $customer = Customer::create(['customer_number' => 'R-1', 'name' => 'Retry', 'status' => 'ACTIVE', 'phone' => '0712000333']);
    $credit = SmsMessage::query()->create(['customer_id' => $customer->id, 'phone' => '254712000333', 'kind' => 'manual', 'body' => 'Hi', 'status' => SmsMessage::FAILED, 'error' => 'InsufficientCredit']);
    $refused = SmsMessage::query()->create(['customer_id' => $customer->id, 'phone' => '254712000333', 'kind' => 'manual', 'body' => 'Hi', 'status' => SmsMessage::FAILED, 'error' => 'InvalidPhoneNumber']);

    config(['sms.paused' => true]);
    Artisan::call('sms:retry-failed');
    expect($credit->fresh()->status)->toBe(SmsMessage::FAILED)
        ->and(Automation::lastRun('sms:retry-failed')->summary)->toContain('Not tried');

    config(['sms.paused' => false]);
    Artisan::call('sms:retry-failed');
    expect($credit->fresh()->status)->toBe(SmsMessage::QUEUED)
        ->and($refused->fresh()->status)->toBe(SmsMessage::FAILED);
});

it('names the automatic account in the activity log for work done with nobody signed in', function () {
    $connection = ($this->disconnected)();
    $this->actingAs($this->admin);
    ($this->pay)($connection, '800'); // the request opens, inside the admin's own payment: theirs
    expect(Activity::query()->where('action', 'requested automatically')->value('actor_id'))->toBe($this->admin->id);

    ($this->pay)($connection, '1000');
    ReconnectionRequest::query()->update(['status' => 'PENDING']); // as if the after-payment run had been missed
    Auth::logout(); // the scheduler: nobody signed in
    Artisan::call('reconnections:advance');
    expect(Activity::query()->where('action', 'approved automatically')->latest('id')->value('actor_id'))->toBe(Staff::automatic()->id);
});

it('exports the customer list a page at a time, in order, without losing or repeating anyone', function () {
    foreach (range(1, 1203) as $i) {
        $rows[] = ['customer_number' => sprintf('EX-%04d', $i), 'name' => sprintf('Export %04d', $i), 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()];
    }
    DB::table('customers')->insert($rows);

    $numbers = collect(app(CustomerDirectory::class)->export(['status' => 'ACTIVE', 'search' => 'Export']))->pluck('customer_number')->all();
    expect($numbers)->toHaveCount(1203)
        ->and($numbers[0])->toBe('EX-0001')->and($numbers[1202])->toBe('EX-1203')
        ->and(array_unique($numbers))->toHaveCount(1203);
});
