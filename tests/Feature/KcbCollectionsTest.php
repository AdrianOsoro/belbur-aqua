<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Mpesa\AccountMatcher;
use App\Mpesa\MpesaPayments;
use App\Services\DataHealthService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Sms\MessageTemplate;
use App\Sms\Messenger;
use Carbon\Carbon;
use Illuminate\Http\Testing\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['billing.business.mpesa_paybill' => '522533', 'billing.business.mpesa_account' => '8104670', 'billing.business.phone' => '0720550358',
        'billing.business.kra_pin' => 'P000000000K', 'billing.business.slogan' => 'Connecting Communities to Clean Water']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'KCB', 'effective_from' => '2026-01-01', 'standing_fee' => 200, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $this->customer = function (string $number, string $name, string $phone): Customer {
        $customer = Customer::create(['customer_number' => $number, 'name' => $name, 'status' => 'ACTIVE', 'phone' => $phone]);
        $connection = Connection::create(['connection_number' => 'CON-'.$number, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
        $installation = MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'M-'.$number, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
        ]);
        app(ReadingService::class)->record($installation, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-25'), '10', $this->admin); // 1,200.00

        return $customer;
    };
    $this->jane = ($this->customer)('CUS-0101', 'Jane Wanjiku Mwangi', '0712345678');
    $this->peter = ($this->customer)('CUS-0102', 'Peter Kiprono', '0722000111');
    $this->mary = ($this->customer)('CUS-0103', 'Mary Atieno', '0733000222');
    SmsMessage::query()->delete();
    $this->mpesa = app(MpesaPayments::class);
    $this->upload = function (array $lines): UploadedFile {
        $path = (string) tempnam(sys_get_temp_dir(), 'kcb-');
        file_put_contents($path, implode("\n", $lines)."\n");

        return new UploadedFile($path, 'kcb.csv', 'text/csv', null, true);
    };
});

it('treats the shared KCB account number as no reference, and reads "8104670#CUS-0101"', function () {
    $matcher = app(AccountMatcher::class);

    expect($matcher->customerId('8104670'))->toBeNull()
        ->and($matcher->customerId('8104670#cus 0101'))->toBe($this->jane->id)
        ->and($matcher->customerId('CUS-0102'))->toBe($this->peter->id);
});

it('reads a KCB statement: code, phone and name from the description, money in only', function () {
    $import = $this->mpesa->stageStatement(($this->upload)([
        'KCB BANK KENYA LIMITED',
        'Account Number,8104670',
        '',
        'Transaction Date,Value Date,Transaction Details,Bank Reference,Money Out,Money In,Ledger Balance',
        '01/11/2026 08:15:00,01/11/2026,MPS 254722000111 UGB82AX6B1 PETER KIPRONO 8104670,FT26305ABC,,"1,200.00","5,200.00"',
        '02/11/2026 09:00:00,02/11/2026,MPS 2547****678 UGC11BX7C2 JANE W MWANGI 8104670,FT26306ABC,,800.00,6000.00',
        '03/11/2026 10:00:00,03/11/2026,MPS 254799000999 UGD22CY8D3 UNKNOWN PERSON 8104670,FT26307ABC,,500.00,6500.00',
        '04/11/2026 11:00:00,04/11/2026,Ledger fee,FT26308ABC,30.00,,6470.00',
    ]), $this->admin);

    expect($import->summary)->toMatchArray(['rows' => 3, 'MATCHED' => 1, 'NEEDS_REVIEW' => 2])
        ->and($import->summary['columns'])->toMatchArray(['amount' => 'Money In', 'details' => 'Transaction Details', 'time' => 'Transaction Date']);
    $rows = MpesaTransaction::query()->get()->keyBy('trans_id');
    expect($rows['UGB82AX6B1'])->customer_id->toBe($this->peter->id)->note->toBe("Matched by the payer's phone number.")
        ->and($rows['UGC11BX7C2']->status)->toBe('NEEDS_REVIEW') // masked phone: no match
        ->and($rows['UGC11BX7C2']->note)->toBe('Paid to the shared account, so the customer must be chosen.')
        // ...but her name in the description suggests her.
        ->and($this->mpesa->suggestions($rows['UGC11BX7C2'])->pluck('id')->all())->toBe([$this->jane->id])
        ->and($this->mpesa->suggestions($rows['UGD22CY8D3'])->all())->toBe([]);
});

it('splits one M-Pesa payment between customers, all or nothing', function () {
    $this->mpesa->stageStatement(($this->upload)([
        'Transaction Date,Transaction Details,Money In',
        '05/11/2026 10:00:00,MPS 2547****111 UHKQB38YON FAMILY PAYER 8104670,"3,200.00"',
    ]), $this->admin);
    $payment = MpesaTransaction::query()->sole();

    expect(fn () => $this->mpesa->split($payment, [['customer' => $this->jane, 'amount' => '2000'], ['customer' => $this->peter, 'amount' => '800']], $this->admin))
        ->toThrow(ValidationException::class, 'add up to KES 2,800.00')
        ->and(fn () => $this->mpesa->split($payment, [['customer' => $this->jane, 'amount' => '3200']], $this->admin))
        ->toThrow(ValidationException::class, 'at least two')
        ->and(Payment::query()->where('transaction_reference', 'UHKQB38YON')->exists())->toBeFalse();

    $this->mpesa->split($payment, [
        ['customer' => $this->jane, 'amount' => '2000.00'], ['customer' => $this->peter, 'amount' => '800'], ['customer' => $this->mary, 'amount' => '400'],
    ], $this->admin);

    $parts = Payment::query()->where('transaction_reference', 'UHKQB38YON')->orderBy('id')->get();
    expect($parts->pluck('customer_id')->all())->toBe([$this->jane->id, $this->peter->id, $this->mary->id])
        ->and($parts->pluck('amount')->all())->toBe(['2000.00', '800.00', '400.00'])
        ->and($parts->pluck('reference_shared')->all())->toBe([false, true, true])
        ->and($payment->fresh()->status)->toBe('RECORDED')
        ->and($payment->fresh()->note)->toBe('Split: CUS-0101 KES 2,000.00; CUS-0102 KES 800.00; CUS-0103 KES 400.00')
        ->and(app(DataHealthService::class)->count('duplicate_payment_reference'))->toBe(0);
});

it('splits and assigns from suggestions on the M-Pesa page', function () {
    $this->travelBack(); // Livewire clears temporary uploads that look over a day old
    $this->actingAs($this->admin);
    $path = (string) tempnam(sys_get_temp_dir(), 'kcb-');
    file_put_contents($path, "Transaction Date,Transaction Details,Money In\n05/11/2026 10:00:00,MPS 2547****111 UHKQB38YON FAMILY 8104670,1200.00\n06/11/2026 10:00:00,MPS 2547****678 UGC11BX7C2 JANE WANJIKU 8104670,800.00\n");
    $page = Livewire::test('admin.payments.mpesa')->set('statement', new File('kcb.csv', fopen($path, 'r')))->call('readStatement');
    $split = MpesaTransaction::query()->where('trans_id', 'UHKQB38YON')->sole();
    $suggested = MpesaTransaction::query()->where('trans_id', 'UGC11BX7C2')->sole();

    $page->assertSee('Assign to Jane Wanjiku Mwangi')
        ->call('askAssignTo', $suggested->id, $this->jane->id)->assertDispatched('modal-show', name: 'confirm-mpesa-action')
        ->call('confirmPending')->assertHasNoErrors()
        ->call('startSplit', $split->id)
        ->set('parts.0.customer', 'cus-0102')->set('parts.0.amount', '1,000')
        ->set('parts.1.customer', 'CON-CUS-0103')->set('parts.1.amount', '100')
        // Who each number is, and what is left, before anything is recorded.
        ->assertSee('→ '.Customer::query()->where('customer_number', 'CUS-0102')->value('name').' (CUS-0102)')
        ->assertSeeInOrder(['KES 1,100.00', 'entered of', 'KES 1,200.00', 'KES 100.00', 'left to place.'])
        ->set('parts.2.customer', 'CUS-9999')->assertSee('No customer has this number.')->set('parts.2.customer', '')
        ->call('split')->assertHasErrors('split')
        ->set('parts.1.amount', '200')->call('reviewSplit')->assertDispatched('modal-show', name: 'confirm-split')->call('split')->assertHasNoErrors();

    expect($suggested->fresh()->status)->toBe('RECORDED')
        ->and(Payment::query()->where('transaction_reference', 'UHKQB38YON')->pluck('customer_id')->all())->toBe([$this->peter->id, $this->mary->id]);
});

it('tells customers to pay to the KCB Paybill and account, on bills and in texts', function () {
    $bill = Bill::query()->whereHas('connection', fn ($q) => $q->where('customer_id', $this->jane->id))->sole();
    $this->actingAs($this->admin)->get(route('admin.billing.bills.print', $bill))
        ->assertSee('Paybill <strong>522533</strong>, Account <strong>8104670#CUS0101</strong>', false)
        ->assertSee('Your customer number is <strong>CUS-0101</strong>', false)
        ->assertSee('KRA PIN P000000000K')->assertSee('Connecting Communities to Clean Water');

    // The customer's number after "#" (KCB's documented till#reference form), so the payment says who paid.
    expect(MessageTemplate::render('Pay via M-Pesa {pay}', $this->jane))->toBe('Pay via M-Pesa Paybill 522533, Account 8104670#CUS0101');
    config(['billing.business.mpesa_account_reference' => false]);
    expect(MessageTemplate::render('Pay via M-Pesa {pay}', $this->jane))->toBe('Pay via M-Pesa Paybill 522533, Account 8104670');
});

it('holds bill texts for review, then sends them with the latest figures unless edited', function () {
    config(['sms.bill_review' => true]);
    $installation = MeterInstallation::query()->whereHas('connection', fn ($q) => $q->where('customer_id', $this->jane->id))->sole();
    app(ReadingService::class)->record($installation, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-18'), '15', $this->admin); // 700.00
    $installation = MeterInstallation::query()->whereHas('connection', fn ($q) => $q->where('customer_id', $this->peter->id))->sole();
    app(ReadingService::class)->record($installation, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-18'), '12', $this->admin);
    expect(SmsMessage::query()->where('status', 'HELD')->count())->toBe(2);
    // Jane pays her October bill before the texts go out.
    app(PaymentService::class)->recordAndAllocate($this->jane, null, '1200.00', 'CASH', now(), $this->admin);
    $this->actingAs($this->admin);

    $page = Livewire::test('admin.billing.billing-run')->set('month', '2026-11')
        ->assertSee('2 bill texts for November 2026 are waiting for approval.');
    $peterText = SmsMessage::query()->where('customer_id', $this->peter->id)->where('kind', 'bill_issued')->sole();
    Livewire::test('admin.messages.bill-texts')->set('month', '2026-11')->assertSee('Arrears KES 1,200.00')
        ->call('edit', $peterText->id)->set('editBody', 'Dear Peter, your November bill is ready.')->call('saveEdit')->assertHasNoErrors();
    $page->call('sendTexts')->assertDispatched('toast')->assertDontSee('waiting for approval');

    $jane = SmsMessage::query()->where('customer_id', $this->jane->id)->where('kind', 'bill_issued')->sole();
    expect($jane->status)->toBe('LOGGED')
        ->and($jane->body)->toContain('Bill KES 700.00. TOTAL DUE KES 700.00') // refreshed after her payment
        ->and($peterText->fresh())->status->toBe('LOGGED')->body->toBe('Dear Peter, your November bill is ready.');
});

it('skips a held text when the admin says so', function () {
    config(['sms.bill_review' => true]);
    $installation = MeterInstallation::query()->whereHas('connection', fn ($q) => $q->where('customer_id', $this->mary->id))->sole();
    app(ReadingService::class)->record($installation, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-18'), '12', $this->admin);
    $held = SmsMessage::query()->where('status', 'HELD')->sole();
    $this->actingAs($this->admin);

    Livewire::test('admin.messages.bill-texts')->set('month', '2026-11')->call('skip', $held->id);
    Livewire::test('admin.billing.billing-run')->set('month', '2026-11')->assertDontSee('waiting for approval');

    expect($held->fresh())->status->toBe('SKIPPED')->error->toContain('skipped by')
        ->and(app(Messenger::class)->release([$held->fresh()]))->toBe(0);
});
