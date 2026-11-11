<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\ServiceFee;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->connection = function (string $number, string $customerStatus = 'ACTIVE', string $connectionStatus = 'ACTIVE') {
        $customer = Customer::create(['customer_number' => 'C-'.$number, 'name' => 'Customer '.$number,
            'phone' => '0700000000', 'status' => $customerStatus]);

        return Connection::create(['customer_id' => $customer->id, 'connection_number' => $number,
            'zone' => 'Search Zone', 'address' => 'Address', 'connected_at' => '2026-10-01', 'status' => $connectionStatus]);
    };
    $this->fee = fn ($connection, $standard = '0.10', $piping = '0.20') => ServiceFee::create([
        'connection_id' => $connection->id, 'standard_fee' => $standard, 'piping_fee' => $piping,
        'assessed_at' => '2026-10-01', 'created_by' => $this->admin->id,
    ]);
    // A fee receipt is an ordinary payment allocated to the fee.
    $this->payment = function ($fee, $amount, $reference = null) {
        $payment = Payment::create([
            'payment_number' => 'PAY-'.Str::uuid(), 'customer_id' => $fee->connection->customer_id,
            'connection_id' => $fee->connection_id, 'amount' => $amount, 'method' => 'CASH',
            'paid_at' => '2026-10-01', 'recorded_by' => $this->admin->id, 'transaction_reference' => $reference,
        ]);
        $payment->allocations()->create(['service_fee_id' => $fee->id, 'amount' => $amount]);

        return $payment;
    };
});

it('filters exact balances before paginating and preserves customer eligibility and ordering', function () {
    for ($i = 0; $i < 27; $i++) {
        $fee = ($this->fee)(($this->connection)(sprintf('A%03d', $i)));
        ($this->payment)($fee, '0.10');
        ($this->payment)($fee, '0.20');
    }
    $overpaid = ($this->fee)(($this->connection)('B-overpaid'));
    ($this->payment)($overpaid, '0.31');

    ($this->connection)('B-inactive', 'INACTIVE');
    $ids = [];
    for ($i = 0; $i < 27; $i++) {
        $connection = ($this->connection)(sprintf('Z%03d', $i), 'ACTIVE', $i === 2 ? 'DISCONNECTED' : 'ACTIVE');
        $ids[] = $connection->id;
        if ($i === 0) {
            $fee = ($this->fee)($connection);
            ($this->payment)($fee, '0.29');
        } elseif ($i === 1) {
            ($this->fee)($connection);
        }
    }
    $ui = Livewire::test('admin.service-management.new-service-fees')
        ->assertViewHas('serviceFeeAttention', fn ($page) => $page->total() === 2)
        ->call('showAttention', 'all')
        ->assertViewHas('serviceFeeAttention', fn ($page) => $page->total() === 27
            && $page->pluck('id')->all() === array_slice($ids, 0, 25)
            && $page->first()->fee_balance === '0.01'
            && $page->first()->fee_attention_status === 'PARTIALLY PAID'
            && $page->getCollection()[1]->fee_attention_status === 'UNPAID'
            && $page->getCollection()[2]->fee_attention_status === 'UNALLOCATED');
    $ui->call('gotoPage', 2, 'attentionPage')
        ->assertViewHas('serviceFeeAttention', fn ($page) => $page->total() === 27
            && $page->pluck('id')->all() === array_slice($ids, 25));
});

it('uses one aggregate and skips the worklist while paginating selected payment history', function () {
    $connection = ($this->connection)('SELECTED');
    $fee = ($this->fee)($connection, '1.00', '0.00');
    $payments = [];
    for ($i = 0; $i < 27; $i++) {
        $payments[] = ($this->payment)($fee, '0.01', 'REF-'.$i)->id;
    }
    $ui = Livewire::test('admin.service-management.new-service-fees');
    DB::enableQueryLog();
    DB::flushQueryLog();
    $ui->call('selectConnection', $connection->id)
        ->assertViewHas('serviceFeeAttention', fn ($rows) => $rows->isEmpty())
        ->assertViewHas('paid', '0.27')->assertViewHas('balance', '0.73')
        ->assertViewHas('status', 'PARTIALLY_PAID')
        ->assertViewHas('payments', fn ($page) => $page->total() === 27 && $page->count() === 25
            && $page->pluck('id')->all() === array_slice(array_reverse($payments), 0, 25));
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();
    expect($queries->filter(fn ($sql) => str_contains(strtolower($sql), 'sum(')))->toHaveCount(1)
        ->and($queries->filter(fn ($sql) => str_contains($sql, '"status" =')))->toHaveCount(0);
    $ui->call('gotoPage', 2, 'paymentsPage')->assertViewHas('paid', '0.27')
        ->assertViewHas('balance', '0.73')
        ->assertViewHas('payments', fn ($page) => $page->count() === 2 && $page->total() === 27);
    $ui->call('clearSelection')->call('selectConnection', $connection->id)
        ->assertViewHas('payments', fn ($page) => $page->currentPage() === 1);
});

it('preserves decimal status semantics for selected fees', function ($required, $paid, $balance, $status) {
    $connection = ($this->connection)('DECIMAL');
    $fee = ($this->fee)($connection, $required, '0.00');
    if ($paid !== '0.00') {
        ($this->payment)($fee, $paid);
    }
    Livewire::test('admin.service-management.new-service-fees')->call('selectConnection', $connection->id)
        ->assertViewHas('required', $required)->assertViewHas('paid', $paid)
        ->assertViewHas('balance', $balance)->assertViewHas('status', $status);
})->with([
    ['0.30', '0.00', '0.30', 'UNPAID'],
    ['0.30', '0.30', '0.00', 'PAID'],
    ['0.30', '0.31', '-0.01', 'PAID'],

]);

it('preserves the search threshold and finds paid fees and inactive customers', function () {
    $connection = ($this->connection)('SEARCH-PAID', 'INACTIVE');
    $fee = ($this->fee)($connection);
    ($this->payment)($fee, '0.30');
    Livewire::test('admin.service-management.new-service-fees')->set('search', 'S')
        ->assertViewHas('connections', fn ($rows) => $rows->isEmpty())
        ->set('search', ' search-paid ')
        ->assertViewHas('connections', fn ($rows) => $rows->pluck('id')->all() === [$connection->id])
        ->set('search', 'search zone')
        ->assertViewHas('connections', fn ($rows) => $rows->pluck('id')->all() === [$connection->id]);
});
