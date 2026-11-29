<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\BillTextInbox;
use App\Services\PaymentService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    config(['queue.default' => 'sync', 'sms.bill_review' => true, 'sms.bill_review_flagged_only' => true, 'sms.send.bill_issued' => true,
        'sms.send.leak_alert' => false, 'billing.reread_flagged' => true]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'T', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);

    // Three months of 10 m³, then October's reading: 40 m³ (held as unusually high, and sent back to be read again).
    $this->meter = function (string $n, float $last): MeterInstallation {
        $customer = Customer::create(['name' => 'Customer '.$n, 'status' => 'ACTIVE', 'phone' => '0713'.str_pad($n, 6, '0', STR_PAD_LEFT)]);
        $connection = Connection::create(['connection_number' => 'BT-CON-'.$n, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01', 'zone' => 'North']);
        $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'BT-M-'.$n, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
        foreach ([10, 20, 30, $last] as $i => $value) {
            $month = Carbon::parse('2026-07-01')->addMonths($i);
            $this->travelTo($month->copy()->addDays(5));
            app(ReadingService::class)->record($installation, $month, $month->copy()->addDays(4), (string) $value, $this->agent, photoPath: 'readings/dial.jpg');
        }
        SmsMessage::query()->where('customer_id', $customer->id)->where('status', 'HELD')->where('body', 'not like', '%October%')->update(['status' => 'SKIPPED']);

        return $installation;
    };
    $this->actingAs($this->agent);
    $this->confirmed = ($this->meter)('1', 70);
    $this->wrong = ($this->meter)('2', 70);
    $this->waiting = ($this->meter)('3', 70);
    $this->travelTo(Carbon::parse('2026-10-08 09:00', 'Africa/Nairobi'));
    // The agent reads two again: one dial matches the bill, the other shows the bill's reading was too high.
    app(ReadingService::class)->record($this->confirmed, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-08'), '70.5', $this->agent, readingPurpose: 'MONITORING');
    app(ReadingService::class)->record($this->wrong, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-08'), '42', $this->agent, readingPurpose: 'MONITORING');
    $this->actingAs($this->admin);
    $this->text = fn (MeterInstallation $installation) => SmsMessage::query()->where('customer_id', $installation->connection->customer_id)->where('status', 'HELD')->sole();
});

it('groups the texts by what the second reading said, and sends the confirmed ones as ready', function () {
    expect(app(BillTextInbox::class)->groupCounts())->toBe(['fix' => 1, 'ready' => 1, 'waiting' => 1, 'check' => 0]);

    Livewire::test('admin.messages.bill-texts')
        ->assertSee('Send 1 ready')->assertSee('Correct first')->assertSee('Waiting for the agent')->assertDontSee('Check these first')
        ->assertSee('Confirmed by a second reading.')->assertSee('The second reading does not match: correct the reading before sending.')
        ->assertSee('Send anyway')->assertSee('from=bill-texts', false)
        ->set('show', 'fix')->assertSee('Customer 2')->assertDontSee('Customer 1')
        ->set('show', '')
        ->call('confirmSend', 'ready')->assertSet('sendIds', [($this->text)($this->confirmed)->id])
        ->call('send');

    expect(SmsMessage::query()->where('status', 'HELD')->count())->toBe(2);
});

it('says what the second reading found in the send dialog', function () {
    Livewire::test('admin.messages.bill-texts')->call('confirmSendOne', ($this->text)($this->wrong)->id)
        ->assertSee('lower than the billed reading, so the bill reading looks too high');
});

it('shows a text with the account as it stands now, not as it was when the bill was issued', function () {
    $text = ($this->text)($this->waiting);
    expect($text->body)->toContain('TOTAL DUE KES 7,000.00');
    app(PaymentService::class)->recordAndAllocate($this->waiting->connection->customer, null, '1000.00', 'CASH', now(), $this->admin);

    Livewire::test('admin.messages.bill-texts')->set('show', 'waiting')->assertSee('TOTAL DUE KES 6,000.00')->assertDontSee('TOTAL DUE KES 7,000.00')
        ->call('confirmSendOne', $text->id)->assertSet('confirming.body', fn ($body) => str_contains($body, 'TOTAL DUE KES 6,000.00'));
});

it('says by when the texts must go', function () {
    Livewire::test('admin.messages.bill-texts')->assertSee("Send or skip these by their bill's due date, or they are dropped unsent", false);
});

it('opens the reading to correct straight from a text, and leads back afterwards', function () {
    $reading = $this->wrong->readings()->where('reading_purpose', 'BILLING')->latest('id')->first();

    $this->get(route('admin.readings.corrections', ['reading' => $reading->id, 'from' => 'bill-texts']))->assertOk();
    Livewire::withQueryParams(['reading' => (string) $reading->id, 'from' => 'bill-texts'])->test('admin.readings.correct-reading')
        ->assertSet('readingId', $reading->id)->assertSet('fromBillTexts', true);
});
