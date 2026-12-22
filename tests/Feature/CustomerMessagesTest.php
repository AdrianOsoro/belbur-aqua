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
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Sms\AfricasTalkingGateway;
use App\Sms\CustomerNotifications;
use App\Sms\MessageTemplate;
use App\Sms\Messenger;
use App\Sms\PhoneNumber;
use App\Sms\SmsGateway;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    // Bill texts are sent straight away here; the review flow is tested on its own below.
    config(['billing.business.name' => 'Belbur Aqua', 'billing.business.mpesa_paybill' => '522533', 'billing.business.mpesa_account' => '8104670',
        'billing.business.phone' => '0720000000', 'sms.bill_review' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'SMS', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);
    $this->meter = function (string $suffix, ?string $phone = '0712 345 678'): MeterInstallation {
        $customer = Customer::create(['customer_number' => "SMS-{$suffix}", 'name' => "Texted {$suffix}", 'status' => 'ACTIVE', 'phone' => $phone]);
        $connection = Connection::create(['connection_number' => "SMS-CON-{$suffix}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);

        return MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "SMS-M-{$suffix}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
        ]);
    };
    // The bill is issued on its reading date, as in real life (bills are due 15 days after they are issued).
    $this->bill = function (MeterInstallation $installation, string $month, string $value) {
        $now = now();
        $readOn = Carbon::parse($month)->addDays(20)->min($now);
        $this->travelTo(Carbon::parse($readOn->toDateString().' 09:00:00', 'Africa/Nairobi')->min($now));
        try {
            return app(ReadingService::class)->record($installation, Carbon::parse($month), $readOn, $value, $this->admin);
        } finally {
            $this->travelTo($now);
        }
    };
});

it('normalizes Kenyan mobile numbers and rejects anything else', function (?string $input, ?string $expected) {
    expect(PhoneNumber::kenyan($input))->toBe($expected);
})->with([
    ['0712 345 678', '+254712345678'], ['+254 112 345 678', '+254112345678'], ['254712345678', '+254712345678'],
    ['712345678', '+254712345678'], ['0612345678', null], ['12345', null], [null, null],
]);

it('texts the customer when a bill is issued, logging it while no provider is set up', function () {
    $bill = ($this->bill)(($this->meter)('1'), '2026-10-01', '10');

    $message = SmsMessage::query()->sole();
    expect($message->kind)->toBe('bill_issued')->and($message->subject)->toBe('bill:'.$bill->id)
        ->and($message->phone)->toBe('+254712345678')->and($message->status)->toBe('LOGGED')
        ->and($message->body)->toBe('Belbur Aqua: Texted (customer no. SMS-1), here is your October 2026 water bill. Meter SMS-M-1 read 10 (last 0), used 10 m3. Bill KES 600.00. '
            .'TOTAL DUE KES 600.00. Pay by 5 Nov 2026 to M-Pesa Paybill 522533, Account 8104670#SMS1. Queries: 0720000000')
        // Plain characters only, and 2 parts (owner, 15 Nov 2026), not the 3 the old wording took.
        ->and(MessageTemplate::parts($message->body))->toBe((int) ceil(mb_strlen($message->body) / 153))
        ->and(MessageTemplate::parts($message->body))->toBeLessThanOrEqual(2);
});

it('records customers without a usable number as skipped, and never blocks the bill', function () {
    $bill = ($this->bill)(($this->meter)('2', null), '2026-10-01', '10');

    expect($bill)->not->toBeNull()
        ->and(SmsMessage::query()->sole())->status->toBe('SKIPPED')->error->toContain('No valid mobile number');
});

it('thanks the customer for a payment once, even when the payment is retried', function () {
    $installation = ($this->meter)('3');
    ($this->bill)($installation, '2026-10-01', '10');
    $customer = $installation->connection->customer;
    $pay = fn () => app(PaymentService::class)->recordAndAllocate($customer, null, '600.00', 'MPESA', now(), $this->admin, 'QK12AB34CD', operationKey: 'sms-retry');

    $pay();
    $pay();

    expect(SmsMessage::query()->where('kind', 'payment_received')->sole()->body)
        ->toBe('Belbur Aqua: Texted, we received your payment of KES 600.00 (M-Pesa QK12AB34CD, 20 Nov 2026). Your account is fully paid. Thank you.');
});

it('can switch a kind of message off', function () {
    config(['sms.send.bill_issued' => false]);
    ($this->bill)(($this->meter)('4'), '2026-10-01', '10');

    expect(SmsMessage::count())->toBe(0);
});

it('sends through Africa\'s Talking and records the outcome', function () {
    Http::fake([
        'api.sandbox.africastalking.com/*' => Http::sequence()
            ->push(['SMSMessageData' => ['Message' => 'Sent to 1/1', 'Recipients' => [['status' => 'Success', 'messageId' => 'ATXid_1', 'number' => '+254712345678']]]], 201)
            ->push(['SMSMessageData' => ['Message' => 'Sent to 0/1', 'Recipients' => [['status' => 'InsufficientBalance', 'number' => '+254712345678']]]], 201),
    ]);
    app()->instance(SmsGateway::class, new AfricasTalkingGateway('sandbox', 'test-key', null, true));

    ($this->bill)(($this->meter)('5'), '2026-10-01', '10');
    expect(SmsMessage::query()->sole())->status->toBe('SENT')->provider_message_id->toBe('ATXid_1');
    Http::assertSent(fn ($request) => $request->hasHeader('apiKey', 'test-key') && $request['to'] === '+254712345678' && $request['username'] === 'sandbox');

    ($this->bill)(($this->meter)('6'), '2026-10-01', '10');
    $failed = SmsMessage::query()->latest('id')->first();
    expect($failed->status)->toBe('FAILED')->and($failed->error)->toBe('Not enough SMS credit (InsufficientBalance)');
});

it('reminds once about recently overdue bills and warns customers due for disconnection once per debt', function () {
    $recent = ($this->meter)('7');
    // Each bill is issued on the 21st and due 15 days later.
    $october = ($this->bill)($recent, '2026-10-01', '10'); // 600.00 due 5 Nov
    $late = ($this->meter)('8');
    ($this->bill)($late, '2026-08-01', '72'); // 3,700.00 due 5 Sep
    ($this->bill)($late, '2026-09-01', '82'); // 600.00 due 6 Oct
    SmsMessage::query()->delete();
    $this->travelTo(Carbon::parse('2026-11-14 09:00:00', 'Africa/Nairobi'));

    $this->artisan('sms:collections')->assertSuccessful();
    $this->artisan('sms:collections')->assertSuccessful();

    // October's bill is 9 days overdue: one reminder. August and September are too old for a reminder,
    // but together they are over 30 days overdue and above KES 1,000: one warning this month.
    expect(SmsMessage::query()->where('kind', 'overdue_reminder')->pluck('subject')->all())->toBe(['bill:'.$october->id])
        ->and(SmsMessage::query()->where('kind', 'disconnection_warning')->sole()->body)
        ->toBe('Belbur Aqua: Texted (customer no. SMS-8), KES 4,300.00 on your water account has been overdue since 5 Sep 2026. Pay to M-Pesa Paybill 522533, Account 8104670#SMS8 to keep your water on. If it is still unpaid on 21 Nov 2026, we disconnect, and reconnecting costs KES 1,000.00. Queries: 0720000000');
});

it('lists customers due for disconnection and every message for administrators', function () {
    $late = ($this->meter)('9');
    ($this->bill)($late, '2026-08-01', '30'); // 1,600.00 due 15 Aug
    $this->actingAs($this->admin);

    Livewire::test('admin.service-management.disconnections')
        ->assertSee('Due for disconnection · 1')->assertSee('Texted 9')->assertSee('Not yet');
    Livewire::test('admin.messages.sms-messages')
        ->assertSee('Messages are not being sent yet')->assertSee('Texted 9')->assertSee('Bill issued');

    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($agent)->get(route('admin.messages.index'))->assertForbidden();
});

it('retries a failed message', function () {
    Queue::fake();
    $message = SmsMessage::query()->create(['kind' => 'manual', 'phone' => '+254712345678', 'body' => 'Hi', 'status' => 'FAILED']);
    $this->actingAs($this->admin);

    Livewire::test('admin.messages.sms-messages')->call('retry', $message->id);

    Queue::assertPushed(SendSms::class, fn ($job) => $job->messageId === $message->id);
});

it('records what each text is about as columns, from its subject, and fills them in for older texts', function () {
    expect(SmsMessage::subjectParts('bill:12'))->toBe(['bill', 12])
        ->and(SmsMessage::subjectParts('bill:12:corrected:5'))->toBe(['bill_correction', 12])
        ->and(SmsMessage::subjectParts('missed:9:2026-11'))->toBe(['missed', 9])
        ->and(SmsMessage::subjectParts('opt:out'))->toBe(['opt', null])
        ->and(SmsMessage::subjectParts(null))->toBe([null, null]);

    $customer = Customer::create(['customer_number' => 'SUBJ-1', 'name' => 'Subject Customer', 'status' => 'ACTIVE', 'phone' => '0712345678']);
    $make = fn (string $subject) => SmsMessage::query()->create(['customer_id' => $customer->id, 'kind' => 'bill_issued', 'subject' => $subject, 'body' => 'x', 'status' => 'LOGGED']);
    $plain = $make('bill:41');
    $corrected = $make('bill:41:corrected:7');
    expect([$plain->subject_type, $plain->subject_id])->toBe(['bill', 41])
        ->and([$corrected->subject_type, $corrected->subject_id])->toBe(['bill_correction', 41]);

    // Texts from before the columns: the migration's SQL parses them the same way.
    SmsMessage::query()->whereKey([$plain->id, $corrected->id])->update(['subject_type' => null, 'subject_id' => null]);
    (require database_path('migrations/2026_11_29_000004_add_subject_columns_to_sms_messages.php'))->backfill();
    expect([$plain->fresh()->subject_type, $plain->fresh()->subject_id])->toBe(['bill', 41])
        ->and([$corrected->fresh()->subject_type, $corrected->fresh()->subject_id])->toBe(['bill_correction', 41]);
});

it('keeps the leak alert and every meter-not-reached text to one SMS part, and never quotes the agent', function () {
    $customer = Customer::create(['name' => 'Christopher Kiprotich', 'phone' => '0712345678', 'status' => 'ACTIVE']);
    $notifications = app(CustomerNotifications::class);
    $render = (new ReflectionClass($notifications))->getMethod('render');

    $texts = [$render->invoke($notifications, 'leak_alert', $customer, ['{used}' => '164', '{month}' => 'September 2026', '{usual}' => '19'])];
    foreach (MissedReading::ACCESS_PROBLEMS as $reason) {
        $texts[] = $render->invoke($notifications, 'missed_reading', $customer, ['{reason}' => MissedReading::CUSTOMER_ASKS[$reason]]);
    }

    foreach ($texts as $text) {
        expect(MessageTemplate::parts(Messenger::plain($text, false)))->toBe(1)
            ->and($text)->not->toContain('refused')->not->toContain('dangerous');
    }
});
