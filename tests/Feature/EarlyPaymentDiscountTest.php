<?php

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use App\Queries\CashUp;
use App\Queries\FinancialReports;
use App\Services\AccountService;
use App\Services\MeterReadingCorrectionService;
use App\Services\PaymentReversalService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Services\TariffService;
use App\Support\BillPrintout;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

// The billing engine, part 3 (owner's choices, 3 Dec 2026): a percentage of the water charge back when a bill is
// paid in full within so many days of issue; credited to the account; taken back if that payment is reversed.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-28 09:00:00', 'Africa/Nairobi'));
    config(['billing.reading_cutoff_day' => 25, 'sms.send.bill_issued' => false, 'sms.send.payment_received' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    // A flat 100 a m³, 200 standing; 2% of the water charge off if paid in full within 7 days.
    $this->tariff = fn (?string $percent = '2', ?int $days = 7) => app(TariffService::class)->create('Discount', Carbon::parse('2026-01-01'), null, '200', 15,
        [['min_consumption' => '0', 'max_consumption' => null, 'rate_per_m3' => '100']], $this->admin, 'DOMESTIC', 'WHOLE', null, [], $percent, $days);
    $this->customer = Customer::create(['customer_number' => 'DSC-1', 'name' => 'Discount Customer', 'status' => 'ACTIVE']);
    $connection = Connection::create(['connection_number' => 'DSC-CON-1', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $this->meter = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'DSC-M-1', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '100.0000', 'created_by' => $this->admin->id]);
    // 10 m³ in October: water 1,000.00 + 200 = 1,200.00, issued 28 Oct; 2% of 1,000 = 20.00 if paid by 4 Nov.
    $this->bill = fn (): Bill => app(ReadingService::class)->record($this->meter, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-28'), '110', $this->admin);
    // Recorded when it was paid (a payment dated in the future is refused).
    $this->pay = function (string $amount, string $at, string $ref) {
        $this->travelTo(Carbon::parse($at, 'Africa/Nairobi'));

        return app(PaymentService::class)->recordAndAllocate($this->customer, null, $amount, 'CASH', Carbon::parse($at, 'Africa/Nairobi'), $this->admin, $ref);
    };
    $this->discounts = fn (string $category = AccountAdjustment::EARLY_DISCOUNT) => AccountAdjustment::query()->where('category', $category)->get();
});

it('offers the discount on the bill and says so on the printout', function () {
    ($this->tariff)();
    $bill = ($this->bill)();

    expect($bill->early_discount_amount)->toBe('20.00')->and($bill->early_discount_by->toDateString())->toBe('2026-11-04')
        ->and(BillPrintout::of(['bill' => $bill, 'paid' => '0.00', 'outstanding' => '1200.00', 'accountBalance' => '1200.00'])['early_discount'])
        ->toBe('Pay this bill in full by 4 Nov 2026 and get KES 20.00 off (a discount on the water charge, credited to your account).');
});

it('credits the discount once when the bill is paid in full in time', function () {
    ($this->tariff)();
    $bill = ($this->bill)();
    $payment = ($this->pay)('1200.00', '2026-11-03 10:00', 'RCPT-1');
    ($this->pay)('50.00', '2026-11-03 11:00', 'RCPT-2'); // more money later: still one discount

    $discount = ($this->discounts)()->sole();
    expect($discount->amount)->toBe('20.00')->and($discount->bill_id)->toBe($bill->id)->and($discount->earned_by_payment_id)->toBe($payment->id)
        ->and($discount->adjustment_date->toDateString())->toBe('2026-11-03')
        ->and(app(AccountService::class)->accountBalance($this->customer))->toBe('-70.00'); // 50 over, plus the 20 discount
    expect(collect(app(AccountService::class)->fullLedger($this->customer))->pluck('type')->all())->toContain('EARLY_DISCOUNT');
});

it('gives no discount when the bill is paid in full too late, or only partly in time', function () {
    ($this->tariff)();
    ($this->bill)();
    ($this->pay)('600.00', '2026-11-02 10:00', 'RCPT-1'); // half in time
    ($this->pay)('600.00', '2026-11-05 10:00', 'RCPT-2'); // the rest a day late

    expect(($this->discounts)())->toHaveCount(0);
});

it('counts credit already on the account as paying the bill the day it was issued', function () {
    ($this->tariff)();
    ($this->pay)('1500.00', '2026-10-20 10:00', 'RCPT-0'); // before the bill
    $this->travelTo(Carbon::parse('2026-10-28 09:00:00', 'Africa/Nairobi'));
    $bill = ($this->bill)();

    expect($bill->fresh()->status)->toBe('PAID')->and(($this->discounts)()->sole()->adjustment_date->toDateString())->toBe('2026-10-28');
});

it('takes the discount back when the payment that earned it is reversed, and both show on the statement', function () {
    ($this->tariff)();
    ($this->bill)();
    $payment = ($this->pay)('1200.00', '2026-11-03 10:00', 'RCPT-1');
    $this->travelTo(Carbon::parse('2026-11-10 09:00:00', 'Africa/Nairobi'));
    app(PaymentReversalService::class)->reverse($payment, $this->admin, 'Bounced cheque from the bank');

    $back = ($this->discounts)(AccountAdjustment::EARLY_DISCOUNT_BACK)->sole();
    expect($back->amount)->toBe('20.00')->and($back->undoes_adjustment_id)->toBe(($this->discounts)()->sole()->id)
        ->and(app(AccountService::class)->accountBalance($this->customer))->toBe('1200.00')
        ->and(collect(app(AccountService::class)->fullLedger($this->customer))->pluck('type')->all())->toContain('EARLY_DISCOUNT', 'EARLY_DISCOUNT_BACK');
});

it('keeps the discount when the bill stays paid in full by other money after a reversal', function () {
    ($this->tariff)();
    ($this->bill)();
    $first = ($this->pay)('1200.00', '2026-11-03 10:00', 'RCPT-1');
    ($this->pay)('1200.00', '2026-11-03 11:00', 'RCPT-2'); // paid twice by mistake
    app(PaymentReversalService::class)->reverse($first, $this->admin, 'Recorded twice by mistake');

    expect(($this->discounts)(AccountAdjustment::EARLY_DISCOUNT_BACK))->toHaveCount(0);
});

it('offers nothing on a tariff without a discount, and refuses half a discount or one out of range', function () {
    ($this->tariff)(null, null);
    expect(($this->bill)()->early_discount_amount)->toBeNull();

    expect(fn () => ($this->tariff)('2', null))->toThrow(ValidationException::class, 'both a percentage and the days')
        ->and(fn () => ($this->tariff)('0', 7))->toThrow(ValidationException::class, 'more than 0%')
        ->and(fn () => ($this->tariff)('2', 400))->toThrow(ValidationException::class, '0 to 365');
});

it('counts a discount as billing given back in the finance report', function () {
    ($this->tariff)();
    ($this->bill)();
    ($this->pay)('1200.00', '2026-11-03 10:00', 'RCPT-1');
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));

    $november = collect(app(FinancialReports::class)->billingAndCollections(2))->last();
    expect($november['adjustments'])->toBe('-20.00');
});

it('sets an early payment discount on the Tariffs page', function () {
    Livewire\Livewire::actingAs($this->admin)->test('admin.billing.tariffs')
        ->set('name', 'Discounted 2027')->set('effectiveFrom', '2027-01-01')
        ->set('earlyDiscountPercent', '2')->set('earlyDiscountDays', '7')
        ->call('createTariff')->assertHasNoErrors()->assertSee('2% off if paid within 7 days');
});

it('works the discount out again when a bill paid on time is corrected', function (string $corrected, string $discount, string $balance) {
    ($this->tariff)();
    $bill = ($this->bill)();
    ($this->pay)('1200', '2026-10-30 10:00:00', 'DSC-COR'); // on time: 20.00 back
    app(MeterReadingCorrectionService::class)->correct($bill->meterReading, $corrected, $this->admin, 'Misread');

    $live = ($this->discounts)()->filter(fn ($d) => ! AccountAdjustment::query()->where('undoes_adjustment_id', $d->id)->exists());
    expect($live)->toHaveCount(1)
        ->and((string) $live->first()->amount)->toBe($discount)
        ->and((string) ($this->discounts)(AccountAdjustment::EARLY_DISCOUNT_BACK)->sole()->amount)->toBe('20.00')
        ->and(app(AccountService::class)->accountBalance($this->customer))->toBe($balance);
    $kinds = array_column(app(CashUp::class)->monthJournal(Carbon::parse('2026-10-01')), 'kind');
    expect($kinds)->toContain('Early payment discounts')->toContain('Early payment discounts taken back')->not->toContain('');
})->with([
    'raised to 15 m³' => ['115', '30.00', '470.00'],   // 1,700 − 1,200 paid − 30
    'lowered to 5 m³' => ['105', '10.00', '-510.00'],  // 700 − 1,200 paid − 10
]);
