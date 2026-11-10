<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\ServiceFee;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\AccountAdjustmentService;
use App\Services\MeterReadingCorrectionService;
use App\Services\MeterService;
use App\Services\ReconnectionService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function migrationHoldUiMessage(): string
{
    return 'This customer is on migration hold. Customer-specific service and financial operations are unavailable. Migration holds cannot be released here.';
}

function migrationHoldUiCapture(Closure $action): array
{
    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        $result = $action();

        return [$result, DB::getQueryLog()];
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
}

function migrationHoldUiState(): array
{
    $state = [];
    foreach ([
        'customers', 'connections', 'meters', 'meter_installations', 'meter_readings',
        'meter_reading_corrections', 'bills', 'bill_revisions', 'payments', 'payment_allocations',
        'payment_allocation_operations', 'payment_allocation_adjustments', 'account_adjustments',
        'service_fees', 'service_fee_payments', 'reconnection_requests', 'reconnection_approvals',
        'connection_status_events',
    ] as $table) {
        $state[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    return $state;
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-19 12:00:00'));
    config(['billing.reconnection_fee' => '1000.00']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->customer = Customer::factory()->create(['customer_number' => null, 'name' => 'Synthetic hold UI customer'])->fresh();
    $this->connection = Connection::factory()->create([
        'connection_number' => null, 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01',
    ]);
    $meter = Meter::create(['meter_number' => 'HOLD-UI-'.Str::uuid(), 'status' => 'INSTALLED']);
    $this->installation = MeterInstallation::create([
        'connection_id' => $this->connection->id, 'meter_id' => $meter->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '100.0000', 'created_by' => $this->admin->id,
    ]);
    $tariff = TariffSchedule::create([
        'name' => 'Synthetic hold UI tariff', 'effective_from' => '2026-01-01',
        'standing_fee' => '0.00', 'due_days' => 15, 'created_by' => $this->admin->id,
    ]);
    $tariff->brackets()->create(['min_consumption' => '0.0000', 'max_consumption' => null, 'rate_per_m3' => '10.00']);
    $this->reading = MeterReading::create([
        'meter_installation_id' => $this->installation->id, 'billing_period' => '2026-09-01',
        'reading_date' => '2026-09-02', 'reading_value' => '110.0000', 'reading_purpose' => 'BILLING',
        'recorded_by' => $this->admin->id,
    ]);
    Bill::create([
        'bill_number' => 'HOLD-UI-BILL', 'connection_id' => $this->connection->id,
        'meter_reading_id' => $this->reading->id, 'tariff_schedule_id' => $tariff->id,
        'billing_period' => '2026-09-01', 'previous_reading' => '100.0000', 'current_reading' => '110.0000',
        'consumption' => '10.0000', 'rate_per_m3' => '10.00', 'consumption_charge' => '100.00',
        'standing_fee' => '0.00', 'total_charges' => '100.00', 'due_date' => '2026-09-16', 'status' => 'UNPAID',
    ]);
    $this->placeHold = fn () => $this->customer->fresh()->forceFill(['migration_hold' => true])->save();
    $this->uiFor = function (string $entry) {
        $reading = $this->reading;
        if ($entry === 'correctMonitoring') {
            $reading = MeterReading::create([
                'meter_installation_id' => $this->installation->id, 'billing_period' => '2026-09-01',
                'reading_date' => '2026-09-03', 'reading_value' => '111.0000', 'reading_purpose' => 'MONITORING',
                'recorded_by' => $this->admin->id,
            ]);
        }
        if (in_array($entry, ['request', 'approve', 'confirm', 'operationalReading'], true)) {
            $this->connection->update(['status' => 'DISCONNECTED']);
        }
        if (in_array($entry, ['approve', 'confirm'], true)) {
            $request = app(ReconnectionService::class)->request($this->connection, $this->admin);
            if ($entry === 'confirm') {
                app(ReconnectionService::class)->approve($request, $this->admin, true, true, 'Synthetic exceptions');
            }
        }
        if ($entry === 'serviceFeePayment') {
            ServiceFee::create([
                'connection_id' => $this->connection->id, 'standard_fee' => '50.00', 'piping_fee' => '0.00',
                'assessed_at' => today(), 'created_by' => $this->admin->id,
            ]);
        }

        return match ($entry) {
            'replacement' => Livewire::test('admin.customers.replace-meter', [
                'connectionId' => $this->connection->id, 'installationId' => $this->installation->id, 'openOnMount' => true,
            ])->set('replacementDate', '2026-10-19')->set('oldMeterFinalReading', '110.0000')
                ->set('newMeterNumber', 'HOLD-UI-NEW')->set('newMeterInitialReading', '0.0000')->set('replacementReason', 'Synthetic replacement'),
            'correctBilling', 'correctMonitoring' => Livewire::test('admin.readings.correct-reading')->call('selectReading', $reading->id)
                ->set('correctedValue', $entry === 'correctBilling' ? '108.0000' : '112.0000')->set('reason', 'Synthetic correction'),
            'adjustment' => Livewire::test('admin.billing.record-account-adjustment', ['customerId' => $this->customer->id])
                ->set('amount', '10.00')->set('adjustmentDate', '2026-10-19')->set('reason', 'Synthetic adjustment'),
            'connection' => Livewire::test('admin.customers.customer-connections', ['customerId' => $this->customer->id])
                ->call('createConnection')->set('connectedAt', '2026-10-19')->set('meterNumber', 'HOLD-UI-NEW')->set('initialReading', '0.0000'),
            'billingReading', 'monitoringReading', 'operationalReading' => Livewire::test('meter-readings.record-reading')->call('selectConnection', $this->connection->id)
                ->set('billingPeriod', '2026-10-01')->set('readingDate', '2026-10-12')->set('currentReading', '120.0000')
                ->set('readingPurpose', $entry === 'billingReading' ? 'BILLING' : 'MONITORING')
                ->set('operationalContext', $entry === 'operationalReading' ? 'INVESTIGATION' : '')->set('notes', 'Synthetic reading'),
            'serviceFeeAssessment' => Livewire::test('admin.service-management.new-service-fees')->call('selectConnection', $this->connection->id)
                ->set('standardFee', '50.00')->set('pipingFee', '0.00')->set('assessedAt', '2026-10-19'),
            'serviceFeePayment' => Livewire::test('admin.service-management.new-service-fees')->call('selectConnection', $this->connection->id)
                ->set('paymentAmount', '10.00')->set('paymentDate', '2026-10-19')->set('paymentMethod', 'CASH'),
            'receipt' => Livewire::test('admin.payments.record-payment')->call('selectCustomer', $this->customer->id)
                ->set('amount', '10.00')->set('method', 'CASH')->set('paidAt', '2026-10-19T12:00'),
            'request', 'approve', 'confirm' => Livewire::test('admin.service-management.reconnections')->call('selectConnection', $this->connection->id)
                ->set('notes', 'Synthetic reconnection')->set('allowWaterArrears', true)->set('allowUnpaidFee', true)
                ->set('approvalReason', 'Synthetic exceptions')->set('effectiveDate', '2026-10-19'),
        };
    };
});

dataset('migration hold operational forms', [
    'replacement' => ['replacement', 'save', 'newMeterNumber', 'HOLD-UI-NEW'],
    'billing correction' => ['correctBilling', 'correctReading', 'reason', 'Synthetic correction'],
    'monitoring correction' => ['correctMonitoring', 'correctReading', 'reason', 'Synthetic correction'],
    'account adjustment' => ['adjustment', 'save', 'amount', '10.00'],
    'new connection' => ['connection', 'saveConnection', 'meterNumber', 'HOLD-UI-NEW'],
    'billing reading' => ['billingReading', 'recordReading', 'currentReading', '120.0000'],
    'monitoring reading' => ['monitoringReading', 'recordReading', 'currentReading', '120.0000'],
    'administrator operational monitoring' => ['operationalReading', 'recordReading', 'currentReading', '120.0000'],
    'service fee assessment' => ['serviceFeeAssessment', 'createServiceFee', 'standardFee', '50.00'],
    'service fee payment' => ['serviceFeePayment', 'recordPayment', 'paymentAmount', '10.00'],
    'global receipt' => ['receipt', 'recordPayment', 'amount', '10.00'],
    'reconnection request' => ['request', 'requestFee', 'notes', 'Synthetic reconnection'],
    'reconnection approval' => ['approve', 'approve', 'approvalReason', 'Synthetic exceptions'],
    'reconnection confirmation' => ['confirm', 'confirm', 'effectiveDate', '2026-10-19'],
]);

it('shows the safe account-level hold error and retains stale forms without domain writes', function (string $entry, string $action, string $field, string $value) {
    $ui = ($this->uiFor)($entry)->assertDontSee('This customer is on migration hold.');
    $successBefore = $ui->get('successMessage');
    $keyProperty = match ($entry) {
        'adjustment', 'serviceFeePayment', 'receipt' => 'operationKey',
        'request' => 'requestOperationKey',
        default => null,
    };
    $key = $keyProperty ? $ui->get($keyProperty) : null;
    ($this->placeHold)();
    $before = migrationHoldUiState();
    [, $queries] = migrationHoldUiCapture(fn () => $ui->call($action));
    $ui->assertHasErrors('customer')->assertSee(migrationHoldUiMessage())->assertSeeHtml('role="alert"')
        ->assertSet($field, $value)->assertSet('successMessage', $successBefore)
        ->assertNotDispatched('meter-replaced')->assertNotDispatched('meter-reading-corrected')->assertNotDispatched('account-adjustment-recorded');
    if ($keyProperty) {
        $ui->assertSet($keyProperty, $key);
    }
    if ($entry === 'replacement') {
        $ui->assertSet('showForm', true)->assertHasNoErrors('replacement');
    } elseif ($entry === 'connection') {
        $ui->assertSet('showConnectionForm', true);
    } elseif (str_starts_with($entry, 'correct')) {
        $ui->assertSet('errorMessage', '');
    } elseif ($entry === 'serviceFeePayment') {
        $ui->assertHasNoErrors('paymentAmount');
    }
    expect(array_values(array_filter($queries, fn ($query) => preg_match('/^\s*(insert|update|delete)\b/i', $query['query']))))->toBe([])
        ->and(migrationHoldUiState())->toBe($before)->and($this->customer->fresh()->migration_hold)->toBeTrue();
})->with('migration hold operational forms');

it('preserves successful native operational forms', function (string $entry, string $action, string $field, string $value) {
    ($this->uiFor)($entry)->call($action)->assertHasNoErrors()->assertDontSee('This customer is on migration hold.');
    expect($this->customer->fresh()->migration_hold)->toBeFalse();
})->with('migration hold operational forms');

it('renders hold banners from existing selected models without additional read queries', function (string $entry) {
    $ui = $entry === 'manage'
        ? Livewire::test('admin.customers.manage-customers')->call('selectCustomer', $this->customer->id)
        : ($this->uiFor)($entry);
    [, $nativeQueries] = migrationHoldUiCapture(fn () => $ui->call('$refresh'));
    $ui->assertDontSee('This customer is on migration hold.');
    ($this->placeHold)();
    [, $heldQueries] = migrationHoldUiCapture(fn () => $ui->call('$refresh'));
    $ui->assertSee(migrationHoldUiMessage())->assertSeeHtml('role="status"');
    expect(array_column($heldQueries, 'query'))->toBe(array_column($nativeQueries, 'query'));
})->with(['manage', 'connection', 'correctBilling', 'receipt', 'billingReading', 'serviceFeeAssessment', 'request']);

it('reactivates through the lifecycle customer lock without clearing a hold or reconnecting service', function (bool $held) {
    $customer = Customer::factory()->create(['customer_number' => null, 'status' => 'INACTIVE']);
    $connection = Connection::factory()->create(['connection_number' => null, 'customer_id' => $customer->id, 'status' => 'DISCONNECTED']);
    if ($held) {
        $customer->forceFill(['migration_hold' => true])->save();
    }
    $ui = Livewire::test('admin.customers.manage-customers')->call('selectCustomer', $customer->id);
    $before = migrationHoldUiState();
    [, $queries] = migrationHoldUiCapture(fn () => $ui->call('reactivateCustomer', $customer->id));
    $ui->assertHasNoErrors()->assertSet('selectedCustomerId', $customer->id)->assertSee($customer->name.' has been reactivated.');
    $locks = array_values(array_filter($queries, fn ($query) => str_contains($query['query'], 'from "customers"') && str_contains(strtolower($query['query']), 'for update')));
    expect($locks)->toHaveCount(1)->and($locks[0]['bindings'])->toBe([$customer->id])
        ->and($customer->fresh()->status)->toBe('ACTIVE')->and($customer->fresh()->migration_hold)->toBe($held)
        ->and($connection->fresh()->status)->toBe('DISCONNECTED');
    $after = migrationHoldUiState();
    unset($before['customers'], $after['customers']);
    expect($after)->toBe($before);
    if ($held) {
        $ui->assertSee(migrationHoldUiMessage())->assertSee('Activating the customer account does not release this hold or reconnect service.');
    }
})->with([false, true]);

it('permits held contact and valid account-status edits and keeps the explanatory banner', function () {
    $this->connection->update(['status' => 'DISCONNECTED']);
    ($this->placeHold)();
    $ui = Livewire::test('admin.customers.manage-customers')->call('selectCustomer', $this->customer->id)
        ->assertSee(migrationHoldUiMessage())->call('editCustomer', $this->customer->id)
        ->assertSee('Contact and account-status edits and genuine disconnection remain available.')
        ->set('name', 'Updated held contact')->set('phone', '0700000000')->set('status', 'INACTIVE')
        ->call('saveCustomer')->assertHasNoErrors()->assertSee('Customer updated successfully.')
        ->assertSee(migrationHoldUiMessage());
    expect($this->customer->fresh()->name)->toBe('Updated held contact')->and($this->customer->fresh()->phone)->toBe('0700000000')
        ->and($this->customer->fresh()->status)->toBe('INACTIVE')->and($this->customer->fresh()->migration_hold)->toBeTrue();
    $ui->call('reactivateCustomer', $this->customer->id)->assertHasNoErrors()->assertSee(migrationHoldUiMessage());
    expect($this->customer->fresh()->status)->toBe('ACTIVE')->and($this->customer->fresh()->migration_hold)->toBeTrue()
        ->and($this->connection->fresh()->status)->toBe('DISCONNECTED');
});

it('retains the active-service restriction on held customer deactivation', function () {
    ($this->placeHold)();
    Livewire::test('admin.customers.manage-customers')->call('selectCustomer', $this->customer->id)
        ->call('requestDeactivateCustomer', $this->customer->id)->assertSet('showDeactivateConfirmation', false)
        ->assertSee('Disconnect the active service before deactivating the customer account.')->assertSee(migrationHoldUiMessage());
    expect($this->customer->fresh()->status)->toBe('ACTIVE')->and($this->customer->fresh()->migration_hold)->toBeTrue();
});

it('keeps genuine nonfinancial disconnection available for a held inactive customer', function () {
    $customer = Customer::factory()->create(['customer_number' => null, 'status' => 'INACTIVE']);
    $connection = Connection::factory()->create([
        'connection_number' => null, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01',
    ]);
    $customer->forceFill(['migration_hold' => true])->save();
    $before = migrationHoldUiState();
    Livewire::test('admin.service-management.disconnections')->call('selectConnection', $connection->id)
        ->set('reason', 'Synthetic safety disconnection')->call('disconnect')->assertHasNoErrors()
        ->assertSee('Current service status: DISCONNECTED.');
    $after = migrationHoldUiState();
    unset($before['connections'], $after['connections'], $before['connection_status_events'], $after['connection_status_events']);
    expect($after)->toBe($before)->and($connection->fresh()->status)->toBe('DISCONNECTED')
        ->and($customer->fresh()->status)->toBe('INACTIVE')->and($customer->fresh()->migration_hold)->toBeTrue()
        ->and($connection->statusEvents()->firstOrFail()->reconnection_fee)->toBeNull();
});

it('still hides database errors rather than rendering exception details', function (string $entry, string $action, string $service, string $method, string $message) {
    $ui = ($this->uiFor)($entry);
    $this->partialMock($service, function ($mock) use ($method) {
        $mock->shouldReceive($method)->once()->andThrow(new QueryException(
            'pgsql', 'private operational SQL', [], new Exception('private database detail'),
        ));
    });
    $before = migrationHoldUiState();
    $ui->call($action)->assertSee($message)->assertDontSee('private operational SQL')->assertDontSee('private database detail');
    expect(migrationHoldUiState())->toBe($before);
})->with([
    ['replacement', 'save', MeterService::class, 'replaceMeter', 'We could not replace the meter. Please try again, or contact support if this continues.'],
    ['correctBilling', 'correctReading', MeterReadingCorrectionService::class, 'correct', 'Unable to correct the reading. Please try again or contact support.'],
    ['adjustment', 'save', AccountAdjustmentService::class, 'record', 'Unable to record adjustment. Please try again.'],
]);

it('escapes validation messages when displaying the customer error', function () {
    $ui = ($this->uiFor)('correctBilling');
    $message = 'This customer is on migration hold. <script>alert("unsafe")</script>';
    $this->partialMock(MeterReadingCorrectionService::class, function ($mock) use ($message) {
        $mock->shouldReceive('correct')->once()->andThrow(ValidationException::withMessages(['customer' => $message]));
    });
    $ui->call('correctReading')->assertHasErrors('customer')->assertSee($message)->assertDontSeeHtml('<script>alert("unsafe")</script>')
        ->assertSet('errorMessage', '')->assertSet('reason', 'Synthetic correction');
});
