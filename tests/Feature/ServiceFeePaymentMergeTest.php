<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\ServiceFee;
use App\Models\User;
use App\Services\AccountService;
use App\Services\ServiceFeeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->customer = Customer::create(['customer_number' => 'MERGE-1', 'name' => 'Merge customer', 'status' => 'ACTIVE']);
    $this->connection = Connection::create(['connection_number' => 'CON-MERGE-1', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE']);
    $this->fee = ServiceFee::create([
        'connection_id' => $this->connection->id, 'standard_fee' => '1000.00', 'piping_fee' => '250.00',
        'assessed_at' => '2026-10-01', 'created_by' => $this->admin->id,
    ]);
});

it('copies existing fee payments into payments allocated to their fee, and rolls back cleanly', function () {
    $migration = require database_path('migrations/2026_11_12_000000_merge_service_fee_payments_into_payments.php');
    $migration->down();
    $legacyId = DB::table('service_fee_payments')->insertGetId([
        'service_fee_id' => $this->fee->id, 'amount' => '400.00', 'payment_date' => '2026-10-05', 'method' => 'MPESA',
        'transaction_reference' => 'QX12', 'notes' => 'Deposit', 'recorded_by' => $this->admin->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $migration->up();

    $payment = Payment::query()->where('legacy_service_fee_payment_id', $legacyId)->sole();
    $allocation = $payment->allocations()->sole();
    expect($payment->customer_id)->toBe($this->customer->id)
        ->and($payment->connection_id)->toBe($this->connection->id)
        ->and($payment->amount)->toBe('400.00')
        ->and($payment->paid_at->toDateString())->toBe('2026-10-05')
        ->and($payment->transaction_reference)->toBe('QX12')
        ->and($allocation->service_fee_id)->toBe($this->fee->id)
        ->and($allocation->amount)->toBe('400.00')
        ->and(DB::table('payment_allocation_operations')->where('payment_allocation_id', $allocation->id)->count())->toBe(1)
        ->and(app(ServiceFeeService::class)->paid($this->fee))->toBe('400.00')
        ->and(app(AccountService::class)->summary($this->customer)['unallocated_credit'])->toBe('0.00')
        ->and(app(AccountService::class)->accountBalance($this->customer))->toBe('850.00');

    $migration->down();
    expect(Payment::count())->toBe(0)->and(DB::table('service_fee_payments')->count())->toBe(1);
    $migration->up();
});

it('records a new-service fee receipt from the main payment screen', function () {
    $this->actingAs($this->admin);

    Livewire::test('admin.payments.record-payment')->set('method', 'CASH')
        ->call('selectCustomer', $this->customer->id)
        ->assertSee('New service fee')
        ->call('selectCharge', 'service_fee_id', $this->fee->id)
        ->assertSet('amount', '1250.00')
        ->set('amount', '500.00')
        ->set('allocationReason', 'Connection fee instalment')
        ->call('recordPayment')
        ->assertHasNoErrors();

    expect(app(ServiceFeeService::class)->paid($this->fee))->toBe('500.00')
        ->and(Payment::sole()->allocations()->sole()->service_fee_id)->toBe($this->fee->id);
});

it('rejects a fee receipt larger than the remaining fee balance', function () {
    expect(fn () => app(ServiceFeeService::class)->recordPayment($this->fee, '1250.01', now(), 'CASH', $this->admin))
        ->toThrow(ValidationException::class, 'remaining New Service Fee balance');
    expect(Payment::count())->toBe(0);
});
