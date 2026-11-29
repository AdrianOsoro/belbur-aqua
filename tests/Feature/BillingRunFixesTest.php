<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\EstimationService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Sms\CustomerNotifications;
use App\Support\Decimal;
use Carbon\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    config(['billing.reading_cutoff_day' => 25, 'sms.bill_review' => true, 'sms.bill_review_flagged_only' => false,
        'billing.business.mpesa_paybill' => '522533', 'billing.business.mpesa_account' => '8104670']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'Run', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);
    $this->customer = Customer::create(['name' => 'Wesley Koech', 'phone' => '0718610264', 'status' => 'ACTIVE']);
    $this->connection = Connection::create(['connection_number' => 'CON-RUN', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'zone' => 'Belbur', 'connected_at' => '2026-01-01']);
    $this->installation = MeterInstallation::create([
        'connection_id' => $this->connection->id, 'meter_id' => Meter::create(['meter_number' => '23103261', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-08-26', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
    ]);
    // Read on the 26th, so each bill is issued then and due 15 days later: 10, then 9.45 m³.
    $this->read = function (string $month, string $value) {
        $this->travelTo(Carbon::parse($month, 'Africa/Nairobi')->day(26)->setTime(9, 0));

        return app(ReadingService::class)->record($this->installation, Carbon::parse($month), Carbon::parse($month)->day(26), $value, $this->admin);
    };
    ($this->read)('2026-09-01', '10');
    ($this->read)('2026-10-01', '19.45');
});

it('estimates to the hundredth of a cubic metre, as meters are read, so the bill and its basis agree', function () {
    $this->travelTo(Carbon::parse('2026-11-27 09:00:00', 'Africa/Nairobi'));
    $bill = app(EstimationService::class)->estimate($this->connection, Carbon::parse('2026-11-01'), $this->admin);

    $used = Decimal::normalize((string) $bill->consumption, 2);
    expect((string) $bill->consumption)->toMatch('/\.\d\d00$/')
        ->and($bill->meterReading->estimate_basis)->toContain($used.' m³')
        ->and((string) $bill->total_charges)->toBe(Decimal::add(Decimal::multiply($used, '50'), '100.00'));
});

it('says an estimated bill was not read, and leaves out "Pay by" when nothing is owed', function () {
    $this->travelTo(Carbon::parse('2026-11-27 09:00:00', 'Africa/Nairobi'));
    app(PaymentService::class)->recordAndAllocate($this->customer, null, '5000.00', 'CASH', now(), $this->admin);
    $bill = app(EstimationService::class)->estimate($this->connection, Carbon::parse('2026-11-01'), $this->admin);
    $text = app(CustomerNotifications::class)->billBody($bill);

    expect($text)->toContain('(ESTIMATED). Meter 23103261 was not read: estimated use ')
        ->not->toContain('read 2')->not->toContain('Pay by')->toContain('TOTAL DUE KES 0.00');

    $actual = app(CustomerNotifications::class)->billBody(Bill::query()->whereDate('billing_period', '2026-10-01')->sole());
    expect($actual)->toContain('Meter 23103261 read 19.45 (last 10), used 9.45 m3.');
});

it('opens last month in the week after its round ends, and points to it from the new month', function () {
    $this->travelTo(Carbon::parse('2026-11-26 09:00:00', 'Africa/Nairobi')); // October's round ended on 24 November

    Livewire::test('admin.billing.billing-run')->assertSet('month', '2026-10')->assertDontSee('October 2026 is ready to close.');
    Livewire::test('admin.billing.billing-run')->set('month', '2026-11')
        ->assertSee('2 months are ready to close: September and October 2026.')->assertSee('Still to read')->assertDontSee('Connections missing a reading');

    $this->travelTo(Carbon::parse('2026-12-03 09:00:00', 'Africa/Nairobi'));
    Livewire::test('admin.billing.billing-run')->assertSet('month', '2026-11')->assertSee('2 months are ready to close: September and October 2026.');
});

it('puts every month waiting to be closed in one notice, with a button to open each', function () {
    $this->travelTo(Carbon::parse('2026-11-30 09:00:00', 'Africa/Nairobi')); // September's and October's rounds are both over

    Livewire::test('admin.billing.billing-run')->set('month', '2026-11')
        ->assertSee('2 months are ready to close: September and October 2026.')
        ->assertSeeInOrder(['Open September', 'Open October'])
        ->assertDontSee('September 2026 is ready to close.')->assertDontSee('October 2026 is ready to close.');
});

it('sums up the waiting bill texts instead of listing them, and says so before the month is closed', function () {
    $this->travelTo(Carbon::parse('2026-11-02 09:00:00', 'Africa/Nairobi'));
    expect(SmsMessage::query()->where('status', 'HELD')->count())->toBe(2);

    // September's text is past its bill's due date (11 Oct): dropped when the page opens, as on Bill texts.
    Livewire::test('admin.billing.billing-run')->set('month', '2026-10')
        ->assertSee('1 bill text for October 2026 is waiting for approval.')->assertSee('the first is due 10 Nov 2026')
        ->assertDontSee('Meter 23103261 read')->assertDontSee('September 2026 (1')
        ->assertSee('1 bill text for October 2026 has not been sent. Closing does not send it');

    expect(SmsMessage::query()->where('status', 'HELD')->count())->toBe(1);
});

it('says when bill texts wait in another month', function () {
    $this->travelTo(Carbon::parse('2026-11-02 09:00:00', 'Africa/Nairobi'));

    Livewire::test('admin.billing.billing-run')->set('month', '2026-09')
        ->assertSee('Bill texts are also waiting for approval for October 2026 (1, first due 10 Nov)');
});
