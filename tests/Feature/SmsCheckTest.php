<?php

use App\Models\SmsMessage;
use App\Sms\Messenger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * php artisan sms:check: whether texts really go out, and through which Africa's Talking account, proved by reading
 * the account's credit. It never sends a text and never shows the API key.
 */

const SMS_CHECK_KEY = 'atsk_test_0123456789abcdef0123456789abcdef';
const SMS_CHECK_TOKEN = 'callback-secret-0123456789abcdef0123456789';

beforeEach(function () {
    config([
        'sms.driver' => 'africastalking',
        'sms.africastalking' => ['username' => 'sandbox', 'api_key' => SMS_CHECK_KEY, 'from' => 'BELBUR', 'sandbox' => true],
        'sms.paused' => false, 'sms.daily_limit' => 500, 'sms.test_mode' => true, 'sms.test_numbers' => '0712 345 678',
        'sms.inbound_token' => SMS_CHECK_TOKEN, 'sms.low_balance' => '500', 'app.url' => 'https://billing.example.co.ke',
    ]);
    // As on the server, where the console request is built from APP_URL (https).
    url()->forceRootUrl('https://billing.example.co.ke');
    url()->forceScheme('https');
});

it('proves the sandbox account works by reading its credit, and sends nothing', function () {
    Http::fake(['api.sandbox.africastalking.com/version1/user*' => Http::response(['UserData' => ['balance' => 'KES 1000.0000']])]);

    $this->artisan('sms:check')
        ->expectsOutputToContain('SANDBOX')
        ->expectsOutputToContain('The username and API key work. Credit: KES 1000.00.')
        ->expectsOutputToContain('Texts can go out. Nothing was sent.')
        ->doesntExpectOutputToContain(SMS_CHECK_KEY)
        ->doesntExpectOutputToContain(SMS_CHECK_TOKEN)
        ->assertExitCode(0);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'GET' && $request->hasHeader('apiKey', SMS_CHECK_KEY)
        && str_contains($request->url(), 'username=sandbox'));
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'messaging'));
});

it('says when Africa\'s Talking refuses the username and key', function () {
    Http::fake(['*' => Http::response('The supplied authentication is invalid', 401)]);

    $this->artisan('sms:check')
        ->expectsOutputToContain('Africa\'s Talking refused the username and API key (HTTP 401)')
        ->expectsOutputToContain('Texts cannot go out')
        ->assertExitCode(1);
});

it('says when Africa\'s Talking cannot be reached at all', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 6: Could not resolve host'));

    $this->artisan('sms:check')->expectsOutputToContain('Could not reach Africa\'s Talking')->assertExitCode(1);
});

it('says texts are only logged without an API key, and asks nothing of Africa\'s Talking', function () {
    config(['sms.africastalking.api_key' => null, 'sms.driver' => 'log']);
    Http::fake();

    $this->artisan('sms:check')->expectsOutputToContain('Texts are only logged: AFRICASTALKING_API_KEY is not set.')->assertExitCode(1);
    Http::assertNothingSent();
});

it('refuses a username that does not fit the sandbox or the live API', function (string $username, bool $sandbox, string $says) {
    config(['sms.africastalking.username' => $username, 'sms.africastalking.sandbox' => $sandbox]);
    Http::fake(['*' => Http::response(['UserData' => ['balance' => 'KES 10.0000']])]);

    $this->artisan('sms:check')->expectsOutputToContain($says)->assertExitCode(1);
})->with([
    'a live username on the sandbox' => ['belbur', true, 'The sandbox needs the username "sandbox"'],
    'the sandbox username on the live API' => ['sandbox', false, 'works only in the sandbox'],
]);

it('reads the live account at the live address, and warns about low credit and a missing sender ID', function () {
    config(['sms.africastalking.username' => 'belbur', 'sms.africastalking.sandbox' => false, 'sms.africastalking.from' => null]);
    Http::fake(['api.africastalking.com/version1/user*' => Http::response(['UserData' => ['balance' => 'KES 120.5000']])]);

    $this->artisan('sms:check')
        ->expectsOutputToContain('LIVE (real texts, charged) at api.africastalking.com')
        ->expectsOutputToContain('Credit: KES 120.50, below the low-credit warning of 500')
        ->expectsOutputToContain('Set AFRICASTALKING_FROM to the registered sender ID')
        ->assertExitCode(0);
    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://api.africastalking.com/version1/user'));
});

it('shows the switches that decide who gets real texts, staff phones half hidden', function () {
    Http::fake(['*' => Http::response(['UserData' => ['balance' => 'KES 10.0000']])]);

    $this->artisan('sms:check')
        ->expectsOutputToContain('On: real texts only to +254712•••678')
        ->expectsOutputToContain('500 texts a day (0 handed over today)')
        ->doesntExpectOutputToContain('+254712345678')
        ->assertSuccessful();

    config(['sms.test_mode' => false, 'sms.daily_limit' => 0]);
    $this->artisan('sms:check')->expectsOutputToContain('Off: customers get real texts.')->expectsOutputToContain('None (SMS_DAILY_LIMIT=0)')->assertSuccessful();
});

it('gives the callback addresses with the secret only when asked', function () {
    Http::fake(['*' => Http::response(['UserData' => ['balance' => 'KES 10.0000']])]);

    $this->artisan('sms:check')
        ->expectsOutputToContain('https://billing.example.co.ke/sms/delivery/[SMS_INBOUND_TOKEN]')
        ->doesntExpectOutputToContain(SMS_CHECK_TOKEN)
        ->assertSuccessful();
    $this->artisan('sms:check --show-callbacks')
        ->expectsOutputToContain('https://billing.example.co.ke/sms/delivery/'.SMS_CHECK_TOKEN)
        ->expectsOutputToContain('https://billing.example.co.ke/sms/inbound/'.SMS_CHECK_TOKEN)
        ->assertSuccessful();

    url()->forceScheme('http');
    $this->artisan('sms:check')->expectsOutputToContain('The addresses are not https (APP_URL)')->assertSuccessful();

    config(['sms.inbound_token' => 'short']);
    $this->artisan('sms:check')->expectsOutputToContain('SMS_INBOUND_TOKEN is not set')->assertSuccessful();
});

/*
 * --send-test: one text to a staff test phone, through the same steps as every text, only once the account answers.
 */

function smsCheckSendFake(array $recipient, int $status = 201): void
{
    Http::fake([
        'api.sandbox.africastalking.com/version1/user*' => Http::response(['UserData' => ['balance' => 'KES 10.0000']]),
        'api.sandbox.africastalking.com/version1/messaging' => Http::response(['SMSMessageData' => ['Message' => 'Sent to 1/1', 'Recipients' => [$recipient + ['number' => '+254712345678']]]], $status),
    ]);
}

it('sends one test text to a staff test phone, recorded like any text', function () {
    smsCheckSendFake(['status' => 'Success', 'statusCode' => 101, 'messageId' => 'ATXid_test']);

    $this->artisan('sms:check --send-test=0712345678')
        ->expectsOutputToContain('Sent to +254712•••678: Africa\'s Talking took it (ATXid_test). It shows in the sandbox simulator for that number.')
        ->expectsOutputToContain('Texts can go out. One test text was sent.')
        ->assertExitCode(0);

    $message = SmsMessage::query()->sole();
    expect($message)->kind->toBe('test')->status->toBe(SmsMessage::SENT)->phone->toBe('+254712345678')->customer_id->toBeNull()
        ->and($message->body)->toContain('Belbur Aqua test text');
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/version1/messaging') && $request['to'] === '+254712345678'
        && $request['from'] === 'BELBUR' && $request['username'] === 'sandbox');
});

it('sends a test text only to a staff test phone, and only a Kenyan one', function (string $phone, string $says) {
    smsCheckSendFake(['status' => 'Success', 'messageId' => 'x']);

    $this->artisan('sms:check --send-test='.$phone)->expectsOutputToContain($says)->assertExitCode(1);

    expect(SmsMessage::query()->count())->toBe(0);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'messaging'));
})->with([
    'not a test phone' => ['0722000111', 'is not a staff test phone. Add it to SMS_TEST_NUMBERS'],
    'not a Kenyan mobile' => ['0412345678', 'is not a Kenyan mobile number'],
]);

it('sends no test text through an account that does not answer', function () {
    Http::fake(['*' => Http::response('The supplied authentication is invalid', 401)]);

    $this->artisan('sms:check --send-test=0712345678')->expectsOutputToContain('Texts cannot go out')->assertExitCode(1);

    expect(SmsMessage::query()->count())->toBe(0);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'messaging'));
});

it('keeps to the pause, and says so', function () {
    config(['sms.paused' => true]);
    smsCheckSendFake(['status' => 'Success', 'messageId' => 'x']);

    $this->artisan('sms:check --send-test=0712345678')
        ->expectsOutputToContain('Not sent to +254712•••678: Held: sending is paused')
        ->expectsOutputToContain('the test text did not go out')
        ->assertExitCode(1);
    expect(SmsMessage::query()->sole()->status)->toBe(SmsMessage::PAUSED);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'messaging'));
});

it('says why Africa\'s Talking refused the test text', function () {
    smsCheckSendFake(['status' => 'InsufficientBalance', 'statusCode' => 405]);

    $this->artisan('sms:check --send-test=0712345678')->expectsOutputToContain('Not sent to +254712•••678: Not enough SMS credit (InsufficientBalance)')->assertExitCode(1);
});

it('does not leave a test text promising a retry that never comes', function () {
    Http::fake([
        'api.sandbox.africastalking.com/version1/user*' => Http::response(['UserData' => ['balance' => 'KES 10.0000']]),
        'api.sandbox.africastalking.com/version1/messaging' => Http::response('busy', 503),
    ]);

    $this->artisan('sms:check --send-test=0712345678')->expectsOutputToContain('Run sms:check --send-test again.')->assertExitCode(1);

    $message = SmsMessage::query()->sole();
    expect($message->status)->toBe(SmsMessage::FAILED)->and($message->error)->not->toContain('Trying again shortly');
    expect(Messenger::retryableFailed()->count())->toBe(0);
});

it('needs no sender ID in the sandbox', function () {
    config(['sms.africastalking.from' => null]);
    Http::fake(['*' => Http::response(['UserData' => ['balance' => 'KES 10.0000']])]);

    $this->artisan('sms:check')->expectsOutputToContain('None: right for the sandbox.')->assertSuccessful();
});

it('says in plain words when Africa\'s Talking refuses the sender ID', function () {
    // As the sandbox answered for a sender ID registered only on the live account.
    Http::fake([
        'api.sandbox.africastalking.com/version1/user*' => Http::response(['UserData' => ['balance' => 'KES -861.4000']]),
        'api.sandbox.africastalking.com/version1/messaging' => Http::response(['SMSMessageData' => ['Message' => 'InvalidSenderId', 'Recipients' => []]], 201),
    ]);

    $this->artisan('sms:check --send-test=0712345678')
        ->expectsOutputToContain('the sandbox accepts only a sender ID created in the sandbox')
        ->expectsOutputToContain('Not sent to +254712•••678: The sender ID is not set up on Africa\'s Talking (check the sender ID in settings) (InvalidSenderId)')
        ->assertExitCode(1);
});
