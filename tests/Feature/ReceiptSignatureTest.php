<?php

use App\Models\Customer;
use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentReversalService;
use App\Services\PaymentService;
use App\Support\ReceiptSignature;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * Receipts anyone can check: a QR code on each receipt with an Ed25519 signature (libsodium) over its facts, and
 * the public /verify page that checks it in the browser (receipt-verify as WebAssembly; tests/Browser/
 * receipt-verify.spec.js runs the real page script on codes signed here). With RECEIPT_VERIFY_BINARY set to a
 * built receipt-verify, the command-line checker is tried on receipts signed here too.
 */

const FIXTURE = __DIR__.'/../Fixtures/receipt-signatures.json';

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-03 10:00:00', 'Africa/Nairobi'));
    $this->fixture = json_decode((string) file_get_contents(FIXTURE), true, flags: JSON_THROW_ON_ERROR);
    // The published TEST key from the fixture: never a real one.
    config([
        'billing.receipt_signing.key' => $this->fixture['test_seed_base64'],
        'billing.receipt_signing.retired_public_keys' => '',
        'app.url' => 'https://belbur-aqua.example',
        'sms.send.payment_received' => false,
    ]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true, 'name' => 'Cashier One']);
    $this->customer = Customer::create(['customer_number' => '10234', 'name' => 'Amina Wanjiku', 'phone' => '0712345678', 'status' => 'ACTIVE']);
    $this->pay = fn (string $amount = '1500.00', string $method = 'CASH') => app(PaymentService::class)
        ->recordAndAllocate($this->customer, null, $amount, $method, now(), $this->admin, $method === 'MPESA' ? 'QX'.random_int(10000000, 99999999) : null);
    // What the browser and receipt-verify do: split the link and check the signature over DOMAIN + payload.
    $this->verifies = function (string $link, string $publicKey): bool {
        $all = substr($link, strpos($link, '#') + 1);
        $payload = substr($all, 0, (int) strrpos($all, '~'));
        $signature = substr($all, (int) strrpos($all, '~') + 1);
        $decode = fn (string $b) => (string) base64_decode(strtr($b, '-_', '+/'), true);

        return strlen($decode($signature)) === 64
            && sodium_crypto_sign_verify_detached($decode($signature), ReceiptSignature::DOMAIN.$payload, $decode($publicKey));
    };
});

it('signs exactly the codes in the fixture the Rust checker and the browser test are given', function () {
    // Ed25519 is deterministic: if this fails, the payload format changed; re-run tools/receipt-verify/export-fixtures.php
    // and copy the file to belbur-aqua-rust (crates/receipt-verify/tests/fixtures/php-signed.json).
    $seed = base64_decode($this->fixture['test_seed_base64'], true);
    expect(ReceiptSignature::publicKey())->toBe($this->fixture['public_key']);
    foreach ($this->fixture['receipts'] as $receipt) {
        $f = $receipt['facts'];
        $payload = ReceiptSignature::payloadFor($f['receipt'], $f['amount'], $f['paid_on'], $f['customer'], $f['method'], ReceiptSignature::keyId($this->fixture['public_key']));
        expect($payload)->toBe($receipt['payload'])
            ->and(ReceiptSignature::sign($payload, $seed))->toBe($receipt['signature'])
            ->and(($this->verifies)($receipt['link'], $this->fixture['public_key']))->toBeTrue();
    }
});

it('prints a QR code on both receipt sizes, for a link whose signature checks and that holds no name or phone', function () {
    $payment = ($this->pay)('1500.00', 'CASH');
    $link = ReceiptSignature::link($payment);

    expect($link)->toBe('https://belbur-aqua.example/verify#1~'.ReceiptSignature::keyId($this->fixture['public_key'])
        .'~'.$payment->payment_number.'~1500.00~2026-12-03~10234~CASH~'.ReceiptSignature::sign(ReceiptSignature::payload($payment), base64_decode($this->fixture['test_seed_base64'])))
        ->and(($this->verifies)($link, $this->fixture['public_key']))->toBeTrue()
        ->and($link)->not->toContain('Amina')->not->toContain('0712345678');

    foreach (['a4', 'small'] as $size) {
        $this->actingAs($this->admin)->get(route('admin.payments.receipt', [$payment, 'size' => $size]))
            ->assertOk()
            ->assertSee('<svg style="width:100%;height:auto;display:block" role="img" aria-label="QR code to check this receipt"', false)
            ->assertSee('Scan to check this receipt is genuine');
    }
});

it('dates the code by the business day: a payment at 01:00 in Nairobi is that day, not the day before in UTC', function () {
    $this->travelTo(Carbon::parse('2026-12-04 01:00:00', 'Africa/Nairobi'));
    $payment = ($this->pay)('250.50', 'MPESA');

    expect(ReceiptSignature::payload($payment))->toContain('~250.50~2026-12-04~10234~MPESA');
});

it('catches a receipt whose amount, date or number was changed', function () {
    $link = ReceiptSignature::link(($this->pay)('1500.00'));
    foreach ([['~1500.00~', '~7500.00~'], ['~2026-12-03~', '~2026-12-04~'], ['~10234~', '~10235~'], ['~CASH~', '~BANK~']] as [$from, $to]) {
        expect(($this->verifies)(str_replace($from, $to, $link), $this->fixture['public_key']))->toBeFalse();
    }
});

it('prints receipts as before, with no QR code, without a key or with one that is not valid', function (?string $key) {
    config(['billing.receipt_signing.key' => $key]);
    $payment = ($this->pay)();

    expect(ReceiptSignature::enabled())->toBeFalse()->and(ReceiptSignature::link($payment))->toBeNull();
    foreach (['a4', 'small'] as $size) {
        $this->actingAs($this->admin)->get(route('admin.payments.receipt', [$payment, 'size' => $size]))
            ->assertOk()->assertSee($payment->payment_number)->assertDontSee('<svg', false)->assertDontSee('Scan to check');
    }
})->with(['no key' => [null], 'empty' => [''], 'not base64' => ['not a key!'], 'too short' => [base64_encode('short')]]);

it('says in System health which key signs receipts, or why none does', function () {
    $publicKey = $this->fixture['public_key'];
    Livewire::actingAs($this->admin)->test('admin.system.system-health')
        ->assertSee('Receipt checking')->assertSee($publicKey)->assertSee(ReceiptSignature::keyId($publicKey))
        ->assertSee('https://belbur-aqua.example/verify')
        ->assertDontSee($this->fixture['test_seed_base64']);

    config(['billing.receipt_signing.key' => 'not a key!']);
    Livewire::actingAs($this->admin)->test('admin.system.system-health')
        ->assertSee('RECEIPT_SIGNING_KEY is not a key made by php artisan receipts:make-key, so receipts print without a QR code.');

    config(['billing.receipt_signing.key' => null]);
    Livewire::actingAs($this->admin)->test('admin.system.system-health')
        ->assertSee('Receipts print without a QR code: no signing key is set.');
});

it('leaves the QR code off a reversed payment\'s reprint, which says it is no longer valid', function () {
    $payment = ($this->pay)();
    app(PaymentReversalService::class)->reverse($payment, $this->admin, 'Entered twice by mistake');

    $this->actingAs($this->admin)->get(route('admin.payments.receipt', [$payment, 'size' => 'small']))
        ->assertOk()->assertSee('This receipt is no longer valid.')->assertDontSee('<svg', false);
});

it('gives no code for a number the checker cannot read, rather than a code that would fail', function () {
    $kid = ReceiptSignature::keyId($this->fixture['public_key']);
    expect(ReceiptSignature::payloadFor('R 01', '1.00', '2026-12-03', '10234', 'CASH', $kid))->toBeNull()
        ->and(ReceiptSignature::payloadFor('R-01', '1.00', '2026-12-03', '102~34', 'CASH', $kid))->toBeNull()
        ->and(ReceiptSignature::payloadFor('R-01', '1.0', '2026-12-03', '10234', 'CASH', $kid))->toBeNull()
        ->and(ReceiptSignature::payloadFor('R-01', '-1.00', '2026-12-03', '10234', 'CASH', $kid))->toBeNull()
        ->and(ReceiptSignature::payloadFor('R-01', '1.00', '2026-12-03', '10234', 'Cash', $kid))->toBeNull()
        ->and(ReceiptSignature::payloadFor('R-01', '1.00', '2026-12-03', '10234', 'CASH', $kid))->toBe('1~'.$kid.'~R-01~1.00~2026-12-03~10234~CASH');
});

it('serves the verify page to anyone: no login, no session or cookie, no data read, only the public keys', function () {
    $payment = ($this->pay)();
    config(['billing.receipt_signing.retired_public_keys' => 'WGZmZmZmZmZmZmZmZmZmZmZmZmZmZmZmZmZmZmZmZmY, not-a-key, AgAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA']);
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    $response = $this->get('/verify')->assertOk();

    expect($queries)->toBe([])
        ->and($response->headers->getCookies())->toBe([])
        ->and($response->headers->get('Cache-Control'))->toContain('public')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($response->headers->get('Content-Security-Policy'))->toContain("script-src 'self' 'wasm-unsafe-eval'")
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow');
    $response->assertSee('Check a Belbur Aqua Limited receipt')
        ->assertSee($this->fixture['public_key'])
        ->assertSee('WGZmZmZmZmZmZmZmZmZmZmZmZmZmZmZmZmZmZmZmZmY')->assertDontSee('not-a-key')
        // 32 bytes but not a point on the curve: receipt-verify would refuse the whole list over it.
        ->assertDontSee('AgAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA')
        ->assertSee('That the payment still stands.')
        ->assertDontSee($this->fixture['test_seed_base64'])
        ->assertDontSee($payment->payment_number)->assertDontSee('Amina');
});

it('says the check is not set up when there is no key at all', function () {
    config(['billing.receipt_signing.key' => null]);

    $this->get('/verify')->assertOk()->assertSee('Receipt checking is not set up')->assertDontSee('id="receipt-check"', false);
});

it('limits how often one address can load the verify page', function () {
    foreach (range(1, 60) as $n) {
        $this->get('/verify')->assertOk();
    }
    $this->get('/verify')->assertTooManyRequests();
});

it('makes a key and prints the .env lines, keeping the key in use as retired when replacing it', function () {
    $this->artisan('receipts:make-key')
        ->expectsOutputToContain('RECEIPT_SIGNING_KEY=')
        ->expectsOutputToContain('RECEIPT_RETIRED_PUBLIC_KEYS='.$this->fixture['public_key'])
        ->expectsOutputToContain('This replaces the key in use ('.ReceiptSignature::keyId($this->fixture['public_key']).')')
        ->assertExitCode(0);

    $made = ReceiptSignature::makeKey();
    config(['billing.receipt_signing.key' => $made['secret']]);
    expect(ReceiptSignature::enabled())->toBeTrue()->and(ReceiptSignature::publicKey())->toBe($made['public']);

    config(['billing.receipt_signing.key' => null]);
    $this->artisan('receipts:make-key')->doesntExpectOutputToContain('RECEIPT_RETIRED_PUBLIC_KEYS')->assertExitCode(0);
});

it('lets the command-line checker confirm receipts signed here, and catch a changed one', function () {
    $binary = getenv('RECEIPT_VERIFY_BINARY');
    if ($binary === false || ! is_executable($binary)) {
        $this->markTestSkipped('RECEIPT_VERIFY_BINARY is not set to a built receipt-verify.');
    }
    $links = [ReceiptSignature::link(($this->pay)('1500.00', 'CASH')), ReceiptSignature::link(($this->pay)('3728.75', 'MPESA'))];
    $links[] = str_replace('~3728.75~', '~9728.75~', $links[1]);
    $request = json_encode(['format' => 1, 'keys' => ReceiptSignature::acceptedPublicKeys(), 'receipts' => $links]);

    $process = proc_open([$binary, '--json', '-'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], (string) $request);
    fclose($pipes[0]);
    $report = json_decode((string) stream_get_contents($pipes[1]), true);
    $exit = proc_close($process);

    expect($exit)->toBe(1)
        ->and([$report['checked'], $report['genuine']])->toBe([3, 2])
        ->and(array_column($report['results'], 'status'))->toBe(['genuine', 'genuine', 'altered'])
        ->and($report['results'][0]['message'])->toBe('Genuine receipt: KES 1,500.00 paid 3 Dec 2026 (cash), receipt '.Payment::query()->orderBy('id')->first()->payment_number.' for customer 10234.');
});
