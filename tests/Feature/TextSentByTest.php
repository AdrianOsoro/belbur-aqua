<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\ReadingService;
use App\Sms\Messenger;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

// Who sent a waiting text on its way (23 Dec 2026: a bill text recorded in test week went out from Messages with
// no name against it).
beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['sms.driver' => 'africastalking', 'sms.africastalking.api_key' => 'test-key', 'sms.africastalking.username' => 'belbur',
        'sms.paused' => false, 'sms.daily_limit' => 0, 'sms.test_mode' => false, 'sms.test_numbers' => '', 'sms.bill_review' => true,
        'sms.bill_review_flagged_only' => false, 'billing.business.mpesa_paybill' => '522533', 'billing.business.mpesa_account' => '8104670']);
    Http::fake(['*' => Http::response(['SMSMessageData' => ['Recipients' => [['status' => 'Success', 'statusCode' => 101, 'messageId' => 'ATXid_1', 'cost' => 'KES 0.8000', 'number' => '+254712345678']]]])]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true, 'name' => 'George Admin']);
    $tariff = TariffSchedule::create(['name' => 'Standard', 'effective_from' => '2026-01-01', 'standing_fee' => 200, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $customer = Customer::create(['customer_number' => '10709', 'name' => 'Mark Otieno', 'status' => 'ACTIVE', 'phone' => '0712345678']);
    $connection = Connection::create(['connection_number' => 'CON-10709', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'M-10709', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
    app(ReadingService::class)->record($installation, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-25'), '10', $this->admin);
    $this->text = SmsMessage::query()->where('kind', 'bill_issued')->sole();
    $this->entries = fn () => DB::table('activity_log')->where('subject_type', 'SmsMessage')->where('subject_id', (string) $this->text->id)->orderBy('id')->get();
});

it('records who pressed "Try again" on a text recorded in test mode', function () {
    $this->text->update(['status' => SmsMessage::LOGGED, 'error' => 'Test mode: not sent to the customer.']);

    $this->actingAs($this->admin);
    Livewire::test('admin.messages.sms-messages')->call('retry', $this->text->id);

    expect($this->text->fresh()->status)->not->toBe(SmsMessage::LOGGED);
    $entry = ($this->entries)()->sole();
    expect($entry->action)->toBe('logged text sent')->and($entry->actor_id)->toBe($this->admin->id)
        ->and($entry->description)->toBe('Bill issued text to Mark Otieno: sent by George Admin.');
});

it('records who approved a bill text, and who sent a failed one again', function () {
    expect($this->text->status)->toBe(SmsMessage::HELD);
    $this->actingAs($this->admin);
    app(Messenger::class)->release([$this->text], oneByOne: true);
    expect(($this->entries)()->pluck('action')->all())->toBe(['text approved']);

    $this->text->update(['status' => SmsMessage::FAILED, 'error' => 'Network down.']);
    Livewire::test('admin.messages.sms-messages')->call('retry', $this->text->id);
    expect(($this->entries)()->pluck('action')->all())->toBe(['text approved', 'text sent again'])
        ->and(($this->entries)()->pluck('actor_id')->unique()->all())->toBe([$this->admin->id]);
});

it('records nothing for the morning run, with nobody signed in', function () {
    $this->text->update(['status' => SmsMessage::PAUSED]);
    Auth::logout();

    expect(app(Messenger::class)->resumePaused())->toBe(1)
        ->and(($this->entries)()->count())->toBe(0);
});
