<?php

use App\Models\AccountAdjustment;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\CollectionsWorklist;
use App\Services\AccountService;
use App\Services\AccountSettlementService;
use App\Services\ReadingService;
use Carbon\Carbon;

/*
 * What a customer owes in water, and how much of it is overdue, has one definition (AccountService's SQL
 * queries). Disconnection (collections) and reconnection (the *For() methods) must always agree.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['sms.paused' => false, 'sms.test_mode' => false, 'sms.send.payment_received' => false, 'sms.send.bill_issued' => false,
        'billing.reconnection_fee' => '1000.00', 'billing.collections.disconnect_after_days' => 30, 'billing.collections.disconnect_min_arrears' => '1000.00']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'WA', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $this->customer = Customer::create(['customer_number' => 'WA-1', 'name' => 'Arrears Customer', 'status' => 'ACTIVE', 'phone' => '0712345678']);
    $connection = Connection::create(['connection_number' => 'WA-CON-1', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $this->installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'WA-M-1', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
    // KES 1,200 for September, issued 1 October, due 16 October: 35 days overdue today.
    $this->travelTo(Carbon::parse('2026-10-01 09:00:00', 'Africa/Nairobi'));
    app(ReadingService::class)->record($this->installation, Carbon::parse('2026-09-01'), Carbon::parse('2026-10-01'), '12', $this->admin);
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
});

it('does not let an undone debit hide an overdue bill from the disconnection list', function () {
    // A KES 800 debit typed on 25 October (due 9 November) and then undone: it no longer exists for the customer.
    $debit = AccountAdjustment::create(['customer_id' => $this->customer->id, 'type' => 'DEBIT_ADJUSTMENT', 'amount' => '800.00',
        'adjustment_date' => '2026-10-25', 'reason' => 'Typed in error', 'created_by' => $this->admin->id]);
    app(AccountSettlementService::class)->undoAdjustment($debit, 'Typed in error', $this->admin);

    $accounts = app(AccountService::class);
    expect($accounts->accountBalance($this->customer))->toBe('1200.00')
        ->and($accounts->overdueWaterArrears($this->customer))->toBe('1200.00');

    // The whole September bill is more than 30 days overdue, so the customer is due for disconnection.
    $row = app(CollectionsWorklist::class)->dueForDisconnection()->get()->firstWhere('id', $this->customer->id);
    expect($row)->not->toBeNull()
        ->and((string) $row->since)->toStartWith('2026-10-16');
});

it('links credits made before the link columns from their reference, the earliest for each', function () {
    $debit = AccountAdjustment::create(['customer_id' => $this->customer->id, 'type' => 'DEBIT_ADJUSTMENT', 'amount' => '800.00',
        'adjustment_date' => '2026-10-25', 'reason' => 'Typed in error', 'created_by' => $this->admin->id]);
    $credit = fn (string $reference) => AccountAdjustment::create(['customer_id' => $this->customer->id, 'type' => 'CREDIT_ADJUSTMENT', 'amount' => '800.00',
        'adjustment_date' => '2026-11-01', 'reason' => 'Undo', 'reference' => $reference, 'created_by' => $this->admin->id]);
    $first = $credit(AccountSettlementService::UNDO_PREFIX.$debit->id);
    $second = $credit(AccountSettlementService::UNDO_PREFIX.$debit->id);
    $orphan = $credit(AccountSettlementService::UNDO_PREFIX.'999999');

    (require database_path('migrations/2026_11_29_000002_link_undo_and_waive_credits_by_id.php'))->backfill();

    expect($first->fresh()->undoes_adjustment_id)->toBe($debit->id)
        ->and($second->fresh()->undoes_adjustment_id)->toBeNull()
        ->and($orphan->fresh()->undoes_adjustment_id)->toBeNull()
        ->and(AccountSettlementService::cannotUndo($debit->fresh()))->toBe('This debit was already undone.');
});
