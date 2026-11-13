<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MissedReading;
use App\Models\SourceMeter;
use App\Models\SourceReading;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\ConnectionChangeService;
use App\Services\ConnectionStatusService;
use App\Services\CustomerConnectionLifecycleService;
use App\Services\MissedReadingService;
use App\Services\ReadingService;
use App\Services\SourceReadingService;
use App\Services\WorkOrderService;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Mechanisms\HandleRequests\HandleRequests;

// Deliberately new discovery regressions: assertions describe the required invariant,
// not the current implementation. No production/customer data is used.
beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 10:00:00', 'Africa/Nairobi'));
    config(['sms.send.bill_issued' => false, 'sms.send.missed_reading' => false, 'auth.admin_two_factor' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'Discovery operations', 'effective_from' => '2026-01-01', 'standing_fee' => 200, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $this->makeConnection = function (string $status = 'ACTIVE', string $installed = '2026-10-01'): Connection {
        $customer = Customer::create(['name' => 'Synthetic operations customer', 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['customer_id' => $customer->id, 'status' => $status, 'connected_at' => $installed]);
        if ($status !== 'PENDING') {
            $meter = Meter::create(['meter_number' => 'DISC-OPS-'.$connection->id, 'status' => 'INSTALLED']);
            MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => $meter->id,
                'installed_at' => $installed, 'initial_reading' => '100', 'created_by' => $this->admin->id]);
        }

        return $connection;
    };
});

function discoveryOperationsRefusal(callable $operation, callable $observed): void
{
    $refused = false;
    try {
        $operation();
    } catch (ValidationException) {
        $refused = true;
    }
    if (! $refused) {
        fwrite(STDOUT, "\nDISCOVERY-OBSERVED ".json_encode($observed())."\n");
    }
    expect($refused)->toBeTrue();
}

it('discovery refuses a handover-month bill on the incoming owner whose billing starts next month', function () {
    config(['billing.reading_cutoff_day' => 10]); // after the reading day: the handover month is November
    $old = ($this->makeConnection)();
    $incoming = Customer::create(['name' => 'Synthetic incoming owner', 'status' => 'ACTIVE']);
    $new = app(ConnectionChangeService::class)->changeOwner($old, $incoming, '110', Carbon::parse('2026-11-15'), $this->admin);
    expect(Carbon::parse($new->connected_at)->toDateString())->toBe('2026-12-01');
    discoveryOperationsRefusal(
        fn () => app(ReadingService::class)->record($new->meterInstallations()->first(), Carbon::parse('2026-11-01'), Carbon::parse('2026-11-20'), '112', $this->admin),
        fn () => ['incoming_connected_at' => Carbon::parse($new->connected_at)->toDateString(), 'incoming_november_bill' => Bill::query()->where('connection_id', $new->id)->value('total_charges'), 'november_bills_for_same_meter' => Bill::count()],
    );
});

it('discovery rejects closure dated before a disconnected meters installation', function () {
    $connection = ($this->makeConnection)('ACTIVE', '2026-11-10');
    app(ConnectionStatusService::class)->disconnect($connection, Carbon::parse('2026-11-15'), 'Supply closed for move-out', $this->admin);
    discoveryOperationsRefusal(
        fn () => app(ConnectionChangeService::class)->close($connection, '100', Carbon::parse('2026-11-01'), 'Premises surrendered', $this->admin),
        fn () => $connection->meterInstallations()->first()->only(['installed_at', 'removed_at', 'final_reading']),
    );
});

it('discovery rejects disconnected closure below the persisted cumulative billing reading', function () {
    $connection = ($this->makeConnection)();
    app(ReadingService::class)->record($connection->meterInstallations()->first(), Carbon::parse('2026-10-01'), Carbon::parse('2026-10-25'), '120', $this->admin);
    app(ConnectionStatusService::class)->disconnect($connection, Carbon::parse('2026-11-19'), 'Supply closed for move-out', $this->admin);
    discoveryOperationsRefusal(
        fn () => app(ConnectionChangeService::class)->close($connection, '105', Carbon::parse('2026-11-20'), 'Premises surrendered', $this->admin),
        fn () => ['billed_reading' => '120.0000', 'final_reading' => $connection->meterInstallations()->first()->final_reading],
    );
});

it('discovery rejects closure before the actual date of a same-month billing reading', function () {
    $connection = ($this->makeConnection)();
    app(ReadingService::class)->record($connection->meterInstallations()->first(), Carbon::parse('2026-11-01'), Carbon::parse('2026-11-18'), '120', $this->admin);
    discoveryOperationsRefusal(
        fn () => app(ConnectionChangeService::class)->close($connection, '120', Carbon::parse('2026-11-05'), 'Backdated move-out', $this->admin),
        fn () => ['read_on' => '2026-11-18', 'removed_at' => $connection->meterInstallations()->first()->removed_at?->toDateString()],
    );
});

it('discovery cancels the installation job when a pending application is closed', function () {
    $customer = Customer::create(['name' => 'Synthetic cancelled applicant', 'status' => 'ACTIVE']);
    $connection = app(ConnectionChangeService::class)->apply($customer, null, 'Plot 17', $this->admin);
    app(ConnectionChangeService::class)->close($connection, null, Carbon::parse('2026-11-20'), 'Application cancelled', $this->admin);
    $open = WorkOrder::query()->open()->where('connection_id', $connection->id)->pluck('type')->all();
    fwrite(STDOUT, "\nDISCOVERY-OBSERVED ".json_encode(['closed_connection' => $connection->fresh()->status, 'open_jobs' => $open])."\n");
    expect($open)->toBe([]);
});

it('discovery refuses installation after the pending applicant was deactivated', function () {
    $customer = Customer::create(['name' => 'Synthetic inactive applicant', 'status' => 'ACTIVE']);
    $connection = app(ConnectionChangeService::class)->apply($customer, null, null, $this->admin);
    // Deactivating with an application open is now refused outright (round 16); forced here to keep checking
    // that installation still refuses an inactive applicant.
    expect(fn () => app(CustomerConnectionLifecycleService::class)->saveCustomer($customer->id, ['status' => 'INACTIVE'], $this->admin))->toThrow(ValidationException::class);
    $customer->forceFill(['status' => 'INACTIVE'])->save();
    discoveryOperationsRefusal(
        fn () => app(ConnectionChangeService::class)->install($connection, 'DISC-INACTIVE', '0', Carbon::parse('2026-11-20'), $this->admin),
        fn () => ['customer_status' => $customer->fresh()->status, 'connection_status' => $connection->fresh()->status],
    );
});

it('discovery refuses a missed-reading report for a month before meter installation', function () {
    $connection = ($this->makeConnection)('ACTIVE', '2026-11-10');
    discoveryOperationsRefusal(
        fn () => app(MissedReadingService::class)->report($connection->meterInstallations()->first(), Carbon::parse('2026-09-01'), 'METER_BROKEN', $this->admin),
        fn () => ['installed' => '2026-11-10', 'reported_month' => MissedReading::query()->value('billing_period'), 'jobs' => WorkOrder::count()],
    );
});

it('discovery does not let a stale field screen report a missed reading on disconnected service', function () {
    $connection = ($this->makeConnection)();
    $installation = $connection->meterInstallations()->first();
    app(ConnectionStatusService::class)->disconnect($connection, Carbon::parse('2026-11-19'), 'Supply closed for move-out', $this->admin);
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    discoveryOperationsRefusal(
        fn () => app(MissedReadingService::class)->report($installation, Carbon::parse('2026-11-01'), 'GATE_LOCKED', $agent),
        fn () => ['connection_status' => $connection->fresh()->status, 'missed_reports' => MissedReading::count()],
    );
});

it('discovery rejects a source reading taken before its exact installation day', function () {
    $meter = SourceMeter::query()->where('code', 'EXTRACTION')->firstOrFail();
    app(SourceReadingService::class)->setOpening($meter, '100', Carbon::parse('2026-10-15'), $this->admin);
    discoveryOperationsRefusal(
        fn () => app(SourceReadingService::class)->recordMonth(['EXTRACTION' => '110'], Carbon::parse('2026-10-01'), Carbon::parse('2026-10-05'), $this->admin),
        fn () => ['installed_on' => $meter->fresh()->installed_on?->toDateString(), 'read_on' => SourceReading::query()->value('read_on')],
    );
});

it('discovery rejects moving source installation after a persisted actual reading day', function () {
    $meter = SourceMeter::query()->where('code', 'EXTRACTION')->firstOrFail();
    app(SourceReadingService::class)->setOpening($meter, '100', Carbon::parse('2026-10-01'), $this->admin);
    app(SourceReadingService::class)->recordMonth(['EXTRACTION' => '110'], Carbon::parse('2026-10-01'), Carbon::parse('2026-10-05'), $this->admin);
    discoveryOperationsRefusal(
        fn () => app(SourceReadingService::class)->setOpening($meter, '100', Carbon::parse('2026-10-15'), $this->admin),
        fn () => ['installed_on' => $meter->fresh()->installed_on?->toDateString(), 'read_on' => SourceReading::query()->value('read_on')],
    );
});

it('discovery accepts a legitimate source reading for the current Nairobi calendar month', function () {
    $meter = SourceMeter::query()->where('code', 'EXTRACTION')->firstOrFail();
    app(SourceReadingService::class)->setOpening($meter, '100', Carbon::parse('2026-10-01'), $this->admin);
    // An API/UI date string carries the application's UTC default; the domain month is still November.
    $failure = null;
    try {
        app(SourceReadingService::class)->recordMonth(['EXTRACTION' => '110'], Carbon::parse('2026-11-01'), Carbon::parse('2026-11-20'), $this->admin);
    } catch (ValidationException $exception) {
        $failure = $exception->errors();
    }
    fwrite(STDOUT, "\nDISCOVERY-OBSERVED ".json_encode(['current_source_month' => '2026-11', 'today' => '2026-11-20', 'errors' => $failure])."\n");
    expect($failure)->toBeNull()->and(SourceReading::count())->toBe(1);
});

it('discovery keeps an installation job open until a meter is actually installed', function () {
    $customer = Customer::create(['name' => 'Synthetic unfinished installation', 'status' => 'ACTIVE']);
    $connection = app(ConnectionChangeService::class)->apply($customer, null, null, $this->admin);
    $order = WorkOrder::query()->where('connection_id', $connection->id)->sole();
    discoveryOperationsRefusal(
        fn () => app(WorkOrderService::class)->complete($order, 'Crew visited the site', $this->admin),
        fn () => ['job_status' => $order->fresh()->status, 'connection_status' => $connection->fresh()->status, 'installations' => $connection->meterInstallations()->count()],
    );
});

it('discovery denies signed administrative Livewire writes after factor reset on an open page', function () {
    config(['auth.admin_two_factor' => true]);
    $this->admin->forceFill(['two_factor_secret' => encrypt('discovery-secret'), 'two_factor_confirmed_at' => now()])->save();
    $page = $this->get('/admin/customers')->assertOk();
    preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
    expect($matches)->toHaveCount(2);
    $snapshot = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $this->admin->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
    app('livewire')->flushState();
    $before = Customer::count();
    $response = $this->withHeader('X-Livewire', 'true')->postJson(app(HandleRequests::class)->getUpdateUri(), ['components' => [[
        'snapshot' => $snapshot,
        'updates' => ['name' => 'Synthetic MFA bypass customer', 'phone' => '', 'status' => 'ACTIVE'],
        'calls' => [['path' => '', 'method' => 'saveCustomer', 'params' => []]],
    ]]]);
    fwrite(STDOUT, "\nDISCOVERY-OBSERVED ".json_encode(['http_status' => $response->status(), 'new_customers' => Customer::count() - $before])."\n");
    expect(Customer::count())->toBe($before);
});

it('discovery preserves rejected installation transaction without claiming the occupied meter', function () {
    $occupied = ($this->makeConnection)();
    $customer = Customer::create(['name' => 'Synthetic second applicant', 'status' => 'ACTIVE']);
    $connection = app(ConnectionChangeService::class)->apply($customer, null, null, $this->admin);
    $meter = $occupied->meterInstallations()->first()->meter;
    expect(fn () => app(ConnectionChangeService::class)->install($connection, $meter->meter_number, '0', Carbon::parse('2026-11-20'), $this->admin))->toThrow(ValidationException::class);
    expect($connection->fresh()->status)->toBe('PENDING')->and($connection->meterInstallations()->count())->toBe(0)
        ->and($meter->fresh()->status)->toBe('INSTALLED');
});
