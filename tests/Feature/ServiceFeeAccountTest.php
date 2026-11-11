<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\User;
use App\Services\AccountService;
use App\Services\PaymentService;
use App\Services\ServiceFeeService;
use Illuminate\Support\Carbon;
use Tests\Support\ReferenceAccountService;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->customer = Customer::create(['customer_number' => 'SF-ACCOUNT', 'name' => 'Fee customer', 'status' => 'ACTIVE']);
    $this->connection = Connection::create(['connection_number' => 'CON-SF-ACCOUNT', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE']);
    $this->fees = app(ServiceFeeService::class);
    $this->accounts = app(AccountService::class);
});

it('includes new-service fees and their receipts in the one account balance, summary and statement', function () {
    $fee = $this->fees->create($this->connection, '1500.00', '500.00', Carbon::parse('2026-10-01'), $this->admin);
    $this->fees->recordPayment($fee, '600.00', Carbon::parse('2026-10-05'), 'MPESA', $this->admin, 'QK60000000');

    $summary = $this->accounts->summary($this->customer);
    $statement = collect($this->accounts->paginatedLedger($this->customer)->items());

    expect($summary['service_fee_outstanding'])->toBe('1400.00')
        ->and($summary['account_balance'])->toBe('1400.00')
        ->and($this->accounts->accountBalance($this->customer))->toBe('1400.00')
        ->and($this->accounts->accountBalances([$this->customer->id])->get($this->customer->id))->toBe('1400.00')
        ->and($statement->pluck('type')->all())->toBe(['SERVICE_FEE', 'PAYMENT'])
        ->and($statement->last()['balance'])->toBe('1400.00')
        ->and(app(ReferenceAccountService::class)->ledger($this->customer)->last()['balance'])->toBe('1400.00');
});

it('keeps new-service fees out of water arrears and out of the water credit pool', function () {
    $this->fees->create($this->connection, '1000.00', '0.00', Carbon::parse('2026-10-01'), $this->admin);
    app(PaymentService::class)->recordAndAllocate($this->customer, null, '300.00', 'CASH', Carbon::parse('2026-10-02'), $this->admin);

    expect($this->accounts->waterArrears($this->customer))->toBe('0.00')
        ->and($this->accounts->accountBalance($this->customer))->toBe('700.00')
        ->and(Payment::sole()->allocations()->count())->toBe(0);
});

it('lists new-service fee debt in the customer directory balance', function () {
    $this->fees->create($this->connection, '250.00', '0.00', Carbon::parse('2026-10-01'), $this->admin);
    $this->actingAs($this->admin);

    Livewire\Livewire::test('admin.customers.manage-customers')
        ->assertViewHas('customers', fn ($customers) => (string) collect($customers->items())->firstWhere('id', $this->customer->id)->account_balance === '250.00');
});
