<?php

use App\Models\Customer;
use App\Models\User;
use App\Queries\CashUp;
use App\Services\CashDepositService;
use App\Services\PaymentReversalService;
use App\Services\PaymentService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-15 18:00:00', 'Africa/Nairobi'));
    config(['app.business_timezone' => 'Africa/Nairobi', 'sms.send.payment_received' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true, 'name' => 'Office Admin']);
    $this->actingAs($this->admin);
    $this->customer = Customer::create(['customer_number' => 'CU-1', 'name' => 'Cash Customer', 'status' => 'ACTIVE']);
    $pay = fn (string $amount, string $method, string $ref, string $at) => app(PaymentService::class)
        ->recordAndAllocate($this->customer, null, $amount, $method, CarbonImmutable::parse($at, 'Africa/Nairobi'), $this->admin, $ref);
    $pay('1000', 'CASH', 'C1', '2026-11-15 08:00');
    $pay('500', 'CASH', 'C2', '2026-11-15 17:30');
    $this->mpesa = $pay('2000', 'MPESA', 'QK12AB34CD', '2026-11-15 10:00');
    $pay('700', 'CASH', 'C3', '2026-11-14 12:00');
});

it('totals a Nairobi day by method and recorder, excluding reversed payments, and tracks cash to bank', function () {
    app(PaymentReversalService::class)->reverse($this->mpesa, $this->admin, 'Duplicate entry');
    app(CashDepositService::class)->record(Carbon::parse('2026-11-15'), '1200', 'SLIP-9', $this->admin);

    $day = app(CashUp::class)->day(Carbon::parse('2026-11-15'));

    expect($day['total'])->toBe('1500.00')->and($day['count'])->toBe(2)
        ->and($day['byMethod']->pluck('total', 'method')->map(fn ($t) => (string) $t)->all())->toBe(['CASH' => '1500.00'])
        ->and($day['byRecorder']->first()->recorder)->toBe('Office Admin')
        ->and($day['reversals'])->toHaveCount(1)
        ->and($day['cashReceived'])->toBe('2200.00')->and($day['cashBanked'])->toBe('1200.00')->and($day['cashOnHand'])->toBe('1000.00');
});

it('builds the month journal for the accountant', function () {
    app(CashDepositService::class)->record(Carbon::parse('2026-11-15'), '1200', 'SLIP-9', $this->admin);
    $journal = collect(app(CashUp::class)->monthJournal(Carbon::parse('2026-11-01')));

    expect($journal->where('kind', 'Received: cash')->pluck('amount', 'date')->all())->toBe(['2026-11-14' => '700.00', '2026-11-15' => '1500.00'])
        ->and($journal->where('kind', 'Cash banked')->first()['amount'])->toBe('1200.00');
});

it('records a deposit and downloads the journal from the finance page', function () {
    Livewire::test('admin.reports.cash-up')
        ->set('depositAmount', '1000')->set('depositReference', 'SLIP-1')
        ->call('bank')->assertHasNoErrors()->assertSee('SLIP-1')
        ->call('exportJournal')->assertFileDownloaded('accounts-2026-11.csv');

    $this->get(route('admin.reports.finance', ['tab' => 'cashup']))->assertOk()->assertSee('Cash not yet banked');
});
