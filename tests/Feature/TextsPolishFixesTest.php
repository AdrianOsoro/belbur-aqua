<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\BillTextInbox;
use App\Queries\TodayChecklist;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Sms\AfricasTalkingGateway;
use App\Sms\CustomerNotifications;
use App\Sms\MessageTemplate;
use App\Sms\Messenger;
use App\Support\ActivityLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

// Text cost, wording and screen polish found by the pre-launch deep test.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['sms.paused' => false, 'sms.test_mode' => false, 'sms.send.payment_received' => true, 'sms.inbound_token' => str_repeat('t', 40),
        'billing.business.mpesa_paybill' => '522533', 'billing.business.mpesa_account' => '8104670', 'billing.business.phone' => '0720550358']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->customer = Customer::create(['customer_number' => 'F5-1', 'name' => 'Grace Wanjiku', 'status' => 'ACTIVE', 'phone' => '0712345678']);
});

it('says "credit" in a receipt instead of a negative balance, and names a cash payment briefly', function () {
    app(PaymentService::class)->recordAndAllocate($this->customer, null, '600.00', 'CASH', now(), $this->admin);

    $body = SmsMessage::query()->where('kind', 'payment_received')->value('body');
    expect($body)->toContain('You have KES 600.00 credit')->not->toContain('KES 0.00')->toContain('(ref Cash,')->not->toContain('PAY-');
});

it('keeps texts in the cheap SMS alphabet and counts the two-place characters', function () {
    expect(Messenger::plain('Valve fault, 3 m³ lost, 20°C `test`'))->toBe("Valve fault, 3 m3 lost, 20 degC 'test'")
        ->and(MessageTemplate::parts(str_repeat('a', 155).'||||'))->toBe(2)
        ->and(MessageTemplate::parts(str_repeat('a', 160)))->toBe(1);
});

it('refuses an announcement that would be cut off once the names and payment details are filled in', function () {
    Customer::create(['customer_number' => 'F5-2', 'name' => str_repeat('Long Name ', 6), 'status' => 'ACTIVE', 'phone' => '0712000002']);
    $body = str_repeat('x', 400).' {name} {pay}';

    Livewire::test('admin.messages.compose')->set('body', $body)->call('review')->assertHasErrors('body');
    Livewire::test('admin.messages.compose')->set('body', 'Dear {name}, pay via {pay}.')->call('review')->assertHasNoErrors('body');
});

it('answers an unknown text with help at most once a day, but always answers BAL', function () {
    $text = fn (string $words) => $this->post('/sms/inbound/'.str_repeat('t', 40), ['from' => '+254712345678', 'text' => $words])->assertOk();

    $text('hello');
    $this->travel(11)->minutes();
    $text('auto reply');
    $this->travel(11)->minutes();
    $text('BAL');

    expect(SmsMessage::query()->where('kind', 'self_service')->count())->toBe(2);
});

it('treats Africa\'s Talking "Processed" and "Queued" as sent, not failed', function () {
    Http::fake(['*' => Http::response(['SMSMessageData' => ['Message' => 'Sent to 1/1', 'Recipients' => [['status' => 'Processed', 'statusCode' => 100, 'messageId' => 'ATX-1']]]], 201)]);
    $gateway = new AfricasTalkingGateway('sandbox', 'key', null, true);

    expect($gateway->send('+254712345678', 'Hello')['status'])->toBe('SENT');
});

it('cleans an edited bill text and flags one edited before a payment', function () {
    config(['sms.bill_review' => true]);
    $tariff = TariffSchedule::create(['name' => 'F5', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $connection = Connection::create(['connection_number' => 'F5-CON-1', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'F5-M-1', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
    app(ReadingService::class)->record($installation, Carbon::parse('2026-10-01'), Carbon::parse('2026-11-02'), '5', $this->admin);
    $text = SmsMessage::query()->where('kind', 'bill_issued')->sole();

    Livewire::test('admin.messages.bill-texts')->call('edit', $text->id)->set('editBody', 'It’s your bill — KES 500.00')->call('saveEdit');
    expect($text->fresh()->body)->toBe("It's your bill - KES 500.00");

    $this->travel(1)->minutes();
    app(PaymentService::class)->recordAndAllocate($this->customer, null, '500.00', 'CASH', now(), $this->admin);
    $row = collect(app(BillTextInbox::class)->paginate()->items())->firstWhere('id', $text->id);
    expect($row->warning)->toContain('Edited before the account changed');
});

it('warns about a disconnection debt once, not again on the 1st of the next month', function () {
    $notifications = app(CustomerNotifications::class);
    $this->travelTo(Carbon::parse('2026-11-30 09:00:00', 'Africa/Nairobi'));
    $notifications->disconnectionWarning($this->customer, '1500.00', '16 Oct 2026');
    $this->travelTo(Carbon::parse('2026-12-01 09:00:00', 'Africa/Nairobi'));
    $notifications->disconnectionWarning($this->customer, '1500.00', '16 Oct 2026');

    expect(SmsMessage::query()->where('kind', 'disconnection_warning')->count())->toBe(1)
        ->and(SmsMessage::query()->where('kind', 'disconnection_warning')->value('body'))->toContain('KES 1,500.00 on your water account has been overdue since 16 Oct 2026');
});

it('drops the pay sentence cleanly when no Paybill is set, keeping the disconnection date', function () {
    config(['billing.business.mpesa_paybill' => '']);
    app(CustomerNotifications::class)->disconnectionWarning($this->customer, '1500.00', '16 Oct 2026');

    $body = (string) SmsMessage::query()->where('kind', 'disconnection_warning')->value('body');
    // It ran "…since 16 Oct 2026.After that we disconnect": no date, and two sentences joined.
    expect($body)->toContain('overdue since 16 Oct 2026. If it is still unpaid on ')
        ->not->toContain('M-Pesa')->not->toMatch('/\.[A-Z]/');
});

it('keeps a long description from failing the action that logs it', function () {
    $entry = ActivityLog::record('noted', null, [], str_repeat('Pipe burst near the school. ', 20));

    expect(mb_strlen($entry->description))->toBeLessThanOrEqual(253);
});

it('asks before adding a customer with the same name and phone as an existing one', function () {
    Livewire::test('admin.customers.manage-customers')->call('createCustomer')
        ->set('name', 'grace wanjiku')->set('phone', '+254 712 345 678')->call('saveCustomer')
        ->assertHasErrors('confirmDuplicate');
    expect(Customer::query()->count())->toBe(1);

    Livewire::test('admin.customers.manage-customers')->call('createCustomer')
        ->set('name', 'grace wanjiku')->set('phone', '+254 712 345 678')->set('confirmDuplicate', true)->call('saveCustomer')
        ->assertHasNoErrors();
    expect(Customer::query()->count())->toBe(2);
});

it('warns when the payment details texts depend on are not set', function () {
    config(['billing.business.phone' => '']);

    expect(collect(app(TodayChecklist::class)->items())->firstWhere('key', 'business-details')['text'])->toContain('the business phone');
});

it('says on the overview when no tariff covers the month, as with a database left without one', function () {
    Connection::query()->create(['customer_id' => $this->customer->id, 'connection_number' => 'F5-C1', 'status' => 'ACTIVE', 'connected_at' => '2026-01-01', 'tariff_category' => 'DOMESTIC']);
    $tariffItem = fn () => collect(app(TodayChecklist::class)->forOverview())->firstWhere('key', 'tariff');

    expect($tariffItem()['text'])->toBe('No domestic tariff for November: readings for 1 connection cannot be billed.')
        ->and($tariffItem()['url'])->toBe(route('admin.billing.tariffs'));

    TariffSchedule::create(['name' => 'F5', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    expect($tariffItem())->toBeNull();
});
