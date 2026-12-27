<?php

use App\Kcb\KcbNotification;
use App\Kcb\KcbSignature;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\ErrorReport;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Mpesa\MpesaPayments;
use App\Mpesa\StatementReconciliation;
use App\Services\AccountSettlementService;
use App\Services\PaymentReversalService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Support\SystemHealth;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

// One key pair for the file: making one takes a moment.
function kcbKey(): array
{
    static $pair = null;
    if ($pair === null) {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $pair = [$key, openssl_pkey_get_details($key)['key']];
    }

    return $pair;
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    $this->token = str_repeat('k', 40);
    config([
        'kcb.enabled' => true, 'kcb.callback_token' => $this->token, 'kcb.public_key' => kcbKey()[1], 'kcb.accounts' => ['8104670'], 'kcb.allowed_ips' => [],
        'mpesa.c2b.auto_record' => true, 'mpesa.c2b.enabled' => false,
        'billing.business.mpesa_paybill' => '522533', 'billing.business.mpesa_account' => '8104670', 'billing.business.mpesa_own_paybill' => '',
    ]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'KCB', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $this->customer = function (string $number, string $phone): Customer {
        $customer = Customer::create(['customer_number' => $number, 'name' => 'Payer '.$number, 'status' => 'ACTIVE', 'phone' => $phone]);
        $connection = Connection::create(['connection_number' => 'CON-'.$number, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
        $installation = MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'M-'.$number, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
        ]);
        app(ReadingService::class)->record($installation, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-25'), '8', $this->admin); // 800.00

        return $customer;
    };
    $this->alice = ($this->customer)('CUS-0001', '0712345678');
    $this->bob = ($this->customer)('CUS-0002', '0722000111');
    $this->mpesa = app(MpesaPayments::class);

    $this->account = fn (array $change = []): array => $change + [
        'transactionReference' => 'FT26324ABCDE', 'requestId' => 'req-1', 'channelCode' => '202', 'timestamp' => '20261120081500',
        'transactionAmount' => '800.00', 'currency' => 'KES', 'customerReference' => '8104670#CUS0001', 'customerName' => 'ALICE W',
        'customerMobileNumber' => '254712345678', 'balance' => '99999.00', 'narration' => 'Water', 'creditAccountIdentifier' => '8104670', 'organizationShortCode' => '522533', 'tillNumber' => '8104670',
    ];
    $this->till = fn (array $change = []): array => [
        'header' => ['messageID' => 'm-1', 'originatorConversationID' => 'c-1', 'channelCode' => '206', 'timeStamp' => '20261120081600'],
        'requestPayload' => ['primaryData' => ['businessKey' => '8104670', 'businessKeyType' => 'TillNumber'], 'additionalData' => ['notificationData' => $change + [
            'businessKey' => '8104670#CUS0001', 'debitMSISDN' => '254712345678', 'transactionAmt' => '800.00', 'transactionDate' => 'Fri Nov 20 08:15:30 EAT 2026',
            'transactionID' => 'UKK1AB2CD3', 'firstName' => 'ALICE', 'middleName' => '', 'lastName' => 'W', 'currency' => 'KES', 'narration' => 'Lipa na KCB', 'balance' => '99999.00', 'organizationShortCode' => '522533',
        ]]],
    ];
    $this->send = function (array|string $payload, ?string $signature = null, ?string $token = null) {
        $body = is_string($payload) ? $payload : json_encode($payload, JSON_PRETTY_PRINT);
        if ($signature === null) {
            openssl_sign($body, $raw, kcbKey()[0], OPENSSL_ALGO_SHA256);
            $signature = base64_encode($raw);
        }

        return $this->call('POST', '/kcb/ipn/'.($token ?? $this->token), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_SIGNATURE' => $signature], content: $body);
    };
    $this->statement = function (array $lines): UploadedFile {
        $path = (string) tempnam(sys_get_temp_dir(), 'kcb-');
        file_put_contents($path, "Transaction Date,Value Date,Transaction Details,Bank Reference,Money Out,Money In,Ledger Balance\n".implode("\n", $lines)."\n");

        return new UploadedFile($path, 'kcb.csv', 'text/csv', null, true);
    };
    $this->paid = fn (): string => number_format((float) Payment::query()->whereNull('reversed_at')->sum('amount'), 2, '.', '');
});

describe('who is let in', function () {
    it('is not there at all until it is switched on with a long secret', function () {
        config(['kcb.enabled' => false]);
        ($this->send)(($this->account)())->assertNotFound();
        config(['kcb.enabled' => true, 'kcb.callback_token' => 'short']);
        ($this->send)(($this->account)(), token: 'short')->assertNotFound();
        config(['kcb.callback_token' => $this->token]);
        ($this->send)(($this->account)(), token: str_repeat('x', 40))->assertNotFound();
        expect(MpesaTransaction::query()->count())->toBe(0);
    });

    it('refuses anything KCB did not sign, and records nothing', function () {
        $body = json_encode(($this->account)());
        openssl_sign($body, $raw, kcbKey()[0], OPENSSL_ALGO_SHA256);
        $other = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_sign($body, $forged, $other, OPENSSL_ALGO_SHA256);

        ($this->send)($body, '')->assertUnauthorized();
        ($this->send)($body, 'not base64 !!')->assertUnauthorized();
        ($this->send)($body, base64_encode($forged))->assertUnauthorized();
        // One figure changed after it was signed.
        ($this->send)(str_replace('800.00', '900.00', $body), base64_encode($raw))->assertUnauthorized();
        ($this->send)(str_repeat(' ', 70000).$body)->assertUnauthorized();
        expect(MpesaTransaction::query()->count())->toBe(0)->and(Payment::query()->count())->toBe(0);

        ($this->send)($body, base64_encode($raw))->assertOk();
    });

    it('asks KCB to try again while its key is missing or unsafe, and system health says so', function () {
        $private = '';
        openssl_pkey_export(kcbKey()[0], $private);
        $small = openssl_pkey_get_details(openssl_pkey_new(['private_key_bits' => 1024]))['key'];
        foreach ([null, 'rubbish', $private, $small, '/no/such/file.pem'] as $key) {
            config(['kcb.public_key' => $key]);
            ($this->send)(($this->account)())->assertStatus(503);
            expect(SystemHealth::problems())->toHaveKey('kcb');
        }
        config(['kcb.public_key' => kcbKey()[1]]);
        expect(SystemHealth::problems())->not->toHaveKey('kcb');
        config(['kcb.enabled' => false, 'kcb.public_key' => null]);
        expect(SystemHealth::problems())->not->toHaveKey('kcb');
    });

    it('takes the key as PEM text on one line, as bare base64, or from a file', function () {
        $pem = kcbKey()[1];
        $file = (string) tempnam(sys_get_temp_dir(), 'pem');
        file_put_contents($file, $pem);
        foreach ([str_replace("\n", '\n', $pem), (string) preg_replace('/-----[^-]+-----|\s/', '', $pem), $file] as $key) {
            config(['kcb.public_key' => $key]);
            expect(KcbSignature::key())->not->toBeNull();
        }
    });

    it('can also be limited to KCB\'s addresses', function () {
        config(['kcb.allowed_ips' => ['10.9.8.7']]);
        ($this->send)(($this->account)())->assertForbidden();
        config(['kcb.allowed_ips' => ['127.0.0.1']]);
        ($this->send)(($this->account)())->assertOk();
    });

    it('needs no CSRF token and starts no session', function () {
        expect(app('router')->gatherRouteMiddleware(app('router')->getRoutes()->getByName('kcb.ipn')))->toBe(['Illuminate\Routing\Middleware\ThrottleRequests:webhook-kcb']);
    });
});

describe('recording', function () {
    it('records an account payment for its customer and answers in KCB\'s form', function () {
        $answer = ($this->send)(($this->account)())->assertOk();
        $row = MpesaTransaction::query()->sole();
        $payment = Payment::query()->sole();

        expect($answer->json())->toBe(['transactionID' => (string) $row->id, 'statusCode' => '0', 'statusMessage' => 'Notification received'])
            ->and($row->only(['source', 'trans_id', 'bank_reference', 'status', 'customer_id', 'paybill']))->toBe(['source' => 'KCB', 'trans_id' => 'FT26324ABCDE', 'bank_reference' => 'FT26324ABCDE', 'status' => 'RECORDED', 'customer_id' => $this->alice->id, 'paybill' => '522533'])
            ->and($row->raw)->not->toHaveKey('balance')
            ->and($payment->only(['customer_id', 'amount', 'method', 'transaction_reference']))->toBe(['customer_id' => $this->alice->id, 'amount' => '800.00', 'method' => 'MPESA', 'transaction_reference' => 'FT26324ABCDE'])
            ->and($payment->paid_at->timezone('Africa/Nairobi')->format('Y-m-d H:i'))->toBe('2026-11-20 08:15')
            ->and($payment->notes)->toContain('payment reported by KCB')
            ->and(Bill::query()->where('connection_id', $this->alice->connections()->value('id'))->sole()->paymentAllocations()->sum('amount'))->toEqual(800);
    });

    it('records a till payment under its M-Pesa code and answers in that form', function () {
        ($this->send)(($this->till)())->assertOk()->assertJson(['header' => ['messageID' => 'm-1', 'originatorConversationID' => 'c-1', 'statusCode' => '0'], 'responsePayload' => ['transactionInfo' => []]]);

        expect(MpesaTransaction::query()->sole()->only(['trans_id', 'bank_reference', 'status', 'customer_id']))->toBe(['trans_id' => 'UKK1AB2CD3', 'bank_reference' => null, 'status' => 'RECORDED', 'customer_id' => $this->alice->id])
            ->and(Payment::query()->sole()->transaction_reference)->toBe('UKK1AB2CD3');
    });

    it('records once however often KCB sends it', function () {
        foreach ([($this->account)(), ($this->account)(), ($this->account)(['timestamp' => 'unreadable'])] as $payload) {
            ($this->send)($payload)->assertOk();
        }
        $this->travel(10)->days();
        ($this->send)(($this->account)(['timestamp' => '']))->assertOk();
        ($this->send)(($this->till)())->assertOk();

        expect(MpesaTransaction::query()->where('trans_id', 'FT26324ABCDE')->count())->toBe(1)->and(Payment::query()->where('transaction_reference', 'FT26324ABCDE')->count())->toBe(1);
    });

    it('waits for an administrator when automatic recording is off, then records from the page', function () {
        config(['mpesa.c2b.auto_record' => false]);
        ($this->send)(($this->account)())->assertOk();
        expect(MpesaTransaction::query()->sole()->status)->toBe('MATCHED')->and(Payment::query()->count())->toBe(0);

        $this->actingAs($this->admin);
        Livewire::test('admin.payments.mpesa')->assertSee('KCB sends each payment here as it happens')->assertSee('FT26324ABCDE')->call('recordMatched');
        expect(MpesaTransaction::query()->sole()->status)->toBe('RECORDED')->and(($this->paid)())->toBe('800.00');
    });

    it('holds a payment no customer matches, one to another till, and one with another amount', function () {
        ($this->send)(($this->account)(['transactionReference' => 'FT1', 'customerReference' => '8104670']))->assertStatus(422);
        ($this->send)(($this->account)(['transactionReference' => 'FT26324AAAAA', 'customerReference' => '8104670', 'customerMobileNumber' => '254799999999', 'customerName' => 'NOBODY']))->assertOk();
        ($this->send)(($this->account)(['transactionReference' => 'FT26324BBBBB', 'tillNumber' => '5550000', 'creditAccountIdentifier' => '5550000', 'transactionAmount' => '70']))->assertOk();
        ($this->send)(($this->account)())->assertOk();
        ($this->send)(($this->account)(['transactionAmount' => '900']))->assertOk();

        $rows = MpesaTransaction::query()->get()->keyBy('trans_id');
        expect($rows['FT26324AAAAA']->status)->toBe('NEEDS_REVIEW')
            ->and($rows['FT26324BBBBB']->only(['status', 'customer_id', 'paybill']))->toBe(['status' => 'NEEDS_REVIEW', 'customer_id' => null, 'paybill' => null])
            ->and($rows['FT26324BBBBB']->note)->toContain('5550000')
            ->and($rows['FT26324ABCDE']->status)->toBe('NEEDS_REVIEW')->and($rows['FT26324ABCDE']->note)->toContain('900.00')
            ->and(($this->paid)())->toBe('800.00');
    });

    it('refuses what is not a payment and tells the maintainer, without the payer\'s details', function (array $change) {
        ($this->send)(($this->account)($change))->assertStatus(422)->assertJson(['statusCode' => '1']);
        expect(MpesaTransaction::query()->count())->toBe(0)
            ->and(ErrorReport::query()->sole()->message)->toContain('could not read')->not->toContain('ALICE')->not->toContain('254712345678');
    })->with([[['transactionAmount' => '0']], [['transactionAmount' => '-5']], [['transactionAmount' => '1e3']], [['transactionAmount' => '99999999999']], [['currency' => 'USD']], [['transactionReference' => ['x']]], [['transactionReference' => '']]]);

    it('refuses a signed body that is not a payment at all', function (string $body) {
        ($this->send)($body)->assertStatus(422);
        expect(MpesaTransaction::query()->count())->toBe(0);
    })->with(['', '[]', '"text"', '{"requestPayload":[]}', '{"requestPayload":{"additionalData":"x","primaryData":3}}', '{bad']);
});

describe('one payment, two names', function () {
    beforeEach(fn () => $this->line = fn (string $code, string $bank, string $amount = '800.00', string $phone = '2547****678', string $who = 'ALICE W Acc. CUS-0001', string $day = '20/11/2026 08:15:00'): string => "{$day},20/11/2026,MPS {$phone} {$code} {$who},{$bank},,{$amount},1.00");

    it('knows a payment on the statement by the bank\'s reference', function () {
        ($this->send)(($this->account)());
        $import = $this->mpesa->stageStatement(($this->statement)([($this->line)('UKK1AB2CD3', 'FT26324ABCDE')]), $this->admin);

        expect($import->transactions()->count())->toBe(0)->and($import->summary['seen_before'])->toBe(1)
            ->and(MpesaTransaction::query()->sole()->only(['trans_id', 'statement_code', 'status']))->toBe(['trans_id' => 'FT26324ABCDE', 'statement_code' => 'UKK1AB2CD3', 'status' => 'RECORDED'])
            ->and(MpesaPayments::liveTotal('UKK1AB2CD3'))->toBe('800.00');
        // The customer brings the message later: refused, whoever ticks what.
        expect(fn () => app(PaymentService::class)->recordAndAllocate($this->alice, null, '800.00', 'MPESA', now(), $this->admin, 'UKK1AB2CD3', allowRepeatedReference: true))
            ->toThrow(ValidationException::class, 'KCB already reported this payment');
        // And the statement again changes nothing.
        $this->mpesa->stageStatement(($this->statement)([($this->line)('UKK1AB2CD3', 'FT26324ABCDE')]), $this->admin);
        expect(MpesaTransaction::query()->count())->toBe(1)->and(($this->paid)())->toBe('800.00');
    });

    it('knows a payment the statement showed first', function () {
        $import = $this->mpesa->stageStatement(($this->statement)([($this->line)('UKK1AB2CD3', 'FT26324ABCDE')]), $this->admin);
        $this->mpesa->recordImport($import, $this->admin);
        ($this->send)(($this->account)())->assertOk();
        ($this->send)(($this->till)())->assertOk();

        expect(MpesaTransaction::query()->sole()->source)->toBe('STATEMENT')->and(($this->paid)())->toBe('800.00');
    });

    it('holds the second when only the amount and the day tell, in either order', function () {
        ($this->send)(($this->account)());
        $import = $this->mpesa->stageStatement(($this->statement)([($this->line)('UKK1AB2CD3', ''), ($this->line)('UKK1AB2CD4', '', '800.00', '2547****111', 'BOB K Acc. CUS-0002')]), $this->admin);
        $rows = $import->transactions()->get()->keyBy('trans_id');
        expect($rows['UKK1AB2CD3']->status)->toBe('NEEDS_REVIEW')->and($rows['UKK1AB2CD3']->note)->toContain('may be the same money as FT26324ABCDE')
            // Another phone number: another payer.
            ->and($rows['UKK1AB2CD4']->status)->toBe('MATCHED');

        ($this->send)(($this->account)(['transactionReference' => 'FT26324BOBBB', 'customerReference' => '8104670#CUS0002', 'customerMobileNumber' => '254722000111']));
        expect(MpesaTransaction::query()->where('trans_id', 'FT26324BOBBB')->sole()->status)->toBe('NEEDS_REVIEW')->and(($this->paid)())->toBe('800.00');
    });

    it('takes both of KCB\'s notifications for one payment as one, and two real payments as two', function () {
        ($this->send)(($this->till)());
        ($this->send)(($this->account)(['narration' => 'MPESA UKK1AB2CD3 254712345678']));
        expect(MpesaTransaction::query()->sole()->bank_reference)->toBe('FT26324ABCDE');
        // Without the code: held, not recorded.
        ($this->send)(($this->account)(['transactionReference' => 'FT26324CCCCC']));
        expect(MpesaTransaction::query()->where('trans_id', 'FT26324CCCCC')->sole()->status)->toBe('NEEDS_REVIEW')->and(($this->paid)())->toBe('800.00');
        // Two references of KCB's own are two payments.
        ($this->send)(($this->account)(['transactionReference' => 'FT26324DDDDD', 'transactionAmount' => '50']));
        ($this->send)(($this->account)(['transactionReference' => 'FT26324EEEEE', 'transactionAmount' => '50']));
        expect(($this->paid)())->toBe('900.00');
    });

    it('never takes what a customer types every month for an M-Pesa code', function () {
        $typed = fn (string $reference, string $narration, string $account) => ($this->send)(($this->account)(['transactionReference' => $reference, 'narration' => $narration, 'customerReference' => $account]))->assertOk();
        // Typed as the account and repeated in the narration, then only in the narration.
        $typed('FT26324AAAA1', 'Water HOUSENO12A', 'HOUSENO12A');
        expect(MpesaTransaction::query()->sole()->trans_id)->toBe('FT26324AAAA1');
        $typed('FT26324AAAA0', 'Water PLOTNO44BX ACC8104670', '8104670#CUS0001');
        expect(MpesaTransaction::query()->latest('id')->first()->trans_id)->toBe('FT26324AAAA0');
        // Even one with this month's letters.
        $typed('FT26324AAAA2', 'Water UKPLOT44BX', '8104670#CUS0001');
        $typed('FT26324AAAA3', 'Water UKPLOT44BX', '8104670#CUS0001');
        // Four payments, none lost: the look-alike second time round keeps KCB's reference.
        expect(MpesaTransaction::query()->count())->toBe(4)->and(MpesaTransaction::query()->pluck('trans_id')->all())->toContain('FT26324AAAA3');
        // The statement then shows the first of them by its real code: held, not paid again.
        $import = $this->mpesa->stageStatement(($this->statement)([($this->line)('UKK1AB2CD3', 'FT26324AAAA2')]), $this->admin);
        expect($import->transactions()->sole()->status)->toBe('NEEDS_REVIEW');
    });

    it('settles or questions what was already typed in by hand', function () {
        $type = fn (Customer $customer, string $code, string $method = 'MPESA') => app(PaymentService::class)->recordAndAllocate($customer, null, '800.00', $method, now()->subMinutes(30), $this->admin, $code);
        $type($this->alice, 'UKK1AB2CD3');
        // No code to tell: held.
        ($this->send)(($this->account)());
        $row = MpesaTransaction::query()->sole();
        expect($row->status)->toBe('NEEDS_REVIEW')->and($row->note)->toContain('already recorded by hand');
        // The statement gives the code: settled, nothing recorded twice.
        $this->mpesa->stageStatement(($this->statement)([($this->line)('UKK1AB2CD3', 'FT26324ABCDE')]), $this->admin);
        expect($row->fresh()->status)->toBe('ALREADY_RECORDED')->and(($this->paid)())->toBe('800.00');
        // That entry is reversed: the money is offered again, not lost.
        app(PaymentReversalService::class)->reverse(Payment::query()->sole(), $this->admin, 'Wrong customer');
        expect($row->fresh()->status)->toBe('NEEDS_REVIEW');
        $this->mpesa->assign($row->fresh(), $this->bob, $this->admin);
        expect($row->fresh()->status)->toBe('RECORDED')->and(($this->paid)())->toBe('800.00');

        // Typed as a bank payment under KCB's reference.
        $type($this->bob, 'FT26324ZZZZZ', 'BANK');
        ($this->send)(($this->account)(['transactionReference' => 'FT26324ZZZZZ', 'narration' => 'UKK9AB2CD9']));
        expect(MpesaTransaction::query()->where('trans_id', 'UKK9AB2CD9')->sole()->status)->toBe('NEEDS_REVIEW')->and(($this->paid)())->toBe('1600.00');
    });

    it('questions a payment recorded by KCB and typed in again before the statement gave its code', function () {
        ($this->send)(($this->account)());
        app(PaymentService::class)->recordAndAllocate($this->bob, null, '800.00', 'MPESA', now(), $this->admin, 'UKK1AB2CD3');
        $this->mpesa->stageStatement(($this->statement)([($this->line)('UKK1AB2CD3', 'FT26324ABCDE')]), $this->admin);
        $row = MpesaTransaction::query()->sole();
        expect($row->status)->toBe('NEEDS_REVIEW')->and($row->note)->toContain('The money came in once');

        app(PaymentReversalService::class)->reverse(Payment::query()->where('transaction_reference', 'UKK1AB2CD3')->sole(), $this->admin, 'Entered twice');
        $this->mpesa->keepAsRecorded($row->fresh(), $this->admin);
        expect($row->fresh()->status)->toBe('RECORDED')->and(($this->paid)())->toBe('800.00');
    });

    it('warns at the desk about a payment KCB already reported, and lets a real second one through', function () {
        ($this->send)(($this->account)());
        $this->actingAs($this->admin);
        $form = Livewire::test('admin.payments.record-payment')->set('selectedCustomerId', $this->alice->id)->set('method', 'MPESA')->set('amount', '800')->set('transactionReference', 'UKK1AB2CD3')
            ->assertSee('most likely this same money')->assertSee('This is another payment')->call('review')->assertHasErrors('transactionReference');
        expect(fn () => app(PaymentService::class)->recordAndAllocate($this->alice, null, '800.00', 'MPESA', now(), $this->admin, 'UKK1AB2CD3'))->toThrow(ValidationException::class, 'most likely this same money');
        $form->set('differentPayment', true)->call('review')->assertHasNoErrors('transactionReference');
        // Another amount, or another customer, is not questioned.
        app(PaymentService::class)->recordAndAllocate($this->alice, null, '300.00', 'MPESA', now(), $this->admin, 'UKK1AB2CD5');
        app(PaymentService::class)->recordAndAllocate($this->bob, null, '800.00', 'MPESA', now(), $this->admin, 'UKK1AB2CD6');
        expect(($this->paid)())->toBe('1900.00');
    });

    it('asks before the same money is typed in as a bank payment under either name', function () {
        ($this->send)(($this->account)());
        $bank = fn (string $reference) => app(PaymentService::class)->recordAndAllocate($this->alice, null, '800.00', 'BANK', now(), $this->admin, $reference);
        expect(fn () => $bank('FT26324ABCDE'))->toThrow(ValidationException::class, 'KCB already reported');
        $bank('UKK1AB2CD3'); // not known to be the same yet
        $this->mpesa->stageStatement(($this->statement)([($this->line)('UKK1AB2CD3', 'FT26324ABCDE')]), $this->admin);
        $row = MpesaTransaction::query()->sole();
        expect($row->status)->toBe('NEEDS_REVIEW')->and($row->note)->toContain('also recorded as a bank payment');
        app(PaymentReversalService::class)->reverse(Payment::query()->where('method', 'BANK')->sole(), $this->admin, 'Entered twice');
        expect(fn () => $bank('UKK1AB2CD3'))->toThrow(ValidationException::class, 'KCB already reported');
        $this->mpesa->keepAsRecorded($row->fresh(), $this->admin);
        expect($row->fresh()->status)->toBe('RECORDED')->and(($this->paid)())->toBe('800.00');
    });

    it('asks once before a payment nobody matched goes to a customer who has it by hand', function () {
        $shared = ($this->account)(['customerReference' => '8104670', 'customerMobileNumber' => '254799999999', 'customerName' => 'SHARED PHONE']);
        ($this->send)($shared);
        $row = MpesaTransaction::query()->sole();
        expect($row->customer_id)->toBeNull();
        $type = fn (bool $confirmed) => app(PaymentService::class)->recordAndAllocate($this->alice, null, '800.00', 'MPESA', now(), $this->admin, 'UKK1AB2CD3', allowRepeatedReference: $confirmed);
        expect(fn () => $type(false))->toThrow(ValidationException::class, 'not matched to anyone yet');
        $type(true);
        // The statement, with nothing to link the two, says so on its own row too.
        $import = $this->mpesa->stageStatement(($this->statement)([($this->line)('UKK1AB2CD3', '', '800.00', '2547****999')]), $this->admin);
        expect($import->transactions()->sole()->status)->toBe('NEEDS_REVIEW')->and($import->transactions()->sole()->note)->toContain('keep this as recorded');
        $this->mpesa->keepAsRecorded($import->transactions()->sole(), $this->admin);

        expect(fn () => $this->mpesa->assign($row->fresh(), $this->alice, $this->admin))->toThrow(ValidationException::class, 'already recorded by hand');
        expect(($this->paid)())->toBe('800.00')->and($row->fresh()->status)->toBe('NEEDS_REVIEW');
        // Really another payment: assigning it again goes through.
        $this->mpesa->assign($row->fresh(), $this->alice, $this->admin);
        expect(($this->paid)())->toBe('1600.00');
    });

    it('warns when the customer\'s message is brought days later', function () {
        ($this->send)(($this->account)());
        $this->travel(6)->days();
        expect(app(PaymentService::class)->referenceInUse('MPESA', 'UKK1AB2CD3', $this->alice->id, '800', Carbon::parse('2026-11-20 08:15', 'Africa/Nairobi'))['message'])->toContain('most likely this same money');
    });

    it('holds a late notification whose code is already here on another day', function () {
        $import = $this->mpesa->stageStatement(($this->statement)([($this->line)('UKK1AB2CD3', '')]), $this->admin);
        $this->mpesa->recordImport($import, $this->admin);
        $this->travel(7)->days();
        ($this->send)(($this->account)(['timestamp' => '?', 'narration' => 'UKK1AB2CD3']))->assertOk();
        ($this->send)(($this->account)(['timestamp' => '?', 'narration' => 'UKK1AB2CD3']))->assertOk();
        expect(MpesaTransaction::query()->where('source', 'KCB')->sole()->status)->toBe('NEEDS_REVIEW')->and(($this->paid)())->toBe('800.00');
    });

    it('questions the payment when its reversal was read before its own line', function () {
        ($this->send)(($this->account)());
        $this->mpesa->stageStatement(($this->statement)([($this->line)('UKK9AB2CD9', '', '5.00'), '20/11/2026 08:40:00,20/11/2026,MPESA REVERSAL UKK1AB2CD3,,800.00,,0.00']), $this->admin);
        $lines = [($this->line)('UKK1AB2CD3', 'FT26324ABCDE')];
        $this->mpesa->stageStatement(($this->statement)($lines), $this->admin);
        $row = MpesaTransaction::query()->where('source', 'KCB')->sole();
        expect($row->status)->toBe('NEEDS_REVIEW')->and($row->note)->toContain('M-Pesa reversed UKK1AB2CD3');
        // Checked and kept: the same statement again does not ask again.
        $this->mpesa->keepAsRecorded($row, $this->admin);
        $this->mpesa->stageStatement(($this->statement)($lines), $this->admin);
        expect($row->fresh()->status)->toBe('RECORDED');
    });

    it('never refunds money M-Pesa took back, under whichever name it was recorded', function () {
        app(PaymentService::class)->recordAndAllocate($this->alice, null, '2000.00', 'MPESA', now()->subMinutes(30), $this->admin, 'UKK1AB2CD3');
        ($this->send)(($this->account)(['transactionAmount' => '2000']));
        $this->mpesa->stageStatement(($this->statement)([($this->line)('UKK1AB2CD3', 'FT26324ABCDE', '2000.00'), '20/11/2026 08:40:00,20/11/2026,MPESA REVERSAL UKK1AB2CD3,,2000.00,,0.00']), $this->admin);
        expect(MpesaTransaction::query()->sole()->mpesa_reversed_at)->not->toBeNull();
        expect(fn () => app(AccountSettlementService::class)->refundCredit($this->alice, '500.00', 'BANK', 'REF-1', 'Asked for it', $this->admin))->toThrow(ValidationException::class, 'reversed by M-Pesa');
    });

    it('lets a recorded payment be moved to its real owner', function () {
        ($this->send)(($this->account)());
        $moved = app(PaymentReversalService::class)->transfer(Payment::query()->sole(), $this->bob, $this->admin, 'Wrong account typed');
        expect($moved->customer_id)->toBe($this->bob->id)->and($moved->transaction_reference)->toBe('FT26324ABCDE')->and(($this->paid)())->toBe('800.00');
    });

    it('questions the payment when M-Pesa took the money back', function () {
        ($this->send)(($this->account)());
        $reversal = '20/11/2026 08:40:00,20/11/2026,MPESA REVERSAL UKK1AB2CD3,FT26324RRRRR,800.00,,0.00';
        $import = $this->mpesa->stageStatement(($this->statement)([($this->line)('UKK1AB2CD3', 'FT26324ABCDE'), $reversal]), $this->admin);
        expect($import->summary['reversed_but_recorded'])->toBe(['FT26324ABCDE'])->and(MpesaTransaction::query()->sole()->mpesa_reversed_at)->not->toBeNull();

        // No bank reference to link them: asked, not silent.
        ($this->send)(($this->account)(['transactionReference' => 'FT26324FFFFF', 'transactionAmount' => '70']));
        $this->mpesa->stageStatement(($this->statement)([($this->line)('UKK1AB2CE7', '', '70.00'), '20/11/2026 08:41:00,20/11/2026,MPESA REVERSAL UKK1AB2CE7,,70.00,,0.00']), $this->admin);
        $row = MpesaTransaction::query()->where('trans_id', 'FT26324FFFFF')->sole();
        expect($row->status)->toBe('NEEDS_REVIEW')->and($row->note)->toContain('M-Pesa reversed UKK1AB2CE7');
    });

    it('agrees with the statement check, before and after the statement is read', function () {
        ($this->send)(($this->account)());
        ($this->send)(($this->account)(['transactionReference' => 'FT26324NOTON', 'transactionAmount' => '60']));
        $lines = [($this->line)('UKK1AB2CD3', 'FT26324ABCDE'), ($this->line)('UKK1AB2CD8', 'FT26324OTHER', '45.00')];
        foreach ([1, 2] as $time) {
            $report = app(StatementReconciliation::class)->reconcile(($this->statement)($lines), $this->admin);
            expect(array_column($report['not_on_statement'], 'reference'))->toBe(['FT26324NOTON'])->and(array_column($report['not_recorded'], 'receipt'))->toBe(['UKK1AB2CD8'])
                ->and($report['amounts_differ'])->toBe([])->and($report['recorded_total'])->toBe('860.00');
            $time === 1 && $this->mpesa->stageStatement(($this->statement)($lines), $this->admin);
        }
        expect(Payment::query()->where('transaction_reference', 'FT26324ABCDE')->count())->toBe(1);
    });
});

it('reads KCB\'s times in every form it uses', function (string $given, ?string $read) {
    expect(KcbNotification::read(($this->account)(['timestamp' => $given]))->paidAt?->format('Y-m-d H:i:s'))->toBe($read);
})->with([
    ['20261120081500', '2026-11-20 08:15:00'], ['202611200815', '2026-11-20 08:15:00'], ['2026-11-20 08:15:00', '2026-11-20 08:15:00'], ['Fri Nov 20 08:15:30 EAT 2026', '2026-11-20 08:15:30'],
    ['2026112008150', null], ['20261320081500', null], ['20271120081500', null], ['', null],
]);

it('says what is ready and what is missing', function () {
    $this->artisan('kcb:check')->expectsOutputToContain('/kcb/ipn/'.$this->token)->expectsOutputToContain('Ready')->assertSuccessful();
    config(['kcb.accounts' => []]);
    $this->artisan('kcb:check')->expectsOutputToContain('KCB_ACCOUNTS')->assertFailed();
});

it('works beside Safaricom\'s own notifications', function () {
    config(['mpesa.c2b.enabled' => true, 'mpesa.c2b.callback_token' => str_repeat('d', 40), 'mpesa.c2b.allowed_ips' => ['127.0.0.1'], 'mpesa.shortcode' => '123456', 'billing.business.mpesa_own_paybill' => '123456']);
    ($this->send)(($this->account)())->assertOk();
    $this->postJson('/mpesa/c2b/'.str_repeat('d', 40).'/confirmation', ['TransID' => 'UKK5AB2CD5', 'TransAmount' => '800.00', 'TransTime' => '20261120081700', 'BusinessShortCode' => '123456',
        'BillRefNumber' => 'CUS0001', 'MSISDN' => '254712345678', 'FirstName' => 'ALICE'])->assertOk();
    // Two Paybills, two payments.
    expect(($this->paid)())->toBe('1600.00')->and(MpesaTransaction::query()->pluck('paybill', 'source')->all())->toEqual(['KCB' => '522533', 'C2B' => '123456']);
    $this->actingAs($this->admin);
    Livewire::test('admin.payments.mpesa')->assertSee('Safaricom and KCB send each payment here');
});
