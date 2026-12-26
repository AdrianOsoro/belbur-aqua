<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\AccountService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Sms\CustomerNotifications;
use App\Support\Decimal;
use Carbon\Carbon;

// Customers asked how to pay the ".34" of a bill (client, 26 Dec 2026): texts ask for whole shillings, rounded up. The
// bill and the account keep their cents, and what is paid over is credit like any overpayment.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['billing.business.mpesa_paybill' => '522533', 'billing.business.mpesa_account' => '8104670']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Cents', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $this->customer = Customer::create(['customer_number' => 'UP-1', 'name' => 'Rounded Up', 'status' => 'ACTIVE', 'phone' => '0712345678']);
    $connection = Connection::create(['connection_number' => 'UP-CON', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'UP-M', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
    $this->bill = app(ReadingService::class)->record($installation, Carbon::parse('2026-10-01'), Carbon::parse('2026-11-19'), '14.2334', $this->admin);
    $this->texts = app(CustomerNotifications::class);
});

it('rounds what is to pay up to whole shillings, never down and never below nothing', function (string $amount, string $shown) {
    expect(Decimal::toPay($amount))->toBe($shown);
})->with([
    ['1523.34', '1,524'], ['1523.01', '1,524'], ['1523.99', '1,524'], ['1523.00', '1,523'], ['0.01', '1'], ['0.00', '0'], ['-20.50', '0'], ['999.50', '1,000'],
]);

it('asks for whole shillings in the bill text while the bill keeps its cents', function () {
    expect((string) $this->bill->total_charges)->toBe('1523.34')
        ->and($this->texts->billBody($this->bill))->toContain('Bill KES 1,523.34. TOTAL DUE KES 1,524. Pay by ')
        ->and($this->texts->correctedBillBody($this->bill))->toContain('KES 1,523.34. TOTAL DUE now: KES 1,524.');
});

it('turns the shilling rounded up into credit once it is paid, and not before', function () {
    expect(app(AccountService::class)->accountBalance($this->customer))->toBe('1523.34');

    $payment = app(PaymentService::class)->recordAndAllocate($this->customer, null, '1524.00', 'CASH', now(), $this->admin);

    expect(app(AccountService::class)->accountBalance($this->customer))->toBe('-0.66')
        ->and($this->bill->fresh()->status->value ?? $this->bill->fresh()->status)->toBe('PAID')
        ->and($this->texts->receiptBody($payment))->toContain('You have KES 0.66 credit');
});

it('asks for the same whole amount in reminders, warnings and receipts', function () {
    $payment = app(PaymentService::class)->recordAndAllocate($this->customer, null, '500.00', 'CASH', now(), $this->admin);

    expect($this->texts->reminderBody($this->bill, '1023.34'))->toContain('KES 1,024 of your')
        ->and($this->texts->warningBody($this->customer, '1023.34', '4 Dec 2026'))->toContain('KES 1,024 on your water account')
        ->and($this->texts->receiptBody($payment))->toContain('You now owe KES 1,024.');
});

it('prints the whole amount to pay on the bill, saying it was rounded up', function () {
    $this->actingAs($this->admin)->get(route('admin.billing.bills.print', $this->bill))->assertOk()
        ->assertSeeInOrder(['Total to pay', 'KES 1,524.00', 'KES 1,523.34 rounded up', 'Bill total', 'KES 1,523.34']);
});
