<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\BillingPeriodService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    config(['queue.default' => 'sync', 'sms.bill_review' => true, 'sms.bill_review_flagged_only' => false, 'billing.reread_flagged' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'T', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $customer = Customer::create(['name' => 'Martim Josphat', 'status' => 'ACTIVE', 'phone' => '0700573354']);
    $connection = Connection::create(['connection_number' => 'CON-FIX', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $this->installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => '23103320', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-08-26', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
    $this->read = function (string $month, string $value): Bill {
        $this->travelTo(Carbon::parse($month, 'Africa/Nairobi')->day(26)->setTime(9, 0));

        return app(ReadingService::class)->record($this->installation, Carbon::parse($month), Carbon::parse($month)->day(26), $value, $this->admin);
    };
    $this->september = ($this->read)('2026-09-01', '20');
    $this->october = ($this->read)('2026-10-01', '89.91');   // a misread: 69.91 m³ against a usual 20
    $this->travelTo(Carbon::parse('2026-11-18 10:00', 'Africa/Nairobi'));
    $this->page = fn () => Livewire::test('admin.readings.correct-reading')->call('selectReading', $this->october->meter_reading_id);
});

it('shows the previous reading and the water used, and refuses a value below the previous reading before confirming', function () {
    ($this->page)()
        ->assertSet('correctedValue', '89.91')
        ->assertSee('Previous reading')->assertSee('20 m³')->assertSee('69.91 m³')->assertSee('usually 20 m³')
        ->set('correctedValue', '41.5')->assertSee('Water used would be')->assertSee('21.5 m³')
        ->set('correctedValue', '15')->set('reason', 'Dial misread')->call('review')
        ->assertHasErrors('correctedValue')->assertSee('below the previous reading, 20 m³')->assertNotDispatched('modal-show');
});

it('says a reading in a closed month cannot be corrected as soon as it opens', function () {
    $this->travelTo(Carbon::parse('2026-11-26 10:00', 'Africa/Nairobi')); // October's round is over
    app(BillingPeriodService::class)->close(Carbon::parse('2026-10-01')->toImmutable(), $this->admin, 'Done');

    ($this->page)()->assertSee('October 2026 is closed, so this reading cannot be corrected.')
        ->assertSee('Open October 2026 on Billing run')->assertDontSee('Review correction');
});

it('finds a reading by its bill number', function () {
    Livewire::test('admin.readings.correct-reading')->set('search', $this->october->bill_number)
        ->assertSee('Showing 1–1 of 1 reading');
});

it('says what the correction changed, and texts the corrected figures once a reminder has quoted the old ones', function () {
    // October's bill text is still waiting for approval, and past its due date; a reminder for the bill went out.
    $this->travelTo(Carbon::parse('2026-11-18 10:00', 'Africa/Nairobi'));
    SmsMessage::query()->create(['customer_id' => $this->october->connection->customer_id, 'kind' => 'overdue_reminder', 'subject' => 'bill:'.$this->october->id,
        'phone' => '+254700573354', 'body' => 'KES 6,991.00 of your October 2026 water bill was due', 'status' => SmsMessage::LOGGED]);

    ($this->page)()->set('correctedValue', '41.5')->set('reason', 'Read again: dial shows 41.5')->call('review')->call('correctReading')
        ->assertSee('Reading corrected from 89.91 to 41.5 m³.')
        ->assertSee($this->october->bill_number.' October 2026: KES 6,991.00 → 2,150.00')
        ->assertSee('A text with the corrected figures is waiting for your approval on Bill texts.');

    expect(SmsMessage::query()->where('subject', 'like', 'bill:'.$this->october->id.':corrected:%')->where('status', SmsMessage::HELD)->count())->toBe(1);
});

it('leaves it to the waiting bill text when the customer has not been told any figure yet', function () {
    $this->travelTo(Carbon::parse('2026-10-30 10:00', 'Africa/Nairobi')); // before the due date, no reminder

    ($this->page)()->set('correctedValue', '41.5')->set('reason', 'Read again')->call('review')->call('correctReading')
        ->assertSee('The bill text waiting on Bill texts now shows the corrected figures.');

    expect(SmsMessage::query()->where('subject', 'like', 'bill:'.$this->october->id.':corrected:%')->count())->toBe(0);
});
