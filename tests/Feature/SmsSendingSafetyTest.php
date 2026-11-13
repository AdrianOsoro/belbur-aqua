<?php

use App\Jobs\SendSms;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\SmsMessage;
use App\Models\User;
use App\Sms\AfricasTalkingGateway;
use App\Sms\Messenger;
use App\Sms\SmsGateway;
use App\Support\Settings;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 10:00:00', 'Africa/Nairobi'));
    // Pin every switch: CI runs with .env.example, and these tests must not depend on it.
    config(['sms.paused' => false, 'sms.daily_limit' => 0, 'sms.test_mode' => false, 'sms.test_numbers' => '', 'sms.inbound_token' => str_repeat('t', 40)]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);

    // A gateway that counts sends and answers from a script (SENT by default).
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

    $this->message = fn (string $status = 'QUEUED', string $phone = '+254712345678', array $extra = []) => SmsMessage::query()
        ->create(['kind' => 'manual', 'phone' => $phone, 'body' => 'Hello', 'status' => $status] + $extra);
    $this->run = fn (SmsMessage $message, int $attempt = 1) => tap((new SendSms($message->id))->withFakeQueueInteractions(), function (SendSms $job) use ($attempt) {
        $job->job->attempts = $attempt;
        $job->handle(app(SmsGateway::class));
    });
});

describe('Africa\'s Talking outcomes', function () {
    it('tells "not sent, try again" apart from "may have been sent" and "definitely failed"', function (mixed $reply, string $status) {
        Http::fake(['api.africastalking.com/*' => $reply]);
        $result = (new AfricasTalkingGateway('belbur', 'key', null, false))->send('+254712345678', 'Hi');

        expect($result['status'])->toBe($status);
    })->with([
        'host not found' => [fn () => Http::failedConnection('cURL error 6: Could not resolve host: api.africastalking.com'), 'RETRY'],
        'connection refused' => [fn () => Http::failedConnection('cURL error 7: Failed to connect to api.africastalking.com'), 'RETRY'],
        'connect timeout' => [fn () => Http::failedConnection('cURL error 28: Connection timed out after 5001 milliseconds'), 'RETRY'],
        'reply timed out' => [fn () => Http::failedConnection('cURL error 28: Operation timed out after 20001 milliseconds with 0 bytes received'), 'UNCONFIRMED'],
        'connection reset mid-request' => [fn () => Http::failedConnection('cURL error 56: Recv failure: Connection reset by peer'), 'UNCONFIRMED'],
        'busy (503)' => [fn () => Http::response('Service Unavailable', 503), 'RETRY'],
        'rate limited (429)' => [fn () => Http::response('Too Many Requests', 429), 'RETRY'],
        'server error (500)' => [fn () => Http::response('Internal Server Error', 500), 'UNCONFIRMED'],
        'bad gateway (502)' => [fn () => Http::response('Bad Gateway', 502), 'UNCONFIRMED'],
        'wrong API key (401)' => [fn () => Http::response('The supplied authentication is invalid', 401), 'FAILED'],
        'temporary fault for the recipient' => [fn () => Http::response(['SMSMessageData' => ['Message' => 'Sent to 0/1', 'Recipients' => [['status' => 'GatewayError', 'number' => '+254712345678']]]], 201), 'RETRY'],
        'invalid number' => [fn () => Http::response(['SMSMessageData' => ['Message' => 'Sent to 0/1', 'Recipients' => [['status' => 'InvalidPhoneNumber', 'number' => '+254712345678']]]], 201), 'FAILED'],
        'accepted' => [fn () => Http::response(['SMSMessageData' => ['Message' => 'Sent to 1/1', 'Recipients' => [['status' => 'Success', 'messageId' => 'ATX1', 'number' => '+254712345678']]]], 201), 'SENT'],
    ]);
});

describe('sending each text at most once', function () {
    it('never sends a message that is already sent, being sent or not confirmed', function (string $status) {
        ($this->run)(($this->message)($status));

        expect($this->gateway->sentTo)->toBe([]);
    })->with(['SENT', 'DELIVERED', 'SENDING', 'UNCONFIRMED', 'LOGGED', 'HELD', 'PAUSED', 'SKIPPED']);

    it('sends a failed message once even when "Try again" is clicked twice', function () {
        $message = ($this->message)('FAILED');
        $this->actingAs($this->admin);

        Livewire::test('admin.messages.sms-messages')->call('retry', $message->id)->call('retry', $message->id);

        expect($this->gateway->sentTo)->toHaveCount(1)->and($message->fresh()->status)->toBe('SENT');
    });

    it('records a retried message that fails again as failed, not stuck sending', function () {
        $message = ($this->message)('FAILED', extra: ['error' => 'InsufficientBalance', 'attempts' => 1]);
        $this->gateway->script = [['status' => 'FAILED', 'error' => 'InsufficientBalance']];
        // A failed text goes again only by a deliberate retry (the send job itself claims only QUEUED texts).
        app(Messenger::class)->retry($message);

        expect($message->fresh())->status->toBe('FAILED')->attempts->toBe(2);
    });

    it('retries a temporary fault after a pause, then gives up as failed on the last try', function () {
        $message = ($this->message)();
        $this->gateway->script = [['status' => 'RETRY', 'error' => 'Could not reach Africa\'s Talking.'], ['status' => 'RETRY', 'error' => 'Busy.'], ['status' => 'RETRY', 'error' => 'Busy.']];

        ($this->run)($message, 1)->assertReleased(60);
        expect($message->fresh())->status->toBe('QUEUED')->attempts->toBe(1)->error->toContain('Trying again shortly');

        ($this->run)($message, 2)->assertReleased(300);
        ($this->run)($message, 3)->assertNotReleased();
        expect($message->fresh())->status->toBe('FAILED')->attempts->toBe(3)->error->toBe('Busy.')->sent_at->toBeNull();
    });

    it('keeps an unconfirmed text out of "Try again" until an administrator chooses to send it anyway', function () {
        $message = ($this->message)();
        $this->gateway->script = [['status' => 'UNCONFIRMED', 'error' => 'No clear answer from Africa\'s Talking.']];
        ($this->run)($message);
        expect($message->fresh())->status->toBe('UNCONFIRMED')->sent_at->not->toBeNull();

        $this->actingAs($this->admin);
        $page = Livewire::test('admin.messages.sms-messages')->assertSee('Not confirmed')->assertSee('Send again anyway')->assertDontSee('Try again');
        $page->call('retry', $message->id);
        expect($this->gateway->sentTo)->toHaveCount(1)->and($message->fresh()->status)->toBe('UNCONFIRMED');

        $page->call('sendAnyway', $message->id);
        expect($this->gateway->sentTo)->toHaveCount(2)
            ->and($message->fresh()->status)->toBe('SENT')
            ->and(Activity::query()->where('action', 'text re-sent')->where('subject_id', $message->id)->exists())->toBeTrue();
    });

    it('treats a send interrupted for over ten minutes as not confirmed', function () {
        $fresh = ($this->message)('SENDING');
        $stuck = ($this->message)('SENDING');
        SmsMessage::query()->whereKey($stuck->id)->update(['updated_at' => now()->subMinutes(11)]);

        expect($fresh->fresh()->maybeSent())->toBeFalse()->and($stuck->fresh()->maybeSent())->toBeTrue();

        $this->actingAs($this->admin);
        Livewire::test('admin.messages.sms-messages')->call('sendAnyway', $fresh->id);
        expect($this->gateway->sentTo)->toBe([]);
        Livewire::test('admin.messages.sms-messages')->call('sendAnyway', $stuck->id);
        expect($this->gateway->sentTo)->toHaveCount(1);
    });
});

describe('pause, daily limit and test mode', function () {
    it('holds texts while paused and sends them when an administrator resumes', function () {
        config(['sms.paused' => true]);
        $message = ($this->message)();
        ($this->run)($message);
        expect($this->gateway->sentTo)->toBe([])
            ->and($message->fresh())->status->toBe('PAUSED')->error->toContain('paused');

        $this->actingAs($this->admin);
        Livewire::test('admin.messages.sms-messages')->assertSee('Texts are not going out')->assertDontSee('Send paused texts')->call('resumePaused');
        expect($this->gateway->sentTo)->toBe([]);

        config(['sms.paused' => false]);
        Livewire::test('admin.messages.sms-messages')->assertSee('Send paused texts')->call('resumePaused');
        expect($this->gateway->sentTo)->toHaveCount(1)->and($message->fresh())->status->toBe('SENT')->error->toBeNull();
    });

    it('stops at the daily limit and counts from the start of the business day', function () {
        config(['sms.daily_limit' => 2]);
        ($this->message)('SENT', extra: ['sent_at' => now()->subDay()]);
        ($this->message)('DELIVERED', extra: ['sent_at' => now()->subHour()]);
        ($this->message)('LOGGED', extra: ['sent_at' => now()->subHour()]);

        ($this->run)($first = ($this->message)());
        ($this->run)($second = ($this->message)());

        expect($first->fresh()->status)->toBe('SENT')
            ->and($second->fresh())->status->toBe('PAUSED')->error->toContain('limit of 2');
    });

    it('in test mode, texts only the staff phones and logs every other text', function () {
        config(['sms.test_mode' => true, 'sms.test_numbers' => '0712 345 678, +254 722 000 111']);
        ($this->run)($staff = ($this->message)(phone: '+254722000111'));
        ($this->run)($customer = ($this->message)(phone: '+254799999999'));

        expect($this->gateway->sentTo)->toBe(['+254722000111'])
            ->and($staff->fresh()->status)->toBe('SENT')
            ->and($customer->fresh())->status->toBe('LOGGED')->error->toBe('Test mode: not sent to the customer.');

        $this->actingAs($this->admin);
        Livewire::test('admin.messages.sms-messages')->assertSee('Test mode is on')->assertSee('+254712345678, +254722000111');
    });

    it('sends nothing in test mode when no staff phone is set', function () {
        config(['sms.test_mode' => true]);
        ($this->run)(($this->message)());

        expect($this->gateway->sentTo)->toBe([]);
    });

    it('only accepts phone numbers as test-mode phones', function () {
        expect(fn () => Settings::save(['sms.test_numbers' => 'call me'], $this->admin))->toThrow(ValidationException::class);
        Settings::save(['sms.test_numbers' => '0712 345 678, 0722 000 111', 'sms.daily_limit' => 500], $this->admin);

        expect(config('sms.test_numbers'))->toBe('0712 345 678, 0722 000 111')->and(config('sms.daily_limit'))->toBe(500);
    });
});

describe('customers texting STOP', function () {
    beforeEach(function () {
        $this->customer = Customer::create(['customer_number' => 'STOP-1', 'name' => 'Stopper', 'status' => 'ACTIVE', 'phone' => '0712 345 678']);
        $this->text = fn (string $text) => $this->post('/sms/inbound/'.str_repeat('t', 40), ['from' => '+254712345678', 'text' => $text])->assertOk();
    });

    it('stops announcements on STOP and restarts them on START, with a reply and an audit entry', function () {
        ($this->text)('stop');
        expect($this->customer->fresh()->sms_opt_out)->toBeTrue()
            ->and(SmsMessage::query()->where('kind', 'self_service')->latest('id')->first()->body)->toContain('no longer get announcements')->toContain('START')
            ->and(Activity::query()->where('action', 'announcements stopped')->where('subject_id', $this->customer->id)->exists())->toBeTrue();

        $this->travel(11)->minutes();
        ($this->text)('Anza');
        expect($this->customer->fresh()->sms_opt_out)->toBeFalse()
            ->and(SmsMessage::query()->where('kind', 'self_service')->latest('id')->first()->body)->toContain('announcements again');
    });

    it('records and confirms a STOP even inside the ten-minute limit', function () {
        ($this->text)('BAL');
        ($this->text)('ACHA');

        // A STOP that changes something is always confirmed (it used to be silent after another reply).
        expect($this->customer->fresh()->sms_opt_out)->toBeTrue()
            ->and(SmsMessage::query()->where('kind', 'self_service')->count())->toBe(2);
    });

    it('mentions STOP in the help reply', function () {
        ($this->text)('hello');

        expect(SmsMessage::query()->where('kind', 'self_service')->first()->body)->toContain('STOP to stop announcements');
    });
});
