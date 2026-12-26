<?php

use App\Http\Controllers\SmsDeliveryReportController;
use App\Jobs\SendSms;
use App\Jobs\SendSmsCampaign;
use App\Models\Customer;
use App\Models\SmsCampaign;
use App\Models\SmsMessage;
use App\Models\User;
use App\Sms\MessageAudience;
use App\Sms\Messenger;
use App\Sms\SmsGateway;
use Carbon\Carbon;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-24 10:00:00', 'Africa/Nairobi'));
    config(['sms.paused' => false, 'sms.daily_limit' => 0, 'sms.test_mode' => false, 'sms.test_numbers' => '']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);

    $this->gateway = new class implements SmsGateway
    {
        /** @var list<string> */
        public array $sentTo = [];

        /** @var list<array<string, mixed>> */
        public array $script = [];

        public function send(string $phone, string $message): array
        {
            $this->sentTo[] = $phone;

            return array_shift($this->script) ?? ['status' => 'SENT', 'provider_message_id' => 'AT-'.count($this->sentTo)];
        }

        public function balance(): ?string
        {
            return null;
        }
    };
    app()->instance(SmsGateway::class, $this->gateway);

    $this->customer = Customer::create(['customer_number' => 'SP-1', 'name' => 'Samwel Two Phones', 'status' => 'ACTIVE',
        'phone' => '0728000111', 'alt_phone' => '0740000222']);
});

it('sends a customer\'s text to their second phone as well, as its own text', function () {
    $message = app(Messenger::class)->sendFromStaff($this->customer, 'Hello', $this->admin);

    expect($this->gateway->sentTo)->toBe(['+254728000111', '+254740000222']);
    $copy = SmsMessage::query()->where('copy_of_id', $message->id)->sole();
    expect($copy)->phone->toBe('+254740000222')->body->toBe('Hello')->status->toBe(SmsMessage::SENT)
        ->kind->toBe('manual')->subject->toBeNull()->customer_id->toBe($this->customer->id);
    // A delivery report for the copy is its own.
    SmsDeliveryReportController::apply($copy, 'Success', '');
    expect($copy->fresh()->status)->toBe(SmsMessage::DELIVERED)->and($message->fresh()->status)->toBe(SmsMessage::SENT);
});

it('sends announcements to the second phone too and counts them on the compose screen', function () {
    $message = app(Messenger::class)->queue($this->customer, 'announcement', 'Water off tomorrow', 'campaign:1:'.$this->customer->id, $this->admin);

    expect($message->fresh()->status)->toBe(SmsMessage::SENT)
        ->and($this->gateway->sentTo)->toBe(['+254728000111', '+254740000222'])
        ->and(app(MessageAudience::class)->count('all'))->toMatchArray(['recipients' => 1, 'second_phones' => 1]);
});

it('sends nothing more when there is no second phone, or it is the same number', function (?string $second) {
    $this->customer->update(['alt_phone' => $second]);

    app(Messenger::class)->sendFromStaff($this->customer, 'Hello', $this->admin);

    expect($this->gateway->sentTo)->toBe(['+254728000111'])->and(SmsMessage::query()->whereNotNull('copy_of_id')->count())->toBe(0);
})->with(['none' => [null], 'same number' => ['+254 728 000 111'], 'not a mobile' => ['020 123 4567']]);

it('sends the copy only once the text has gone to the first phone, and only once', function () {
    $this->gateway->script = [['status' => 'FAILED', 'error' => 'InsufficientBalance']];
    $message = app(Messenger::class)->sendFromStaff($this->customer, 'Hello', $this->admin);

    expect($message->fresh()->status)->toBe(SmsMessage::FAILED)->and(SmsMessage::query()->whereNotNull('copy_of_id')->count())->toBe(0);

    // Tried again once the credit is topped up: now both get it.
    expect(app(Messenger::class)->retry($message->fresh()))->toBeTrue();
    expect($this->gateway->sentTo)->toBe(['+254728000111', '+254728000111', '+254740000222']);

    // Sent again on purpose later: the second phone already had it.
    $message->refresh()->update(['status' => SmsMessage::UNCONFIRMED]);
    app(Messenger::class)->retry($message->fresh(), $this->admin);
    expect(SmsMessage::query()->whereNotNull('copy_of_id')->count())->toBe(1)
        ->and(array_count_values($this->gateway->sentTo)['+254740000222'])->toBe(1);
});

it('does not send replies to a customer\'s text to the second phone', function () {
    app(Messenger::class)->queue($this->customer, 'self_service', 'Your balance is ...', null, null, false, '+254728000111');

    expect($this->gateway->sentTo)->toBe(['+254728000111']);
});

it('sends a paused copy to the second phone as it is now, and not when it was removed', function () {
    $message = app(Messenger::class)->sendFromStaff($this->customer, 'Hello', $this->admin);
    $copy = SmsMessage::query()->where('copy_of_id', $message->id)->sole();
    $copy->update(['status' => SmsMessage::PAUSED, 'provider_message_id' => null]);

    // Corrected while it waited: it goes to the new number, never to the first phone.
    $this->customer->update(['alt_phone' => '0740000333']);
    expect(app(Messenger::class)->resumePaused())->toBe(1)
        ->and($copy->fresh()->phone)->toBe('+254740000333')
        ->and(end($this->gateway->sentTo))->toBe('+254740000333');

    $copy->refresh()->update(['status' => SmsMessage::PAUSED]);
    $this->customer->update(['alt_phone' => null]);
    expect(app(Messenger::class)->resumePaused())->toBe(0)
        ->and($copy->fresh())->status->toBe(SmsMessage::SKIPPED)->error->toBe('Not sent: the customer has no second phone now.');
});

it('takes two numbers typed in Phone as the phone and the second phone', function (string $typed) {
    $this->actingAs($this->admin);
    $customer = Customer::create(['customer_number' => 'SP-2', 'name' => 'Two Numbers', 'status' => 'ACTIVE']);

    Livewire::test('admin.billing.customer-account-detail', ['customer' => $customer])
        ->call('editCustomer', $customer->id)
        ->set('phone', $typed)
        ->call('saveCustomer')
        ->assertHasNoErrors();

    expect($customer->fresh())->phone->toBe('0728718748')->alt_phone->toBe('0740383614');
})->with(['space' => ['0728718748 0740383614'], 'slash' => ['0728718748/0740383614'], 'comma, international' => ['+254 728 718 748, 0740 383 614']]);

it('says what to do with two numbers typed in Phone when Second phone has another', function () {
    $this->actingAs($this->admin);

    Livewire::test('admin.billing.customer-account-detail', ['customer' => $this->customer])
        ->call('editCustomer', $this->customer->id)
        ->set('phone', '0728718748 0740383614')
        ->call('saveCustomer')
        ->assertHasErrors('phone');

    expect($this->customer->fresh())->phone->toBe('0728000111')->alt_phone->toBe('0740000222');
});

// Announcements go once to a phone customers share (SendSmsCampaign), whichever of their phones it is.
it('sends an announcement once to each phone, first or second, and leaves no phone out', function () {
    $add = fn (string $number, string $phone, ?string $second) => Customer::create(['customer_number' => $number, 'name' => 'Customer '.$number, 'status' => 'ACTIVE', 'phone' => $phone, 'alt_phone' => $second]);
    $add('SP-2', '0740000222', null);          // their phone is SP-1's second phone
    $add('SP-3', '0728000111', '0740000222');  // both phones are SP-1's: nothing more to send
    $add('SP-4', '0722000444', '0740000222');  // their second phone already gets it
    $announce = function (string $body): array {
        $this->gateway->sentTo = [];
        $campaign = SmsCampaign::create(['body' => $body, 'audience' => 'all', 'audience_options' => [], 'audience_label' => 'All active customers', 'created_by' => $this->admin->id]);
        // As on the server: the one queue worker records every text first, then sends them in order.
        $queue = Queue::getFacadeRoot();
        Queue::fake();
        app()->call([new SendSmsCampaign($campaign->id), 'handle']);
        Queue::swap($queue);
        SmsMessage::query()->where('status', SmsMessage::QUEUED)->orderBy('id')->pluck('id')->each(fn (int $id) => SendSms::dispatchSync($id));

        return collect($this->gateway->sentTo)->countBy()->sortKeys()->all();
    };

    expect($announce('No water on Saturday.'))->toBe(['+254722000444' => 1, '+254728000111' => 1, '+254740000222' => 1]);

    // A second phone of their own: leaving the customer out would have left that phone with nothing.
    $add('SP-5', '0728000111', '0733000555');
    expect($announce('Water is back.'))->toMatchArray(['+254733000555' => 1, '+254740000222' => 1]);

    // Personal texts differ, so each customer gets theirs on both phones.
    expect($announce('Dear {customer_number}, thank you.'))->toBe(['+254722000444' => 1, '+254728000111' => 3, '+254733000555' => 1, '+254740000222' => 4]);
});

it('still copies an announcement to a second phone whose own text failed', function () {
    $body = 'No water on Saturday.';
    SmsMessage::create(['customer_id' => $this->customer->id, 'kind' => 'announcement', 'subject' => 'campaign:9:999', 'phone' => '+254740000222', 'body' => $body, 'status' => SmsMessage::FAILED]);
    app(Messenger::class)->queue($this->customer, 'announcement', $body, 'campaign:9:'.$this->customer->id, $this->admin);

    expect($this->gateway->sentTo)->toBe(['+254728000111', '+254740000222']);
});
