<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MpesaPrompt;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Mpesa\PayPrompts;
use App\Services\AccountService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

// Daraja's public sandbox test data (developer.safaricom.co.ke, M-Pesa Express simulator): shortcode 174379 and its
// passkey. Every Safaricom call here is faked; nothing reaches the network.
const SANDBOX_SHORTCODE = '174379';
const SANDBOX_PASSKEY = 'bfb279f9aa9bdbcf158e97dd71a467cd2e0c893059b10f78e6b72ada1ed2c919';

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Prompts', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $this->makeCustomer = function (string $number, ?string $phone = '0712 345 678'): Customer {
        $customer = Customer::create(['customer_number' => $number, 'name' => 'Payer '.$number, 'status' => 'ACTIVE', 'phone' => $phone]);
        $connection = Connection::create(['connection_number' => 'CON-'.$number, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
        $installation = MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'M-'.$number, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
        ]);
        app(ReadingService::class)->record($installation, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-25'), '5', $this->admin); // 500.00
        app(ReadingService::class)->record($installation, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-25'), '8', $this->admin); // 300.00

        return $customer;
    };
    $this->alice = ($this->makeCustomer)('10427');
    $this->token = str_repeat('s', 40); // the C2B callbacks' token
    $this->stkToken = str_repeat('k', 40); // the prompt results' own token
    $this->switchOn = function (): void {
        config([
            'mpesa.environment' => 'sandbox', 'mpesa.consumer_key' => 'sandbox-key', 'mpesa.consumer_secret' => 'sandbox-secret',
            'mpesa.c2b.callback_token' => $this->token, 'mpesa.c2b.auto_record' => true,
            'mpesa.stk' => array_replace(config('mpesa.stk'), ['enabled' => true, 'shortcode' => SANDBOX_SHORTCODE, 'passkey' => SANDBOX_PASSKEY, 'callback_token' => $this->stkToken, 'callback_url' => null, 'allowed_ips' => []]),
        ]);
    };
    $this->checkout = 'ws_CO_20112026090000123712345678';
    // Safaricom: the token, the push accepted, and (unless a test says otherwise) the query still in progress. Faked once
    // and read at request time (a second Http::fake for the same URL would never be used): a test changes
    // $this->checkout or calls fakeDaraja again with another query answer.
    $this->fakeDaraja = function (array $query = ['requestId' => 'x', 'errorCode' => '500.001.1001', 'errorMessage' => 'The transaction is being processed'], int $queryStatus = 500): void {
        [$this->queryReply, $this->queryStatus] = [$query, $queryStatus];
        if ($this->faked ?? false) {
            return;
        }
        $this->faked = true;
        Http::fake([
            'sandbox.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'sandbox-token', 'expires_in' => '3599']),
            'sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => fn () => Http::response(['MerchantRequestID' => '29115-34620561-1', 'CheckoutRequestID' => $this->checkout,
                'ResponseCode' => '0', 'ResponseDescription' => 'Success. Request accepted for processing', 'CustomerMessage' => 'Success. Request accepted for processing']),
            'sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => fn () => Http::response($this->queryReply, $this->queryStatus),
        ]);
    };
    $this->send = fn (string $amount = '800', ?Customer $customer = null): MpesaPrompt => app(PayPrompts::class)->send($customer ?? $this->alice, $amount, $this->admin);
    $this->callback = function (array $stkCallback, ?string $token = null) {
        return $this->postJson(route('mpesa.stk.callback', ['token' => $token ?? $this->stkToken]), ['Body' => ['stkCallback' => $stkCallback + ['MerchantRequestID' => '29115-34620561-1']]]);
    };
    $this->paid = fn (string $receipt = 'TKK7RT61SV', float|int $amount = 800, ?string $checkout = null): array => [
        'CheckoutRequestID' => $checkout ?? $this->checkout, 'ResultCode' => 0, 'ResultDesc' => 'The service request is processed successfully.',
        'CallbackMetadata' => ['Item' => [
            ['Name' => 'Amount', 'Value' => $amount], ['Name' => 'MpesaReceiptNumber', 'Value' => $receipt],
            ['Name' => 'TransactionDate', 'Value' => 20261120085930], ['Name' => 'PhoneNumber', 'Value' => 254712345678],
        ]],
    ];
});

it('shows nothing and sends nothing without the Daraja settings', function () {
    // Switched on but no passkey: still off.
    config(['mpesa.stk.enabled' => true, 'mpesa.consumer_key' => 'k', 'mpesa.consumer_secret' => 's', 'mpesa.stk.callback_token' => $this->stkToken]);
    Http::fake();

    expect(PayPrompts::available())->toBeFalse();
    $this->actingAs($this->admin)->get(route('admin.billing.accounts.show', $this->alice))->assertOk()->assertDontSee('Send M-Pesa prompt');
    $this->actingAs($this->admin)->get(route('admin.payments.mpesa'))->assertOk()->assertDontSee('Prompts sent');
    expect(fn () => ($this->send)())->toThrow(ValidationException::class, 'not switched on');
    ($this->callback)(($this->paid)())->assertNotFound();
    Http::assertNothingSent();
    expect(MpesaPrompt::count())->toBe(0);
});

it('sends the prompt to the phone on file, for the balance, with the customer number as the account', function () {
    ($this->switchOn)();
    ($this->fakeDaraja)();

    $this->actingAs($this->admin)->get(route('admin.billing.accounts.show', $this->alice))->assertOk()->assertSee('Send M-Pesa prompt');
    expect(app(PayPrompts::class)->balanceAmount($this->alice))->toBe(800);
    $prompt = ($this->send)();

    expect($prompt->fresh())->status->toBe('PENDING')->checkout_request_id->toBe($this->checkout)->phone->toBe('254712345678')->account_reference->toBe('10427');
    Http::assertSent(function (Request $request) {
        if (! str_ends_with($request->url(), '/mpesa/stkpush/v1/processrequest')) {
            return false;
        }

        return $request->hasHeader('Authorization', 'Bearer sandbox-token')
            && $request['BusinessShortCode'] === SANDBOX_SHORTCODE && $request['PartyB'] === SANDBOX_SHORTCODE
            && $request['Timestamp'] === '20261120090000'
            // Daraja: Password = base64(Shortcode + Passkey + Timestamp)
            && $request['Password'] === base64_encode(SANDBOX_SHORTCODE.SANDBOX_PASSKEY.'20261120090000')
            && $request['TransactionType'] === 'CustomerPayBillOnline' && $request['Amount'] === 800
            && $request['PartyA'] === '254712345678' && $request['PhoneNumber'] === '254712345678'
            && $request['AccountReference'] === '10427' && $request['TransactionDesc'] === 'Water bill'
            && $request['CallBackURL'] === route('mpesa.stk.callback', ['token' => $this->stkToken]);
    });
});

it('rounds the balance up to whole shillings and refuses cents or more than is owed', function () {
    ($this->switchOn)();
    ($this->fakeDaraja)();
    app(PaymentService::class)->recordAndAllocate($this->alice, null, '0.50', 'CASH', now(), $this->admin);

    expect(app(PayPrompts::class)->balanceAmount($this->alice))->toBe(800); // 799.50 owed
    expect(fn () => ($this->send)('801'))->toThrow(ValidationException::class, 'At most KES 800, the balance owed.');
    expect(fn () => ($this->send)('12.50'))->toThrow(ValidationException::class, 'whole number of shillings');
    expect(fn () => ($this->send)('0'))->toThrow(ValidationException::class, 'whole number of shillings');
    expect(MpesaPrompt::count())->toBe(0);
    expect(($this->send)('300')->amount)->toBe('300.00');
});

it('records a paid prompt through the M-Pesa payments path, once however often Safaricom retries', function () {
    ($this->switchOn)();
    config(['mpesa.stk.allowed_ips' => ['127.0.0.1']]); // the test client's address
    ($this->fakeDaraja)();
    $prompt = ($this->send)();

    ($this->callback)(($this->paid)())->assertOk()->assertExactJson(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    ($this->callback)(($this->paid)())->assertOk(); // Safaricom retries

    $payment = Payment::query()->where('transaction_reference', 'TKK7RT61SV')->sole();
    $transaction = MpesaTransaction::query()->sole();
    expect($payment)->customer_id->toBe($this->alice->id)->method->toBe('MPESA')->amount->toBe('800.00')
        ->and(User::find($payment->recorded_by)->name)->toBe('Automatic (system)')
        ->and($transaction)->source->toBe('STK')->status->toBe('RECORDED')->payment_id->toBe($payment->id)->account_reference->toBe('10427')
        ->and($prompt->fresh())->status->toBe('PAID')->mpesa_receipt->toBe('TKK7RT61SV')->mpesa_transaction_id->toBe($transaction->id)
        ->and(app(AccountService::class)->accountBalance($this->alice))->toBe('0.00');
    // Limited to Safaricom's addresses: no need to ask Safaricom again.
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'stkpushquery'));
});

it('without an address list, never records a paid prompt by itself: an administrator records it once', function () {
    // Safaricom's query confirms the prompt was paid, but not the receipt number, which comes from the unsigned
    // callback alone: a made-up one recorded automatically would make the real receipt on the statement a second payment.
    ($this->switchOn)();
    ($this->fakeDaraja)(['ResponseCode' => '0', 'ResultCode' => '0', 'ResultDesc' => 'The service request is processed successfully.', 'CheckoutRequestID' => 'ws_CO_20112026090000123712345678'], 200);
    $prompt = ($this->send)();

    ($this->callback)(($this->paid)())->assertOk();

    $transaction = MpesaTransaction::query()->sole();
    expect($transaction)->status->toBe('MATCHED')->source->toBe('STK')->customer_id->toBe($this->alice->id)
        ->note->toContain('Safaricom\'s status check says it was paid')
        ->and(Payment::query()->where('transaction_reference', 'TKK7RT61SV')->exists())->toBeFalse()
        ->and($prompt->fresh())->status->toBe('PAID')->mpesa_receipt->toBe('TKK7RT61SV')->mpesa_transaction_id->toBe($transaction->id);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'stkpushquery') && $request['CheckoutRequestID'] === $this->checkout);

    // Staff see it waiting, on the customer's page and on the M-Pesa page with the receipt, amount and the query's answer.
    Livewire::actingAs($this->admin)->test('admin.payments.mpesa-prompt', ['customerId' => $this->alice->id])
        ->assertSee('Receipt TKK7RT61SV: waiting on the M-Pesa payments page to be recorded.');
    $page = Livewire::actingAs($this->admin)->test('admin.payments.mpesa')
        ->assertSee('TKK7RT61SV')->assertSee('M-Pesa prompt')->assertSee('800.00')->assertSee('status check says it was paid')
        ->assertSee('Record for Payer 10427');

    // One click (and its confirmation) records it through the usual path; doing it again records nothing more.
    $page->call('askAssignTo', $transaction->id, $this->alice->id)->call('confirmPending');
    $page->call('askAssignTo', $transaction->id, $this->alice->id)->call('confirmPending');

    $payment = Payment::query()->where('transaction_reference', 'TKK7RT61SV')->sole();
    expect($payment)->customer_id->toBe($this->alice->id)->amount->toBe('800.00')->recorded_by->toBe($this->admin->id)
        ->and($transaction->fresh()->status)->toBe('RECORDED');

    // The real receipt arriving later on Safaricom's notification is not a second payment.
    config(['mpesa.c2b.enabled' => true]);
    $this->postJson(route('mpesa.c2b.confirmation', ['token' => $this->token]), [
        'TransactionType' => 'Pay Bill', 'TransID' => 'TKK7RT61SV', 'TransTime' => '20261120085930', 'TransAmount' => '800.00',
        'BusinessShortCode' => SANDBOX_SHORTCODE, 'BillRefNumber' => '10427', 'MSISDN' => '2547 ***** 678', 'FirstName' => 'PAYER',
    ])->assertOk();
    expect(Payment::query()->where('transaction_reference', 'TKK7RT61SV')->count())->toBe(1);
});

it('with an address list, records a paid prompt straight away without asking Safaricom', function () {
    ($this->switchOn)();
    config(['mpesa.stk.allowed_ips' => ['127.0.0.1']]);
    ($this->fakeDaraja)(['ResponseCode' => '0', 'ResultCode' => '0', 'ResultDesc' => 'The service request is processed successfully.'], 200);
    ($this->send)();

    ($this->callback)(($this->paid)())->assertOk();

    expect(MpesaTransaction::query()->sole()->status)->toBe('RECORDED')
        ->and(User::find(Payment::query()->where('transaction_reference', 'TKK7RT61SV')->sole()->recorded_by)->name)->toBe('Automatic (system)');
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'stkpushquery'));
});

it('holds a paid result that Safaricom\'s status check says was not paid', function () {
    // A forged "paid" result for a real prompt, posted to a leaked URL: filed for review, never recorded with nobody checking.
    ($this->switchOn)();
    ($this->fakeDaraja)(['ResponseCode' => '0', 'ResultCode' => '1032', 'ResultDesc' => 'Request cancelled by user'], 200);
    $prompt = ($this->send)();

    ($this->callback)(($this->paid)())->assertOk();

    expect(MpesaTransaction::query()->sole())->status->toBe('NEEDS_REVIEW')->note->toContain('status check says it was not paid (Request cancelled by user)')
        ->and(Payment::query()->where('transaction_reference', 'TKK7RT61SV')->exists())->toBeFalse()
        ->and($prompt->fresh()->status)->toBe('PAID');
    $this->actingAs($this->admin)->get(route('admin.payments.mpesa'))->assertOk()->assertSee('TKK7RT61SV')->assertSee('M-Pesa prompt')->assertSee('Prompts sent');
});

it('holds a paid amount different from what the prompt asked for', function () {
    ($this->switchOn)();
    config(['mpesa.stk.allowed_ips' => ['127.0.0.1']]);
    ($this->fakeDaraja)();
    ($this->send)();

    ($this->callback)(($this->paid)('TKK7RT61SV', 80))->assertOk();

    expect(MpesaTransaction::query()->sole())->status->toBe('NEEDS_REVIEW')->note->toContain('asked for KES 800.00, but M-Pesa reports KES 80.00')
        ->and(Payment::count())->toBe(0);
});

it('stores a cancelled prompt once and shows it to staff', function () {
    ($this->switchOn)();
    ($this->fakeDaraja)();
    $prompt = ($this->send)();

    ($this->callback)(['CheckoutRequestID' => $this->checkout, 'ResultCode' => 1032, 'ResultDesc' => 'Request cancelled by user'])->assertOk();
    ($this->callback)(['CheckoutRequestID' => $this->checkout, 'ResultCode' => 1032, 'ResultDesc' => 'Request cancelled by user'])->assertOk();

    expect($prompt->fresh())->status->toBe('CANCELLED')->result_code->toBe('1032')->result_desc->toBe('Request cancelled by user')
        ->and(MpesaTransaction::count())->toBe(0);
    $this->actingAs($this->admin)->get(route('admin.payments.mpesa'))->assertSee('Cancelled by the customer')->assertSee('Payer 10427');
});

it('stores a failed prompt with M-Pesa\'s reason', function () {
    ($this->switchOn)();
    ($this->fakeDaraja)();
    $prompt = ($this->send)();

    ($this->callback)(['CheckoutRequestID' => $this->checkout, 'ResultCode' => 1, 'ResultDesc' => 'The balance is insufficient for the transaction.'])->assertOk();

    expect($prompt->fresh())->status->toBe('FAILED')->result_desc->toBe('The balance is insufficient for the transaction.');
    $this->actingAs($this->admin)->get(route('admin.payments.mpesa'))->assertSee('Not paid')->assertSee('The balance is insufficient');
});

it('records a receipt once when Safaricom\'s C2B notification brings it too, whichever comes first', function () {
    ($this->switchOn)();
    config(['mpesa.c2b.enabled' => true, 'mpesa.c2b.allowed_ips' => ['127.0.0.1'], 'mpesa.stk.allowed_ips' => ['127.0.0.1']]);
    $c2b = fn (string $receipt) => $this->postJson(route('mpesa.c2b.confirmation', ['token' => $this->token]), [
        'TransactionType' => 'Pay Bill', 'TransID' => $receipt, 'TransTime' => '20261120085930', 'TransAmount' => '800.00',
        'BusinessShortCode' => SANDBOX_SHORTCODE, 'BillRefNumber' => '10427', 'MSISDN' => '2547 ***** 678', 'FirstName' => 'PAYER',
    ])->assertOk();

    // The prompt's result first, then the notification.
    ($this->fakeDaraja)();
    ($this->send)();
    ($this->callback)(($this->paid)('TKK7RT61SV'))->assertOk();
    $c2b('TKK7RT61SV');
    expect(Payment::query()->where('transaction_reference', 'TKK7RT61SV')->count())->toBe(1)
        ->and(MpesaTransaction::query()->where('trans_id', 'TKK7RT61SV')->count())->toBe(1);

    // The notification first, then the prompt's result, for a second customer.
    $bob = ($this->makeCustomer)('10428', '0722000111');
    $this->checkout = 'ws_CO_20112026090500999722000111';
    ($this->fakeDaraja)();
    $prompt = ($this->send)('800', $bob);
    $c2b2 = $this->postJson(route('mpesa.c2b.confirmation', ['token' => $this->token]), [
        'TransactionType' => 'Pay Bill', 'TransID' => 'TKK7RT62AB', 'TransTime' => '20261120085930', 'TransAmount' => '800.00',
        'BusinessShortCode' => SANDBOX_SHORTCODE, 'BillRefNumber' => '10428', 'MSISDN' => '2547 ***** 111', 'FirstName' => 'BOB',
    ])->assertOk();
    ($this->callback)(($this->paid)('TKK7RT62AB'))->assertOk();

    $transaction = MpesaTransaction::query()->where('trans_id', 'TKK7RT62AB')->sole();
    expect(Payment::query()->where('transaction_reference', 'TKK7RT62AB')->count())->toBe(1)
        ->and($transaction->source)->toBe('C2B')
        ->and($prompt->fresh())->status->toBe('PAID')->mpesa_transaction_id->toBe($transaction->id);
});

it('takes the receipt as already recorded when the statement brought it first', function () {
    ($this->switchOn)();
    config(['mpesa.stk.allowed_ips' => ['127.0.0.1']]);
    ($this->fakeDaraja)();
    ($this->send)();
    // Entered by hand from the customer's SMS before the result came.
    app(PaymentService::class)->recordAndAllocate($this->alice, null, '800.00', 'MPESA', now(), $this->admin, 'TKK7RT61SV');

    ($this->callback)(($this->paid)())->assertOk();

    expect(Payment::query()->where('transaction_reference', 'TKK7RT61SV')->count())->toBe(1)
        ->and(MpesaTransaction::query()->sole()->status)->toBe('ALREADY_RECORDED');
});

it('refuses a result for a request it did not send, a wrong token, or another address', function () {
    ($this->switchOn)();
    ($this->fakeDaraja)();
    ($this->send)();

    ($this->callback)(($this->paid)('TKK7RT61SV', 800, 'ws_CO_99999999999999999999'))->assertNotFound();
    ($this->callback)(($this->paid)(), str_repeat('x', 40))->assertNotFound();
    config(['mpesa.stk.allowed_ips' => ['196.201.214.200']]);
    ($this->callback)(($this->paid)())->assertForbidden();
    config(['mpesa.stk.allowed_ips' => []]);
    ($this->callback)(['CheckoutRequestID' => $this->checkout])->assertStatus(422);
    ($this->callback)(($this->paid)('bad'))->assertStatus(422);

    expect(MpesaTransaction::count())->toBe(0)->and(Payment::query()->where('method', 'MPESA')->count())->toBe(0)
        ->and(MpesaPrompt::query()->sole()->status)->toBe('PENDING');
});

it('sends one prompt at a time, not twice within two minutes, and at most three a day', function () {
    ($this->switchOn)();
    $prompts = app(PayPrompts::class);
    foreach (['ws_CO_A', 'ws_CO_B', 'ws_CO_C', 'ws_CO_D'] as $i => $checkout) {
        $this->checkout = $checkout;
        ($this->fakeDaraja)();
        if ($i === 3) {
            expect($prompts->refusal($this->alice))->toBe('3 prompts have already been sent to this customer today. Try again tomorrow.');
            expect(fn () => ($this->send)())->toThrow(ValidationException::class, 'already been sent to this customer today');
            break;
        }
        ($this->send)();
        expect(fn () => ($this->send)())->toThrow(ValidationException::class, 'is still waiting for the customer');
        ($this->callback)(['CheckoutRequestID' => $checkout, 'ResultCode' => 1032, 'ResultDesc' => 'Request cancelled by user'])->assertOk();
        if ($i < 2) { // (the third reaches the day's limit, which is said first)
            expect(fn () => ($this->send)())->toThrow(ValidationException::class, 'less than 2 minutes ago');
        }
        $this->travel(3)->minutes();
    }
    expect(MpesaPrompt::count())->toBe(3);

    // The next day, again.
    $this->travelTo(Carbon::parse('2026-11-21 08:00:00', 'Africa/Nairobi'));
    expect($prompts->refusal($this->alice))->toBeNull();
});

it('holds one waiting prompt per customer in the database too', function () {
    MpesaPrompt::query()->create(['customer_id' => $this->alice->id, 'amount' => '100.00', 'phone' => '254712345678', 'account_reference' => '10427', 'status' => 'PENDING']);

    expect(fn () => MpesaPrompt::query()->create(['customer_id' => $this->alice->id, 'amount' => '100.00', 'phone' => '254712345678', 'account_reference' => '10427', 'status' => 'PENDING']))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('never sends to a typed number: only a customer with a Kenyan mobile on file, still active, who owes something', function () {
    ($this->switchOn)();
    ($this->fakeDaraja)();
    $landline = ($this->makeCustomer)('10429', '020 123 4567');
    $prompts = app(PayPrompts::class);

    expect($prompts->refusal($landline))->toContain('not a Kenyan mobile number');
    $this->alice->update(['status' => 'INACTIVE']);
    expect($prompts->refusal($this->alice))->toContain('closed');
    $this->alice->update(['status' => 'ACTIVE']);
    app(PaymentService::class)->recordAndAllocate($this->alice, null, '800.00', 'CASH', now(), $this->admin);
    expect($prompts->refusal($this->alice))->toBe('Nothing is owed on this account.');
    Http::assertNothingSent();
});

it('says so when Safaricom refuses the request, and does not count it against the day', function () {
    ($this->switchOn)();
    Http::fake([
        'sandbox.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'sandbox-token']),
        'sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::response(['requestId' => '1', 'errorCode' => '400.002.02', 'errorMessage' => 'Bad Request - Invalid PhoneNumber'], 400),
    ]);

    $prompt = ($this->send)();

    expect($prompt->fresh())->status->toBe('FAILED')->result_desc->toBe('Not sent: M-Pesa refused the request (400): Bad Request - Invalid PhoneNumber')
        ->and(app(PayPrompts::class)->sentToday($this->alice))->toBe(0);
});

it('asks Safaricom about prompts with no result, and gives up on them in the end', function () {
    ($this->switchOn)();
    ($this->fakeDaraja)();
    $prompt = ($this->send)();

    // Too soon to ask.
    $this->artisan('mpesa:check-prompts')->assertSuccessful();
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'stkpushquery'));

    // Still in progress: stays waiting.
    $this->travel(4)->minutes();
    $this->artisan('mpesa:check-prompts')->assertSuccessful();
    expect($prompt->fresh())->status->toBe('PENDING')->query_attempts->toBe(1);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'stkpushquery') && $request['CheckoutRequestID'] === $this->checkout
        && $request['Password'] === base64_encode(SANDBOX_SHORTCODE.SANDBOX_PASSKEY.$request['Timestamp']));

    // An hour on with no answer: no answer, and the customer may be sent another.
    $this->travel(61)->minutes();
    $this->artisan('mpesa:check-prompts')->assertSuccessful();
    expect($prompt->fresh())->status->toBe('TIMED_OUT')
        ->and(app(PayPrompts::class)->refusal($this->alice))->toBeNull();
});

it('takes the query\'s answer: cancelled, or paid with the receipt still to come', function () {
    ($this->switchOn)();
    ($this->fakeDaraja)(['ResponseCode' => '0', 'ResultCode' => '1032', 'ResultDesc' => 'Request cancelled by user'], 200);
    $cancelled = ($this->send)();
    $this->travel(4)->minutes();
    $this->artisan('mpesa:check-prompts')->assertSuccessful();
    expect($cancelled->fresh()->status)->toBe('CANCELLED');

    $this->checkout = 'ws_CO_SECOND';
    ($this->fakeDaraja)(['ResponseCode' => '0', 'ResultCode' => '0', 'ResultDesc' => 'The service request is processed successfully.'], 200);
    $paid = ($this->send)();
    $this->travel(4)->minutes();
    $this->artisan('mpesa:check-prompts')->assertSuccessful();
    expect($paid->fresh())->status->toBe('PAID')->mpesa_transaction_id->toBeNull()->result_desc->toContain('recorded when the receipt arrives')
        ->and($paid->fresh()->label())->toBe(['Paid, waiting for the M-Pesa receipt', 'amber'])
        ->and(Payment::query()->where('method', 'MPESA')->count())->toBe(0);
    // Not shown as plainly "Paid" while no payment is linked.
    Livewire::actingAs($this->admin)->test('admin.payments.mpesa')->assertSee('Paid, waiting for the M-Pesa receipt');

    // The callback with the receipt, late: still taken, and recorded.
    config(['mpesa.stk.allowed_ips' => ['127.0.0.1']]);
    ($this->callback)(($this->paid)('TKK7RT63CD', 800, 'ws_CO_SECOND'))->assertOk();
    expect($paid->fresh()->mpesa_receipt)->toBe('TKK7RT63CD')
        ->and($paid->fresh()->label())->toBe(['Paid', 'green'])
        ->and(Payment::query()->where('transaction_reference', 'TKK7RT63CD')->count())->toBe(1);
});

it('sends from the customer\'s page and shows what became of it', function () {
    ($this->switchOn)();
    ($this->fakeDaraja)();

    Livewire::actingAs($this->admin)->test('admin.payments.mpesa-prompt', ['customerId' => $this->alice->id])
        ->assertSee('Send M-Pesa prompt')->assertSee('The balance, KES 800')
        ->set('choice', 'other')->set('amount', '900')->call('send')->assertHasErrors('amount')
        ->set('amount', '500')->call('send')->assertHasNoErrors()
        ->assertSee('Waiting for the customer')->assertSee('is still waiting for the customer');

    expect(MpesaPrompt::query()->sole())->amount->toBe('500.00')->requested_by->toBe($this->admin->id);
});

it('lets only administrators send prompts', function () {
    ($this->switchOn)();
    ($this->fakeDaraja)();
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);

    expect(fn () => app(PayPrompts::class)->send($this->alice, '800', $agent))->toThrow(AuthorizationException::class);
    Livewire::actingAs($agent)->test('admin.payments.mpesa-prompt', ['customerId' => $this->alice->id])->assertForbidden();
    expect(MpesaPrompt::count())->toBe(0);
});

it('takes prompt results only with their own token, never the C2B one', function () {
    ($this->switchOn)();
    ($this->fakeDaraja)();
    ($this->send)();

    // The C2B callbacks' token does not open the prompt result URL.
    ($this->callback)(['CheckoutRequestID' => $this->checkout, 'ResultCode' => 1032, 'ResultDesc' => 'Request cancelled by user'], $this->token)->assertNotFound();
    expect(MpesaPrompt::query()->sole()->status)->toBe('PENDING');

    // Without a token of its own (or one too short to be a secret), prompts are off.
    config(['mpesa.stk.callback_token' => null]);
    expect(PayPrompts::available())->toBeFalse();
    config(['mpesa.stk.callback_token' => str_repeat('k', 31)]);
    expect(PayPrompts::available())->toBeFalse();
    ($this->callback)(['CheckoutRequestID' => $this->checkout, 'ResultCode' => 1032], str_repeat('k', 31))->assertNotFound();
});

it('still takes the real "paid" result after a "cancelled" one posted first', function () {
    // Results are not signed: a made-up "cancelled" sent first to a leaked URL must not shut out Safaricom's "paid".
    ($this->switchOn)();
    config(['mpesa.stk.allowed_ips' => ['127.0.0.1']]);
    ($this->fakeDaraja)();
    $prompt = ($this->send)();

    ($this->callback)(['CheckoutRequestID' => $this->checkout, 'ResultCode' => 1032, 'ResultDesc' => 'Request cancelled by user'])->assertOk();
    expect($prompt->fresh()->status)->toBe('CANCELLED');
    ($this->callback)(($this->paid)())->assertOk();

    expect($prompt->fresh())->status->toBe('PAID')->result_code->toBe('0')->mpesa_receipt->toBe('TKK7RT61SV')
        ->and(Payment::query()->where('transaction_reference', 'TKK7RT61SV')->count())->toBe(1);
});

it('takes a "paid" result once, and a later "not paid" never undoes it', function () {
    ($this->switchOn)();
    config(['mpesa.stk.allowed_ips' => ['127.0.0.1']]);
    ($this->fakeDaraja)();
    $prompt = ($this->send)();

    ($this->callback)(($this->paid)('TKK7RT61SV'))->assertOk();
    // A second "paid" for the same prompt, even with another receipt, changes nothing.
    ($this->callback)(($this->paid)('TKK7RT69ZZ'))->assertOk();
    // Nor does a "cancelled" after it.
    ($this->callback)(['CheckoutRequestID' => $this->checkout, 'ResultCode' => 1032, 'ResultDesc' => 'Request cancelled by user'])->assertOk();

    expect($prompt->fresh())->status->toBe('PAID')->result_code->toBe('0')->mpesa_receipt->toBe('TKK7RT61SV')
        ->and(MpesaTransaction::query()->pluck('trans_id')->all())->toBe(['TKK7RT61SV'])
        ->and(Payment::query()->where('method', 'MPESA')->count())->toBe(1);
});

it('counts a prompt Safaricom gave no answer to, and warns staff it may still reach the phone', function () {
    ($this->switchOn)();
    // Read at request time (a second Http::fake for the same URL would never be used).
    // First: connected, sent, and no answer within the timeout: Safaricom may have taken it.
    $push = Http::failedConnection('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received');
    Http::fake([
        'sandbox.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'sandbox-token', 'expires_in' => '3599']),
        'sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => function ($request) use (&$push) {
            return $push($request);
        },
    ]);
    $prompts = app(PayPrompts::class);

    $prompt = ($this->send)();

    expect($prompt->fresh())->status->toBe('FAILED')->unanswered_send->toBeTrue()->checkout_request_id->toBeNull()
        ->result_desc->toBe(PayPrompts::UNANSWERED_SEND)
        ->and($prompt->fresh()->label())->toBe(['No answer from M-Pesa', 'amber'])
        ->and($prompts->sentToday($this->alice))->toBe(1)
        ->and($prompts->refusal($this->alice))->toContain('less than 2 minutes ago');
    Livewire::actingAs($this->admin)->test('admin.payments.mpesa-prompt', ['customerId' => $this->alice->id])
        ->assertSee('the customer may still get this prompt on their phone. Check with them before sending another.');

    // Never connected at all: certainly not sent, so it does not count.
    $this->travel(3)->minutes();
    $push = Http::failedConnection();
    $notSent = ($this->send)();
    expect($notSent->fresh())->status->toBe('FAILED')->unanswered_send->toBeFalse()->result_desc->toStartWith('Not sent: Could not reach M-Pesa')
        ->and($prompts->sentToday($this->alice))->toBe(1);

    // Two unanswered make three with one that was answered: the day's limit.
    $this->travel(3)->minutes();
    $push = fn () => Http::response(['errorMessage' => 'Gateway timeout'], 504);
    expect(($this->send)()->fresh()->unanswered_send)->toBeTrue();
    $this->travel(3)->minutes();
    MpesaPrompt::query()->create(['customer_id' => $this->alice->id, 'amount' => '100.00', 'phone' => '254712345678', 'account_reference' => '10427', 'status' => 'CANCELLED', 'checkout_request_id' => 'ws_CO_X']);
    expect($prompts->refusal($this->alice))->toBe('3 prompts have already been sent to this customer today. Try again tomorrow.');
});

it('treats a prompt left half-sent by a stopped server as one with no answer', function () {
    ($this->switchOn)();
    ($this->fakeDaraja)();
    $prompt = MpesaPrompt::query()->create(['customer_id' => $this->alice->id, 'amount' => '800.00', 'phone' => '254712345678', 'account_reference' => '10427', 'status' => 'PENDING']);

    $this->travel(11)->minutes();
    $this->artisan('mpesa:check-prompts')->assertSuccessful();

    expect($prompt->fresh())->status->toBe('FAILED')->unanswered_send->toBeTrue()
        ->and(app(PayPrompts::class)->sentToday($this->alice))->toBe(1);
});

it('logs a refused result without the payer\'s details or anything unbounded', function () {
    ($this->switchOn)();
    config(['mpesa.c2b.enabled' => true]);
    ($this->fakeDaraja)();
    ($this->send)();
    $logged = [];
    Log::listen(function ($message) use (&$logged) {
        $logged[] = [$message->message, $message->context];
    });

    // Malformed (a receipt that is not one), with the payer's phone number in it.
    ($this->callback)(($this->paid)('bad'))->assertStatus(422);
    // Unknown request, with a very long id.
    ($this->callback)(['CheckoutRequestID' => str_repeat('A', 5000), 'ResultCode' => 1032])->assertNotFound();
    // A C2B notification refused, with the payer's number and name.
    $this->postJson(route('mpesa.c2b.confirmation', ['token' => $this->token]), [
        'TransactionType' => 'Pay Bill', 'TransID' => str_repeat('T', 500), 'TransTime' => 'not a time', 'TransAmount' => '800.00',
        'BusinessShortCode' => SANDBOX_SHORTCODE, 'BillRefNumber' => '10427', 'MSISDN' => '254712345678', 'FirstName' => 'PAYER',
    ])->assertStatus(422);

    expect($logged)->toHaveCount(3)
        ->and($logged[0])->toBe(['Rejected M-Pesa prompt result.', ['checkout' => $this->checkout, 'result_code' => '0', 'errors' => ['payload']]])
        ->and($logged[1])->toBe(['M-Pesa prompt result for a request this app did not send.', ['checkout' => str_repeat('A', 64), 'result_code' => '1032']])
        ->and($logged[2][0])->toBe('Rejected M-Pesa notification.')
        ->and($logged[2][1]['trans_id'])->toBe(str_repeat('T', 64))->and($logged[2][1]['bill_ref'])->toBe('10427')
        ->and(json_encode($logged))->not->toContain('254712345678')->not->toContain('PAYER');
});
