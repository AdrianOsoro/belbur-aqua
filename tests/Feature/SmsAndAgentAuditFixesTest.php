<?php

use App\Jobs\SendSms;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MissedReading;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Sms\MessageTemplate;
use App\Sms\Messenger;
use App\Sms\SendingControls;
use App\Sms\SmsGateway;
use Carbon\Carbon;
use Livewire\Livewire;

// Fixes from the launch audit: the daily text limit at night, STOP, skipped bill texts, costly characters,
// and what the meter agent sees.

beforeEach(function () {
    config(['sms.paused' => false, 'sms.daily_limit' => 0, 'sms.test_mode' => false, 'sms.inbound_token' => str_repeat('t', 40)]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->gateway = new class implements SmsGateway
    {
        public int $sent = 0;

        public function send(string $phone, string $message): array
        {
            $this->sent++;

            return ['status' => 'SENT', 'provider_message_id' => 'AT-'.$this->sent];
        }

        public function balance(): ?string
        {
            return null;
        }
    };
    app()->instance(SmsGateway::class, $this->gateway);
    $this->queued = fn () => SmsMessage::query()->create(['kind' => 'manual', 'phone' => '+254712345678', 'body' => 'Hello', 'status' => 'QUEUED']);
    $this->text = fn (string $text, string $from = '+254712345678') => $this->post('/sms/inbound/'.str_repeat('t', 40), ['from' => $from, 'text' => $text])->assertOk();
});

it('applies the daily limit between midnight and 3 am Nairobi time too', function () {
    $this->travelTo(Carbon::parse('2026-11-20 00:30:00', 'Africa/Nairobi'));
    config(['sms.daily_limit' => 2]);
    foreach (range(1, 5) as $i) {
        (new SendSms(($this->queued)()->id))->handle($this->gateway);
    }

    expect($this->gateway->sent)->toBe(2)->and(SmsMessage::query()->where('status', 'PAUSED')->count())->toBe(3);
    $this->travelTo(Carbon::parse('2026-11-20 04:00:00', 'Africa/Nairobi'));
    expect(SendingControls::sentToday())->toBe(2);
});

it('understands STOP with punctuation, and opts out every account on a shared phone with one reply', function () {
    $this->travelTo(Carbon::parse('2026-11-20 10:00:00', 'Africa/Nairobi'));
    foreach (range(1, 4) as $i) {
        Customer::create(['customer_number' => "SH-{$i}", 'name' => "Family {$i}", 'status' => 'ACTIVE', 'phone' => '0712 345 678']);
    }

    ($this->text)('Stop.');

    expect(Customer::query()->where('sms_opt_out', true)->count())->toBe(4)
        ->and(SmsMessage::query()->where('kind', 'self_service')->count())->toBe(1);

    $other = Customer::create(['customer_number' => 'SH-X', 'name' => 'Other', 'status' => 'ACTIVE', 'phone' => '0722 000 111']);
    ($this->text)('STOP!', '+254722000111');
    expect($other->fresh()->sms_opt_out)->toBeTrue();
    Customer::query()->whereKey($other->id)->update(['sms_opt_out' => false]);
    $this->travel(11)->minutes();
    ($this->text)("Stop\tplease", '+254722000111');
    expect($other->fresh()->sms_opt_out)->toBeTrue();
});

it('does not send a bill text another administrator has just skipped', function () {
    $held = SmsMessage::query()->create(['kind' => 'manual', 'phone' => '+254712345678', 'body' => 'Bill', 'status' => 'HELD']);
    $loaded = SmsMessage::query()->whereKey($held->id)->get();
    SmsMessage::query()->whereKey($held->id)->update(['status' => 'SKIPPED']); // skipped meanwhile

    expect(app(Messenger::class)->release($loaded))->toBe(0)
        ->and($held->fresh()->status)->toBe('SKIPPED')
        ->and($this->gateway->sent)->toBe(0);
});

it('replaces curly quotes and dashes so a name does not double the cost of a text', function () {
    expect(Messenger::plain('Dear Peter O’Brien – your “bill”… is ready'))->toBe('Dear Peter O\'Brien - your "bill"... is ready')
        ->and(MessageTemplate::parts(Messenger::plain(str_repeat('a', 150).'’')))->toBe(1);
});

it('never shows the meter agent customer money, and keeps missed reports to the month being read', function () {
    $this->travelTo(Carbon::parse('2026-11-12 10:00:00', 'Africa/Nairobi'));
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Agent', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);
    $customer = Customer::create(['customer_number' => 'AG-1', 'name' => 'Field', 'status' => 'ACTIVE']);
    $connection = Connection::create(['connection_number' => 'AG-CON-1', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'AG-M-1', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '100.0000', 'created_by' => $this->admin->id]);
    $this->actingAs($agent);

    Livewire::test('meter-readings.record-reading')->call('selectConnection', $connection->id)
        ->set('billingPeriod', '2026-02-01')->set('missedReason', 'GATE_LOCKED')->set('missedNotes', 'Locked')->call('reportMissed');
    // On 12 Nov the month being read is October (meters are read early in the following month).
    expect(MissedReading::query()->sole()->billing_period->toDateString())->toBe('2026-10-01');

    Livewire::test('meter-readings.record-reading')->call('selectConnection', $connection->id)->set('nextAfterSave', false)
        ->set('currentReading', '112')->call('recordReading')->assertHasNoErrors()
        ->assertSet('successMessage', 'Reading saved and the October 2026 bill issued.')
        ->assertDispatched('toast', message: 'Reading saved and the October 2026 bill issued.', type: 'success');
});
