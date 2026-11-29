<?php

use App\Models\AccountAdjustment;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Mpesa\MpesaPayments;
use App\Services\PaymentService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Http\Testing\File;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['billing.business.mpesa_account' => '8104670']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'Fixes', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $this->make = function (string $name, string $phone): Customer {
        $customer = Customer::create(['name' => $name, 'status' => 'ACTIVE', 'phone' => $phone]);
        $connection = Connection::create(['connection_number' => 'CON-'.$customer->customer_number, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
        $installation = MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'M-'.$customer->customer_number, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
        ]);
        app(ReadingService::class)->record($installation, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-25'), '5', $this->admin); // 500.00

        return $customer->fresh();
    };
    $this->margaret = ($this->make)('Margaret Watiri', '0726822266');
    $this->beatrice = ($this->make)('Beatrice Tanui', '0700273766');
    $this->statement = function (array $rows): UploadedFile {
        $lines = ['Receipt No.,Completion Time,Initiation Time,Details,Transaction Status,Paid In,Withdrawn,Balance,Balance Confirmed,Reason Type,Other Party Info,Linked Transaction ID,A/C No.'];
        foreach ($rows as [$code, $amount, $payer, $account]) {
            $lines[] = "{$code},18-11-2026 08:15:00,18-11-2026 08:15:00,Pay Bill Online,Completed,{$amount},,,true,Pay Bill Online,{$payer},,{$account}";
        }
        $path = (string) tempnam(sys_get_temp_dir(), 'mpesa-fixes-');
        file_put_contents($path, implode("\n", $lines)."\n");

        return new UploadedFile($path, 'statement.csv', 'text/csv', null, true);
    };
});

it('sends one payment typed for two customers to be split, prefilled, instead of crediting the first by phone', function () {
    $numbers = $this->margaret->customer_number.' '.$this->beatrice->customer_number;
    app(MpesaPayments::class)->stageStatement(($this->statement)([['UBHMKQQA7M', '1000.00', '254726822266 - MARGARET WATIRI', $numbers]]), $this->admin);

    $row = MpesaTransaction::query()->sole();
    expect($row->status)->toBe(MpesaTransaction::NEEDS_REVIEW)->and($row->customer_id)->toBeNull()
        ->and($row->note)->toContain('names 2 customers');

    Livewire::test('admin.payments.mpesa')->call('startSplit', $row->id)
        ->assertSet('parts', [['customer' => $this->margaret->customer_number, 'amount' => ''], ['customer' => $this->beatrice->customer_number, 'amount' => '']]);
});

it('says in the statement preview when a payment was matched by phone, not by the number typed', function () {
    $upload = ($this->statement)([['UBHFL41TJ4', '800.00', '254726822266 - MARGARET WATIRI', 'water']]);

    Livewire::test('admin.payments.mpesa')->set('statement', new File('statement.csv', fopen($upload->getPathname(), 'r')))
        ->call('readStatement')->assertSee('Matched by the payer&#039;s phone number.', false);
});

it('offers the customer one digit away when a customer number is mistyped', function () {
    $number = $this->margaret->customer_number;
    $typo = substr($number, 0, -1).(((int) substr($number, -1) + 1) % 10);
    app(MpesaPayments::class)->stageStatement(($this->statement)([['UBHT2Y0QKF', '500.00', '254799000111 - JOHN DOE', $typo]]), $this->admin);
    $row = MpesaTransaction::query()->sole();

    expect($row->note)->toContain('a digit was probably mistyped')
        ->and(app(MpesaPayments::class)->suggestions($row)->pluck('id')->first())->toBe($this->margaret->id);
    Livewire::test('admin.payments.mpesa')->assertSee('Assign to Margaret Watiri · '.$number);
});

it('records every matched payment left waiting in one confirmed step', function () {
    $mpesa = app(MpesaPayments::class);
    $mpesa->stageStatement(($this->statement)([
        ['UBHWK1DEGZ', '500.00', '254726822266 - MARGARET WATIRI', $this->margaret->customer_number],
        ['UBHD8PCF32', '300.00', '254700273766 - BEATRICE TANUI', $this->beatrice->customer_number],
    ]), $this->admin); // left without recording

    Livewire::test('admin.payments.mpesa')
        ->assertSee('2 matched payments below are not recorded yet')->assertSee('Record for Margaret Watiri')
        ->call('recordMatched');

    expect(Payment::query()->where('method', 'MPESA')->pluck('amount', 'customer_id')->map(fn ($a) => (string) $a)->all())
        ->toBe([$this->margaret->id => '500.00', $this->beatrice->id => '300.00'])
        ->and(MpesaTransaction::query()->where('status', MpesaTransaction::RECORDED)->count())->toBe(2);
});

it('shows one balance, the code as it is saved, and past payments by receipt with a brought-forward balance named', function () {
    AccountAdjustment::create(['customer_id' => $this->margaret->id, 'type' => 'OPENING_BALANCE', 'amount' => '200.00', 'reference' => 'CUTOVER-CUS-LUXPVLAM',
        'adjustment_date' => '2026-11-01', 'reason' => 'Opening', 'created_by' => $this->admin->id]);
    $paid = app(PaymentService::class)->recordAndAllocate($this->margaret, null, '700.00', 'MPESA', now(), $this->admin, 'UBH1PAID01');

    Livewire::test('admin.payments.record-payment')->call('selectCustomer', $this->margaret->id)
        ->assertDontSee('Credit available')->assertDontSee('Water due')
        ->call('viewAllocationHistory')
        ->assertSee('Balance brought forward')->assertDontSee('CUTOVER-')->assertSee('from '.$paid->payment_number)
        ->set('amount', '100')->set('transactionReference', 'ubh12ab34c')
        ->assertSee('· UBH12AB34C');

    Livewire::test('admin.billing.account-payments', ['customerId' => $this->margaret->id])
        ->assertSee($paid->payment_number)->assertSee('20 Nov 2026');
});
