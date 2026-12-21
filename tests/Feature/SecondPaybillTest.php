<?php

use App\Models\Customer;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\User;
use App\Mpesa\MpesaPayments;
use App\Mpesa\Paybills;
use App\Mpesa\StatementReconciliation;
use App\Services\PaymentService;
use App\Support\PaymentInstructions;
use App\Support\Settings;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

// Customers offered two Paybills: KCB's, as now, and Belbur's own beside it (App\Mpesa\Paybills).

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['sms.send.payment_received' => false, 'billing.business.mpesa_paybill' => '522533', 'billing.business.mpesa_account' => '8104670',
        'billing.business.mpesa_account_reference' => true, 'billing.business.mpesa_own_paybill' => '600123', 'billing.business.mpesa_own_first' => false,
        'mpesa.c2b.auto_record' => true, 'mpesa.c2b.allowed_ips' => ['196.201.214.200'], 'mpesa.shortcode' => '600123', 'mpesa.stk.shortcode' => '600123']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->customer = Customer::create(['customer_number' => '10427', 'name' => 'Two Ways', 'status' => 'ACTIVE', 'phone' => '0712345678']);
    $this->pay = fn (string $amount, string $code, string $at) => app(PaymentService::class)
        ->recordAndAllocate($this->customer, null, $amount, 'MPESA', Carbon::parse($at, 'Africa/Nairobi'), $this->admin, $code);
    $this->notify = fn (string $code, string $amount, string $time = '20261103090000', array $more = []) => app(MpesaPayments::class)->receiveNotification($more + [
        'TransID' => $code, 'TransAmount' => $amount, 'TransTime' => $time, 'BusinessShortCode' => '600123', 'BillRefNumber' => '10427', 'MSISDN' => '254712345678', 'FirstName' => 'TWO']);
    $this->statement = function (array $rows): UploadedFile {
        $csv = "Receipt No.,Completion Time,Details,Transaction Status,Paid In,Withdrawn,Other Party Info,A/C No.\n".implode("\n", $rows)."\n";

        return UploadedFile::fake()->createWithContent('statement.csv', $csv);
    };
    $this->line = fn (string $code, string $day, string $amount) => $code.','.$day.'-11-2026 09:00:00,Pay Bill Online,Completed,'.$amount.',,2547****678 - TWO,8104670#10427';
});

it('says one way to pay until a second Paybill is entered', function () {
    config(['billing.business.mpesa_own_paybill' => '']);
    expect(Paybills::two())->toBeFalse()
        ->and(PaymentInstructions::ways($this->customer))->toBe([['paybill' => '522533', 'account' => '8104670#10427', 'recommended' => false]])
        ->and(PaymentInstructions::text($this->customer))->toBe('Paybill 522533, Account 8104670#10427');
    // The same number typed in both settings is one Paybill, not two.
    config(['billing.business.mpesa_own_paybill' => '522533']);
    expect(Paybills::two())->toBeFalse()->and(PaymentInstructions::ways($this->customer))->toHaveCount(1);
    $this->actingAs($this->admin);
    foreach (['admin.payments.mpesa', 'admin.payments.reconcile'] as $page) {
        Livewire::test($page)->assertOk()->assertDontSee('Which Paybill is this statement for?')->assertDontSee('Recorded by Paybill');
    }
});

it('offers both, each with its own account number, and names one in texts', function () {
    expect(PaymentInstructions::ways($this->customer))->toBe([
        ['paybill' => '522533', 'account' => '8104670#10427', 'recommended' => false],
        ['paybill' => '600123', 'account' => '10427', 'recommended' => false],
    ])->and(PaymentInstructions::text($this->customer))->toBe('Paybill 522533, Account 8104670#10427');

    config(['billing.business.mpesa_own_first' => true]);
    expect(PaymentInstructions::ways($this->customer)[0])->toBe(['paybill' => '600123', 'account' => '10427', 'recommended' => true])
        // The Paybill and the account number always go together: KCB's account on Belbur's Paybill would name nobody.
        ->and(PaymentInstructions::paybill().' '.PaymentInstructions::account($this->customer))->toBe('600123 10427')
        ->and(PaymentInstructions::text($this->customer))->toBe('Paybill 600123, Account 10427');

    // Only Belbur's own entered.
    config(['billing.business.mpesa_paybill' => '', 'billing.business.mpesa_own_first' => false]);
    expect(PaymentInstructions::text($this->customer))->toBe('Paybill 600123, Account 10427')->and(Paybills::two())->toBeFalse();
});

it('is set on the settings page, and shown on the customer\'s page', function () {
    expect(Settings::save(['billing.business.mpesa_own_paybill' => '600999', 'billing.business.mpesa_own_first' => true], $this->admin))
        ->toBe(['billing.business.mpesa_own_paybill', 'billing.business.mpesa_own_first'])
        ->and(fn () => Settings::save(['billing.business.mpesa_own_paybill' => '12'], $this->admin))->toThrow(ValidationException::class);
    $this->actingAs($this->admin)->get(route('admin.billing.accounts.show', $this->customer))->assertOk()
        ->assertSee('Paybill 600999, Account 10427')->assertSee('Paybill 522533, Account 8104670#10427');
});

it('remembers the Paybill of a notification and records it, once', function () {
    $row = ($this->notify)('QK00000001', '500.00');
    expect($row->paybill)->toBe('600123')->and($row->status)->toBe('RECORDED');
    // The number Safaricom sends is the one kept; without a usable one, the Paybill linked to Safaricom.
    expect(($this->notify)('QK00000002', '10.00', more: ['BusinessShortCode' => '700700'])->paybill)->toBe('700700')
        ->and(($this->notify)('QK00000003', '10.00', more: ['BusinessShortCode' => ['x']])->paybill)->toBe('600123');
    ($this->notify)('QK00000001', '500.00');
    expect(Payment::query()->where('transaction_reference', 'QK00000001')->count())->toBe(1);
    // A prompt's payment too.
    $prompt = app(MpesaPayments::class)->receivePromptPayment('QK00000004', '20.00', CarbonImmutable::parse('2026-11-03 09:00'), '10427', null, [], true);
    expect($prompt->paybill)->toBe('600123');
});

it('asks which Paybill a statement is for, and refuses the wrong one', function () {
    ($this->notify)('QK00000001', '500.00');
    $file = fn () => ($this->statement)([($this->line)('QK00000001', '03', '500.00'), ($this->line)('QK00000005', '04', '80.00')]);
    foreach (['', '999999', '522533'] as $wrong) { // not chosen, not one of the two, and KCB's for Safaricom's own receipt
        expect(fn () => app(MpesaPayments::class)->stageStatement($file(), $this->admin, $wrong))->toThrow(ValidationException::class)
            ->and(fn () => app(StatementReconciliation::class)->reconcile($file(), $this->admin, $wrong))->toThrow(ValidationException::class)
            ->and(fn () => app(StatementReconciliation::class)->reconcilePair($file(), $file(), $this->admin, $wrong))->toThrow(ValidationException::class);
    }
    expect(MpesaTransaction::query()->count())->toBe(1); // a refused statement files nothing

    $this->actingAs($this->admin);
    Livewire::test('admin.payments.mpesa')->assertSee('Which Paybill is this statement for?')->set('statement', $file())->call('readStatement')->assertHasErrors('paybill')
        ->set('paybill', '522533')->call('readStatement')->assertHasErrors('paybill')->assertSee('receipt QK00000001 on it was paid to Paybill 600123')
        ->set('paybill', '600123')->call('readStatement')->assertHasNoErrors();
    expect(MpesaTransaction::query()->where('trans_id', 'QK00000005')->value('paybill'))->toBe('600123');
});

it('lets a statement read under the wrong Paybill be read again under the right one', function () {
    $file = fn () => ($this->statement)([($this->line)('QK00000005', '04', '80.00')]);
    app(MpesaPayments::class)->stageStatement($file(), $this->admin, '600123');
    app(MpesaPayments::class)->stageStatement($file(), $this->admin, '522533');
    expect(MpesaTransaction::query()->sole()->paybill)->toBe('522533');
    // What Safaricom itself reported wins over a statement read earlier.
    ($this->notify)('QK00000005', '80.00');
    expect(MpesaTransaction::query()->sole()->paybill)->toBe('600123');
});

it('fills in the Paybill of a payment from before there were two', function () {
    MpesaTransaction::query()->create(['trans_id' => 'QK00000005', 'source' => 'C2B', 'amount' => '80.00', 'paid_at' => '2026-11-04 06:00:00+00', 'status' => 'NEEDS_REVIEW']);
    app(MpesaPayments::class)->stageStatement(($this->statement)([($this->line)('QK00000005', '04', '80.00')]), $this->admin, '522533');
    expect(MpesaTransaction::query()->sole()->paybill)->toBe('522533');
});

it('does not report the other Paybill\'s payments as missing from a statement', function () {
    ($this->notify)('QK00000001', '500.00');                    // Belbur's own Paybill
    ($this->pay)('300.00', 'QK00000002', '2026-11-03 09:00');   // KCB's, on its statement
    ($this->pay)('70.00', 'QK0000000Z', '2026-11-03 10:00');    // typed by hand, on no statement: must still be reported
    $check = fn (string $paybill, array $rows) => app(StatementReconciliation::class)->reconcile(($this->statement)($rows), $this->admin, $paybill);

    $kcb = $check('522533', [($this->line)('QK00000002', '03', '300.00')]);
    expect(array_column($kcb['not_on_statement'], 'reference'))->toBe(['QK0000000Z'])
        ->and($kcb['recorded_total'])->toBe('370.00')->and($kcb['recorded_count'])->toBe(2)
        ->and($kcb['other_paybills'])->toBe([['paybill' => '600123', 'count' => 1, 'total' => '500.00']]);

    // KCB's payment was typed by hand: its Paybill is not known until KCB's statement is read, so it is listed, not hidden.
    $rows = [($this->line)('QK00000001', '03', '500.00')];
    expect(array_column($check('600123', $rows)['not_on_statement'], 'reference'))->toEqualCanonicalizing(['QK00000002', 'QK0000000Z']);
    app(MpesaPayments::class)->stageStatement(($this->statement)([($this->line)('QK00000002', '03', '300.00')]), $this->admin, '522533');
    $own = $check('600123', $rows);
    expect(array_column($own['not_on_statement'], 'reference'))->toBe(['QK0000000Z'])
        ->and($own['other_paybills'])->toBe([['paybill' => '522533', 'count' => 1, 'total' => '300.00']]);

    Livewire::actingAs($this->admin)->test('admin.payments.reconcile')->set('paybill', '522533')
        ->set('statement', ($this->statement)([($this->line)('QK00000002', '03', '300.00')]))->call('check')->assertHasNoErrors()
        ->assertSee('Left out: 1 payment')->assertSee('paid to Paybill 600123')->assertSee('They may also have been paid to the other Paybill')
        // A statement refused afterwards does not leave these figures on screen.
        ->set('statement', ($this->statement)([($this->line)('QK00000001', '03', '500.00')]))->call('check')->assertHasErrors('paybill')->assertDontSee('Left out');
});

it('still reports a payment the statement names, whatever Paybill it was filed under', function () {
    ($this->pay)('300.00', 'QK00000002', '2026-11-03 09:00');
    app(MpesaPayments::class)->stageStatement(($this->statement)([($this->line)('QK00000002', '03', '300.00')]), $this->admin, '600123'); // wrong choice
    $report = app(StatementReconciliation::class)->reconcile(($this->statement)([($this->line)('QK00000002', '03', '250.00')]), $this->admin, '522533');
    expect($report['amounts_differ'])->toHaveCount(1)->and($report['recorded_total'])->toBe('300.00')->and($report['other_paybills'])->toBe([]);
});

it('gives the same report from the Rust tool, with the other Paybill left out', function () {
    $binary = getenv('MPESA_RECONCILER_BINARY');
    if (! $binary || ! is_executable($binary)) {
        $this->markTestSkipped('Set MPESA_RECONCILER_BINARY to the built statement-reconciler.');
    }
    ($this->notify)('QK00000001', '500.00');
    ($this->pay)('300.00', 'QK00000002', '2026-11-03 09:00');
    ($this->pay)('70.00', 'QK0000000Z', '2026-11-03 10:00');
    config(['mpesa.statement.reconciler_binary' => $binary]);
    $reports = [];
    foreach (['php', 'rust'] as $mode) {
        config(['mpesa.statement.reconciliation' => $mode]);
        $file = fn () => ($this->statement)([($this->line)('QK00000002', '03', '300.00')]);
        $reports[$mode] = [app(StatementReconciliation::class)->reconcile($file(), $this->admin, '522533'),
            app(StatementReconciliation::class)->reconcilePair($file(), $file(), $this->admin, '522533')];
    }
    expect($reports['rust'])->toEqual($reports['php'])->and($reports['rust'][0]['other_paybills'])->toHaveCount(1);
});

it('shows how much came through each Paybill, and from how many customers', function () {
    ($this->notify)('QK00000001', '500.00');
    ($this->notify)('QK00000002', '250.00');
    ($this->notify)('QK00000003', '99.00', '20260901090000'); // long ago
    $unmatched = ($this->notify)('QK00000004', '40.00', more: ['BillRefNumber' => 'nobody', 'MSISDN' => '254799999999', 'FirstName' => 'X']);
    expect(Paybills::received(now()->subDays(30)))->toBe([
        '522533' => ['payments' => 0, 'total' => '0.00', 'customers' => 0],
        '600123' => ['payments' => 2, 'total' => '750.00', 'customers' => 1],
    ])->and($unmatched->status)->toBe('NEEDS_REVIEW');
    Livewire::actingAs($this->admin)->test('admin.payments.mpesa')->assertSee('Recorded by Paybill, last 30 days')
        ->assertSee('Paybill 600123 (Belbur\'s own)')->assertSee('2 payments from 1 customer')->assertSee('· Paybill 600123');
});
