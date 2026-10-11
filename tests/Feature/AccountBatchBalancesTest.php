<?php

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\AccountService;
use Illuminate\Support\Facades\DB;

test('batch balances preserve the single customer formula across all connections', function () {
    $user = User::factory()->create();
    $customer = Customer::factory()->create(['customer_number' => 'BATCH-CUSTOMER']);
    $empty = Customer::factory()->create(['customer_number' => 'BATCH-EMPTY']);
    $credit = Customer::factory()->create(['customer_number' => 'BATCH-CREDIT']);
    $excluded = Customer::factory()->create(['customer_number' => 'BATCH-EXCLUDED']);
    $tariff = TariffSchedule::create([
        'name' => 'Batch tariff', 'effective_from' => '2026-01-01',
        'standing_fee' => '0.00', 'due_days' => 15, 'created_by' => $user->id,
    ]);

    foreach (['ACTIVE', 'DISCONNECTED'] as $index => $status) {
        $connection = Connection::factory()->create(['connection_number' => 'BATCH-CON-'.$index, 'customer_id' => $customer->id, 'status' => $status]);
        $meter = Meter::create(['meter_number' => 'BATCH-'.$index, 'status' => 'INSTALLED']);
        $installation = MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => $meter->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $user->id,
        ]);
        $reading = MeterReading::create([
            'meter_installation_id' => $installation->id, 'billing_period' => '2026-01-01',
            'reading_date' => '2026-01-01', 'reading_value' => '1.0000', 'recorded_by' => $user->id,
        ]);
        $bill = Bill::create([
            'bill_number' => 'BATCH-'.$index, 'connection_id' => $connection->id,
            'meter_reading_id' => $reading->id, 'tariff_schedule_id' => $tariff->id,
            'billing_period' => '2026-01-01', 'previous_reading' => '0.0000',
            'current_reading' => '1.0000', 'consumption' => '1.0000',
            'rate_per_m3' => '0.30', 'consumption_charge' => '0.30',
            'standing_fee' => '0.00', 'total_charges' => '0.30',
            'due_date' => '2026-01-15', 'status' => $index === 0 ? 'PAID' : 'VOID',
        ]);
        $payment = Payment::create([
            'payment_number' => 'BATCH-'.$index, 'customer_id' => $customer->id,
            'connection_id' => $connection->id, 'amount' => '0.10', 'method' => 'MPESA',
            'transaction_reference' => 'BATCH-'.$index, 'paid_at' => now(), 'recorded_by' => $user->id,
        ]);
        if ($index === 0) {
            PaymentAllocation::create(['payment_id' => $payment->id, 'bill_id' => $bill->id, 'amount' => '0.10']);
        }
    }

    foreach ([
        [$customer, 'OPENING_BALANCE', '0.20'],
        [$customer, 'DEBIT_ADJUSTMENT', '0.10'],
        [$customer, 'CREDIT_ADJUSTMENT', '0.05'],
        [$credit, 'CREDIT_ADJUSTMENT', '10.01'],
        [$excluded, 'DEBIT_ADJUSTMENT', '999.99'],
    ] as [$owner, $type, $amount]) {
        AccountAdjustment::create([
            'customer_id' => $owner->id, 'type' => $type, 'amount' => $amount,
            'adjustment_date' => '2026-01-01', 'reason' => 'Batch test', 'created_by' => $user->id,
        ]);
    }

    $service = app(AccountService::class);
    $balances = $service->accountBalances([$customer->id, $empty->id, $credit->id, $customer->id]);

    expect($balances)->toHaveCount(3)
        ->and($balances->get($customer->id))->toBe('0.65')
        ->and($balances->get($empty->id))->toBe('0.00')
        ->and($balances->get($credit->id))->toBe('-10.01')
        ->and($balances->has($excluded->id))->toBeFalse();

    foreach ([$customer, $empty, $credit] as $owner) {
        expect($balances->get($owner->id))->toBe($service->accountBalance($owner));
    }
});

test('batch balances use four queries regardless of customer count and deduplicate IDs', function () {
    $ids = Customer::factory()->count(50)->sequence(fn ($sequence) => ['customer_number' => 'BATCH-'.$sequence->index])->create()->pluck('id');
    $service = app(AccountService::class);
    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $balances = $service->accountBalances($ids->concat($ids));
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    expect($queries)->toHaveCount(4)
        ->and($balances)->toHaveCount(50)
        ->and($balances->unique()->all())->toBe([$ids->first() => '0.00']);
});

test('empty balance batches do not query the database', function () {
    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $balances = app(AccountService::class)->accountBalances([]);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    expect($balances)->toBeEmpty()->and($queries)->toBeEmpty();
});
