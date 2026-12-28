<?php

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\Payment;
use App\Models\ReconnectionRequest;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\PaymentService;
use App\Services\ReconnectionService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 10, 12)->startOfDay());
    config(['billing.reconnection_fee' => '1000.00']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->customer = Customer::create(['customer_number' => 'UI-C', 'name' => 'UI Customer', 'status' => 'ACTIVE']);
    $this->connection = Connection::create([
        'connection_number' => 'UI-CON', 'customer_id' => $this->customer->id, 'status' => 'DISCONNECTED',
    ]);
    $meter = Meter::create(['meter_number' => 'UI-M', 'status' => 'INSTALLED']);
    $installation = MeterInstallation::create([
        'connection_id' => $this->connection->id, 'meter_id' => $meter->id, 'installed_at' => '2026-01-01',
        'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
    ]);
    $reading = MeterReading::create([
        'meter_installation_id' => $installation->id, 'billing_period' => '2026-09-01',
        'reading_date' => '2026-09-02', 'reading_value' => '5.0000', 'recorded_by' => $this->admin->id,
    ]);
    $tariff = TariffSchedule::create([
        'name' => 'UI tariff', 'effective_from' => '2026-01-01', 'standing_fee' => '0.00',
        'due_days' => 15, 'created_by' => $this->admin->id,
    ]);
    $this->bill = Bill::create([
        'bill_number' => 'UI-BILL', 'connection_id' => $this->connection->id, 'meter_reading_id' => $reading->id,
        'tariff_schedule_id' => $tariff->id, 'billing_period' => '2026-09-01', 'previous_reading' => '0.0000',
        'current_reading' => '5.0000', 'consumption' => '5.0000', 'rate_per_m3' => '100.00',
        'consumption_charge' => '500.00', 'standing_fee' => '0.00', 'total_charges' => '500.00',
        'due_date' => '2026-09-16', 'status' => 'UNPAID',
    ]);
    $this->request = app(ReconnectionService::class)->request($this->connection, $this->admin);
});

it('allocates untargeted receipts oldest first and retains only excess as credit', function () {
    $ui = Livewire::test('admin.payments.record-payment')->set('method', 'CASH')->call('selectCustomer', $this->customer->id);
    $key = $ui->get('operationKey');
    $ui->set('amount', '1700.00')->call('recordPayment')->assertHasNoErrors();
    $payment = Payment::where('operation_key', $key)->firstOrFail();
    expect($this->bill->paymentAllocations()->sum('amount'))->toEqual('500.00')
        ->and($this->request->paymentAllocations()->sum('amount'))->toEqual('1000.00')
        ->and($payment->allocations()->sum('amount'))->toEqual('1500.00')
        ->and($payment->amount)->toBe('1700.00')
        ->and($ui->get('operationKey'))->not->toBe($key);
});

it('targets a fee ahead of older water debt and shows actor reason and fee balances', function () {
    Livewire::test('admin.payments.record-payment')->set('method', 'CASH')->call('selectCustomer', $this->customer->id)
        ->call('selectCharge', 'reconnection_request_id', $this->request->id)
        ->call('recordPayment')->assertHasErrors('allocationReason')
        ->set('allocationReason', 'Fee receipt specifically requested')->call('recordPayment')->assertHasNoErrors()
        ->call('viewAllocationHistory')->assertSee('Chosen by '.$this->admin->name)
        ->assertSee('Fee receipt specifically requested')->assertSee($this->request->request_number);
    expect($this->bill->paymentAllocations()->sum('amount'))->toEqual('0')
        ->and($this->request->paymentAllocations()->sum('amount'))->toEqual('1000.00');
    Livewire::test('admin.service-management.reconnections')->call('selectConnection', $this->connection->id)
        ->assertSee('Fee required')->assertSee('Fee paid')->assertSee('KES 1,000.00')
        ->assertSee('Fee outstanding')->assertSee('KES 0.00')->assertSee('Overdue water bills')->assertSee('KES 500.00');
});

it('settles other charges with targeted excess before leaving customer credit', function () {
    Livewire::test('admin.payments.record-payment')->set('method', 'CASH')->call('selectCustomer', $this->customer->id)
        ->call('selectCharge', 'reconnection_request_id', $this->request->id)
        ->set('allocationReason', 'Target fee first')->set('amount', '1700.00')->call('recordPayment')->assertHasNoErrors();
    expect($this->request->paymentAllocations()->sum('amount'))->toEqual('1000.00')
        ->and($this->bill->paymentAllocations()->sum('amount'))->toEqual('500.00')
        ->and(Payment::first()->allocations()->sum('amount'))->toEqual('1500.00');
});

it('requires independent exceptions and a reason while activation waits for confirmation', function () {
    $ui = Livewire::test('admin.service-management.reconnections')->call('selectConnection', $this->connection->id);
    $ui->call('requestFee')->call('requestFee')->assertHasNoErrors();
    expect(ReconnectionRequest::count())->toBe(1)->and($this->connection->fresh()->status)->toBe('DISCONNECTED');
    $ui->set('allowWaterArrears', true)->set('allowUnpaidFee', true)->call('approve')
        ->assertHasErrors('approvalReason');
    $ui->set('approvalReason', 'Emergency restoration')->call('approve')->assertHasNoErrors()
        ->assertSee('Emergency restoration')->assertSee($this->admin->name)
        ->assertSee('Yes — not a payment');
    expect($this->connection->fresh()->status)->toBe('DISCONNECTED')
        ->and($this->request->fresh()->status)->toBe('APPROVED');
    // The window closes once done (nothing else to reconnect), so a second click has nothing to press.
    $ui->call('confirm')->assertHasNoErrors()->assertSet('showDetail', false)->assertSee('All done');
    expect($this->connection->fresh()->status)->toBe('ACTIVE')
        ->and($this->request->fresh()->status)->toBe('CONFIRMED')
        ->and($this->connection->statusEvents()->where('event_type', 'RECONNECTION')->count())->toBe(1);
});

it('does not let one exception silently permit the other outstanding balance', function (string $flag) {
    Livewire::test('admin.service-management.reconnections')->call('selectConnection', $this->connection->id)
        ->set($flag, true)->set('approvalReason', 'One exception only')->call('approve')->assertHasErrors();
    expect($this->request->fresh()->status)->toBe('PENDING')->and($this->connection->fresh()->status)->toBe('DISCONNECTED');
})->with(['allowWaterArrears', 'allowUnpaidFee']);

it('approves fully settled requests without exceptions but still waits for actual confirmation', function () {
    Livewire::test('admin.payments.record-payment')->set('method', 'CASH')->call('selectCustomer', $this->customer->id)
        ->set('amount', '1500.00')->call('recordPayment')->assertHasNoErrors();
    $ui = Livewire::test('admin.service-management.reconnections')->call('selectConnection', $this->connection->id)
        ->call('approve')->assertHasNoErrors()->assertSee('Standard approval');
    expect($this->request->fresh()->status)->toBe('APPROVED')
        ->and($this->connection->fresh()->status)->toBe('DISCONNECTED');
    $ui->call('confirm')->assertHasNoErrors();
    expect($this->connection->fresh()->status)->toBe('ACTIVE');
});

it('recovers a committed receipt with the same UUID after a lost response without allocating twice', function () {
    $real = new PaymentService;
    $loseResponse = true;
    $this->partialMock(PaymentService::class, function ($mock) use ($real, &$loseResponse) {
        $mock->shouldReceive('recordAndAllocate')->twice()->andReturnUsing(function (...$arguments) use ($real, &$loseResponse) {
            $payment = $real->recordAndAllocate(...$arguments);
            if ($loseResponse) {
                $loseResponse = false;
                throw new RuntimeException('Simulated response loss');
            }

            return $payment;
        });
    });
    $ui = Livewire::test('admin.payments.record-payment')->set('method', 'CASH')->call('selectCustomer', $this->customer->id);
    $key = $ui->get('operationKey');
    $ui->set('amount', '1700.00')->call('recordPayment')->assertHasErrors('amount')->assertSet('operationKey', $key);
    $ui->call('recordPayment')->assertHasNoErrors();
    expect(Payment::where('operation_key', $key)->count())->toBe(1)
        ->and($this->bill->paymentAllocations()->sum('amount'))->toEqual('500.00')
        ->and($this->request->paymentAllocations()->sum('amount'))->toEqual('1000.00')
        ->and($ui->get('operationKey'))->not->toBe($key);
});

it('rejects foreign targets and mutually exclusive tampered selections', function () {
    $foreign = Customer::create(['customer_number' => 'FOREIGN', 'name' => 'Foreign', 'status' => 'ACTIVE']);
    $ui = Livewire::test('admin.payments.record-payment')->set('method', 'CASH')->call('selectCustomer', $foreign->id);
    $key = $ui->get('operationKey');
    $ui->call('selectBill', $this->bill->id)->assertHasErrors('selectedBillId')
        ->call('selectCharge', 'reconnection_request_id', $this->request->id)->assertHasErrors('target');
    $ui->set('selectedReconnectionRequestId', $this->request->id)->set('allocationReason', 'Tampered')
        ->set('amount', '1000.00')->call('recordPayment')->assertHasErrors()->assertSet('operationKey', $key);
    expect(Payment::count())->toBe(0);
    $ui->call('selectCustomer', $this->customer->id)->set('selectedBillId', $this->bill->id)
        ->set('selectedAdjustmentId', 999)->set('allocationReason', 'Two targets')->call('recordPayment')->assertHasErrors('target');
});

it('resets targets and reason when changing customers and supports opening balance targets', function () {
    $adjustment = AccountAdjustment::create([
        'customer_id' => $this->customer->id, 'type' => 'OPENING_BALANCE', 'amount' => '100.00',
        'adjustment_date' => '2026-01-01', 'reason' => 'Opening debit', 'created_by' => $this->admin->id,
    ]);
    $ui = Livewire::test('admin.payments.record-payment')->set('method', 'CASH')->call('selectCustomer', $this->customer->id)
        ->call('selectCharge', 'account_adjustment_id', $adjustment->id)->assertSet('selectedBillId', null)
        ->set('allocationReason', 'Opening balance receipt')->call('recordPayment')->assertHasNoErrors();
    expect(DB::table('payment_allocations')->where('account_adjustment_id', $adjustment->id)->sum('amount'))->toEqual('100.00');
    $ui->call('selectBill', $this->bill->id)->set('allocationReason', 'Old reason')->call('selectCustomer', $this->customer->id)
        ->assertSet('selectedBillId', null)->assertSet('selectedAdjustmentId', null)
        ->assertSet('selectedReconnectionRequestId', null)->assertSet('allocationReason', '');
});

it('hides database failures and preserves the locked payment retry key', function () {
    $this->partialMock(PaymentService::class, function ($mock) {
        $mock->shouldReceive('recordAndAllocate')->once()->andThrow(
            new QueryException('pgsql', 'private SQL', [], new Exception('private detail'))
        );
    });
    $ui = Livewire::test('admin.payments.record-payment')->set('method', 'CASH')->call('selectCustomer', $this->customer->id);
    $key = $ui->get('operationKey');
    $ui->set('amount', '50.00')->call('recordPayment')->assertHasErrors('amount')
        ->assertSet('operationKey', $key)->assertSet('amount', '50.00')->assertDontSee('private SQL')->assertDontSee('private detail');
});

it('rejects inactive administrators at action boundaries', function (string $component, string $action) {
    // The page was open when the account was switched off.
    $page = Livewire::test($component);
    $this->admin->update(['active' => false]);
    $page->call($action)->assertForbidden();
})->with([
    ['admin.service-management.reconnections', 'requestFee'],
]);

it('refuses the payment desk to an inactive administrator as soon as it opens', function () {
    $this->admin->update(['active' => false]);
    Livewire::test('admin.payments.record-payment')->assertForbidden();
    expect(Payment::count())->toBe(0);
});

it('rejects non administrators from targeted receipts and reconnection approval', function () {
    $open = Livewire::test('admin.service-management.reconnections')->call('selectConnection', $this->connection->id)
        ->set('allowWaterArrears', true)->set('allowUnpaidFee', true)->set('approvalReason', 'Unauthorised exception');
    $this->admin->update(['role' => 'METER_AGENT']);
    // Both refuse a non-administrator as soon as they open, before any receipt or request can be targeted,
    Livewire::test('admin.payments.record-payment')->assertForbidden();
    Livewire::test('admin.service-management.reconnections')->assertForbidden();
    // and a page left open from before.
    $open->call('approve')->assertForbidden();
    expect(Payment::count())->toBe(0)->and($this->request->fresh()->status)->toBe('PENDING');
});

it('hides reconnection database errors without losing the selected request', function () {
    $this->partialMock(ReconnectionService::class, function ($mock) {
        $mock->shouldReceive('approve')->once()->andThrow(
            new QueryException('pgsql', 'private SQL', [], new Exception('private detail'))
        );
    });
    Livewire::test('admin.service-management.reconnections')->call('selectConnection', $this->connection->id)
        ->set('allowWaterArrears', true)->set('allowUnpaidFee', true)->set('approvalReason', 'Exception reason')
        ->call('approve')->assertHasErrors('workflow')->assertSet('selectedRequestId', $this->request->id)
        ->assertSet('approvalReason', 'Exception reason')->assertDontSee('private SQL')->assertDontSee('private detail');
});

it('locks the payment operation UUID', function () {
    Livewire::test('admin.payments.record-payment')->set('method', 'CASH')->set('operationKey', 'tampered');
})->throws(CannotUpdateLockedPropertyException::class);

it('locks the selected reconnection request context', function () {
    Livewire::test('admin.service-management.reconnections')->set('selectedRequestId', 999);
})->throws(CannotUpdateLockedPropertyException::class);
