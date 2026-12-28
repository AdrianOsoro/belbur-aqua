<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Mpesa\MpesaPayments;
use App\Services\AccountService;
use App\Services\PaymentReversalService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Support\Decimal;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

// Fixes from the launch audit: amounts people type, M-Pesa statements, reversed codes and split receipts.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['sms.send.payment_received' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'Audit', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $this->customer = function (string $number): Customer {
        $customer = Customer::create(['customer_number' => $number, 'name' => 'Payer '.$number, 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['connection_number' => 'CON-'.$number, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
        $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'M-'.$number, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
        app(ReadingService::class)->record($installation, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-25'), '10', $this->admin); // 1,000.00

        return $customer;
    };
    $this->alice = ($this->customer)('CUS-0001');
    $this->bob = ($this->customer)('CUS-0002');
    $this->carol = ($this->customer)('CUS-0003');
    $this->statement = function (array $rows): UploadedFile {
        $lines = ['Receipt No.,Completion Time,Details,Transaction Status,Paid In,Withdrawn,Other Party Info,A/C No.', ...$rows];
        $path = (string) tempnam(sys_get_temp_dir(), 'audit-statement-');
        file_put_contents($path, implode("\n", $lines)."\n");

        return new UploadedFile($path, 'statement.csv', 'text/csv', null, true);
    };
});

it('reads amounts the way people type them, and refuses anything unclear', function (string $typed, ?string $amount) {
    expect(Decimal::fromMoneyInput($typed))->toBe($amount);
})->with([
    ['1000', '1000.00'], ['1,000', '1000.00'], [' 50 ', '50.00'], ['KES 1,000.50', '1000.50'], ['Ksh. 1,000', '1000.00'],
    ['ksh500', '500.00'], ['Sh 20', '20.00'], ['1,000,000.5', '1000000.50'], ['0.01', '0.01'],
    ['1,5', null], ['1e3', null], ['-50', null], ['12.345', null], ['abc', null], ['50abc', null], ['', null], ['1,00', null],
]);

it('records a payment typed as "1,000" instead of crashing, and refuses unclear amounts in words', function () {
    $page = Livewire::test('admin.payments.record-payment')->call('selectCustomer', $this->alice->id)->set('method', 'CASH');

    // Typing must never crash the page (the hidden confirmation used to format the raw text).
    foreach (['1,000', ' 50 ', 'abc', 'KES 50', '1e9', '😀'] as $typed) {
        $page->set('amount', $typed)->assertOk();
    }

    $page->set('amount', 'abc')->call('review')->assertHasErrors(['amount'])->assertNotDispatched('modal-show');
    $page->set('amount', '0.001')->call('review')->assertHasErrors(['amount']);
    $page->set('amount', '99999999999')->call('review')->assertHasErrors(['amount']);
    $page->set('amount', '1,000')->call('review')->assertHasNoErrors()->assertSet('amount', '1000.00')
        ->assertDispatched('modal-show', name: 'confirm-payment')->assertSee('1,000.00');
});

it('refuses a payment dated in the future, on the page and in the service', function () {
    Livewire::test('admin.payments.record-payment')->call('selectCustomer', $this->alice->id)
        ->set('method', 'CASH')->set('amount', '500')->set('paidAt', '2026-11-21T09:00')
        ->call('review')->assertHasErrors(['paidAt']);

    expect(fn () => app(PaymentService::class)->recordAndAllocate($this->alice, null, '500', 'CASH', CarbonImmutable::parse('2026-11-21 08:00', 'Africa/Nairobi'), $this->admin))
        ->toThrow(ValidationException::class, 'future');

    // Later the same Nairobi day is fine, and 50.000 is just 50.00.
    expect(app(PaymentService::class)->recordAndAllocate($this->alice, null, '50.000', 'CASH', CarbonImmutable::parse('2026-11-20 23:30', 'Africa/Nairobi'), $this->admin)->amount)->toBe('50.00');
});

it('lets a reversed M-Pesa code be recorded again, and leaves reversed and moved money out of today\'s totals', function () {
    $payments = app(PaymentService::class);
    $wrong = $payments->recordAndAllocate($this->alice, null, '50.00', 'MPESA', now(), $this->admin, 'QK12AB34CD');
    app(PaymentReversalService::class)->reverse($wrong, $this->admin, 'Wrong amount typed');
    $moved = $payments->recordAndAllocate($this->alice, null, '300.00', 'CASH', now(), $this->admin);
    app(PaymentReversalService::class)->transfer($moved, $this->bob, $this->admin, 'Wrong account');

    Livewire::test('admin.payments.record-payment')->call('selectCustomer', $this->alice->id)
        ->set('method', 'MPESA')->set('transactionReference', 'QK12AB34CD')->set('amount', '500')
        ->call('review')->assertHasNoErrors()->call('recordPayment')->assertHasNoErrors();

    // Received and kept today: the 500 re-recorded, plus the 300 once (not again as the moved copy).
    $totals = Livewire::test('admin.payments.record-payment')->viewData('todayTotals');
    expect((string) $totals->total)->toBe('800.00')->and((int) $totals->receipts)->toBe(2);
});

it('reads Ksh amounts and Excel-style day-first dates on an M-Pesa statement', function () {
    $import = app(MpesaPayments::class)->stageStatement(($this->statement)([
        'QK00000001,5/11/2026 8:05,Pay Bill Online,Completed,"Ksh. 1,000",,2547****678 - ALICE W,CUS-0001',
        'QK00000002,13/11/2026 8:05:00,Pay Bill Online,Completed,KES. 500,,2547****678 - BOB K,CUS-0002',
    ]), $this->admin);

    $rows = MpesaTransaction::query()->get()->keyBy('trans_id');
    expect($import->summary['rows'])->toBe(2)
        ->and((string) $rows['QK00000001']->amount)->toBe('1000.00')
        ->and($rows['QK00000001']->paid_at->timezone('Africa/Nairobi')->format('Y-m-d H:i'))->toBe('2026-11-05 08:05')
        ->and((string) $rows['QK00000002']->amount)->toBe('500.00')
        ->and($rows['QK00000002']->paid_at->timezone('Africa/Nairobi')->format('Y-m-d'))->toBe('2026-11-13');
});

it('matches a statement receipt whose earlier payment was reversed, instead of hiding it as already recorded', function () {
    $hand = app(PaymentService::class)->recordAndAllocate($this->bob, null, '700.00', 'MPESA', now()->subDay(), $this->admin, 'QK00000007');
    app(PaymentReversalService::class)->reverse($hand, $this->admin, 'Wrong customer entered');
    MpesaTransaction::query()->delete(); // the reversal queued the hand-entered receipt for review; start clean

    app(MpesaPayments::class)->stageStatement(($this->statement)([
        'QK00000007,19-11-2026 10:00:00,Pay Bill Online,Completed,700.00,,2547****678 - ALICE W,CUS-0001',
    ]), $this->admin);

    expect(MpesaTransaction::query()->where('trans_id', 'QK00000007')->value('status'))->toBe(MpesaTransaction::MATCHED);
});

it('moves one share of a split receipt, and reverses the whole split back to review when one share is reversed', function () {
    $mpesa = app(MpesaPayments::class);
    $mpesa->stageStatement(($this->statement)(['QK00000011,19-11-2026 10:00:00,Pay Bill Online,Completed,1000.00,,2547****678 - FAMILY,9999']), $this->admin);
    $receipt = MpesaTransaction::query()->where('trans_id', 'QK00000011')->firstOrFail();
    $mpesa->split($receipt, [['customer' => $this->alice, 'amount' => '600.00'], ['customer' => $this->bob, 'amount' => '400.00']], $this->admin);
    $bobShare = Payment::query()->where('customer_id', $this->bob->id)->where('transaction_reference', 'QK00000011')->firstOrFail();

    // Bob's share belonged to Carol: moving it is allowed although the code is shared.
    $carolShare = app(PaymentReversalService::class)->transfer($bobShare, $this->carol, $this->admin, 'Share belongs to Carol');
    expect($carolShare->customer_id)->toBe($this->carol->id)->and($carolShare->amount)->toBe('400.00');

    // Reversing Carol's share undoes the whole split: no share stays live, and the receipt is back for review.
    app(PaymentReversalService::class)->reverse($carolShare, $this->admin, 'Split was wrong');
    expect(Payment::query()->where('transaction_reference', 'QK00000011')->whereNull('reversed_at')->count())->toBe(0)
        ->and($receipt->fresh()->status)->toBe(MpesaTransaction::NEEDS_REVIEW)
        ->and(app(AccountService::class)->accountBalance($this->alice))->toBe('1000.00')
        ->and(app(AccountService::class)->accountBalance($this->carol))->toBe('1000.00');

    // And it can be split again.
    $mpesa->split($receipt->fresh(), [['customer' => $this->alice, 'amount' => '500.00'], ['customer' => $this->carol, 'amount' => '500.00']], $this->admin);
    expect(Payment::query()->where('transaction_reference', 'QK00000011')->whereNull('reversed_at')->sum('amount'))->toEqual('1000.00');
});

it('warns in the reversal dialog that a split share reverses every share', function () {
    $mpesa = app(MpesaPayments::class);
    $mpesa->stageStatement(($this->statement)(['QK00000012,19-11-2026 10:00:00,Pay Bill Online,Completed,1000.00,,2547****678 - FAMILY,9999']), $this->admin);
    $mpesa->split(MpesaTransaction::query()->where('trans_id', 'QK00000012')->firstOrFail(), [['customer' => $this->alice, 'amount' => '600.00'], ['customer' => $this->bob, 'amount' => '400.00']], $this->admin);
    $aliceShare = Payment::query()->where('customer_id', $this->alice->id)->where('transaction_reference', 'QK00000012')->firstOrFail();

    Livewire::test('admin.billing.account-payments', ['customerId' => $this->alice->id])->call('start', $aliceShare->id, 'reverse')
        ->assertSeeText('This M-Pesa receipt was recorded in 2 parts for 2 customers.')->assertSee('Payer CUS-0002');
});

it('does not ask again about a different amount already checked, but does about a new one', function () {
    $mpesa = app(MpesaPayments::class);
    $read = fn (string $amount) => $mpesa->stageStatement(($this->statement)(['QK00000009,13/11/2026 8:05:00,Pay Bill Online,Completed,'.$amount.',,2547****678 - ALICE W,CUS-0001']), $this->admin);
    $mpesa->recordImport($read('800'), $this->admin);
    $row = MpesaTransaction::query()->sole();
    $status = fn () => $row->fresh()->status;
    expect($status())->toBe('RECORDED');
    $read('900');
    expect($status())->toBe('NEEDS_REVIEW')->and($row->fresh()->note)->toContain('shows KES 900.00');
    $mpesa->keepAsRecorded($row->fresh(), $this->admin);
    $read('900');
    expect($status())->toBe('RECORDED');
    $read('950');
    expect($status())->toBe('NEEDS_REVIEW');
});
