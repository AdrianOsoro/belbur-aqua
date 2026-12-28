<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\ReconnectionRequest;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Mpesa\DarajaClient;
use App\Mpesa\MpesaPayments;
use App\Services\PaymentService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Http\Testing\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'M-Pesa', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $this->customer = function (string $number): Customer {
        $customer = Customer::create(['customer_number' => $number, 'name' => 'Payer '.$number, 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['connection_number' => 'CON-'.$number, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
        $installation = MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'M-'.$number, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
        ]);
        app(ReadingService::class)->record($installation, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-25'), '5', $this->admin); // 500.00
        app(ReadingService::class)->record($installation, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-25'), '8', $this->admin); // 300.00

        return $customer;
    };
    $this->alice = ($this->customer)('CUS-0001');
    $this->bob = ($this->customer)('CUS-0002');
    // A receipt already entered by hand.
    app(PaymentService::class)->recordAndAllocate($this->bob, null, '100.00', 'MPESA', now()->subDay(), $this->admin, 'QK00000009');
    $this->statementPath = function (): string {
        $lines = [
            'Organization Name,Belbur Aqua Limited',
            'Organization Short Code,123456',
            'Time Period,01-11-2026 - 20-11-2026',
            '',
            'Receipt No.,Completion Time,Initiation Time,Details,Transaction Status,Paid In,Withdrawn,Balance,Balance Confirmed,Reason Type,Other Party Info,Linked Transaction ID,A/C No.',
            'QK00000001,01-11-2026 08:15:00,01-11-2026 08:15:00,Pay Bill Online,Completed,600.00,,600.00,true,Pay Bill Online,2547****678 - ALICE W,,cus 0001',
            'QK00000002,02-11-2026 09:00:00,02-11-2026 09:00:00,Pay Bill Online,Completed,"1,000.00",,1600.00,true,Pay Bill Online,2547****111 - BOB K,,CON-CUS-0002',
            'QK00000003,03-11-2026 10:00:00,03-11-2026 10:00:00,Pay Bill Online,Completed,250.00,,1850.00,true,Pay Bill Online,2547****222 - UNKNOWN,,9999',
            'QK00000004,04-11-2026 11:00:00,04-11-2026 11:00:00,Business Pay Bill Charge,Completed,,30.00,1820.00,true,Pay Bill Charge,,,',
            'QK00000005,05-11-2026 12:00:00,05-11-2026 12:00:00,Pay Bill Online,Failed,400.00,,1820.00,true,Pay Bill Online,2547****333 - FAILED,,CUS-0001',
            'QK00000009,06-11-2026 13:00:00,06-11-2026 13:00:00,Pay Bill Online,Completed,100.00,,1920.00,true,Pay Bill Online,2547****111 - BOB K,,CUS-0002',
        ];

        $path = (string) tempnam(sys_get_temp_dir(), 'mpesa-statement-');
        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    };
    $this->statement = fn (): UploadedFile => new UploadedFile(($this->statementPath)(), 'statement.csv', 'text/csv', null, true);
    $this->mpesa = app(MpesaPayments::class);
});

it('reads a portal statement and files each payment without recording anything yet', function () {
    $import = $this->mpesa->stageStatement(($this->statement)(), $this->admin);

    expect($import->summary)->toMatchArray(['rows' => 4, 'MATCHED' => 2, 'NEEDS_REVIEW' => 1, 'ALREADY_RECORDED' => 1, 'seen_before' => 0])
        ->and($import->summary['skipped'])->toBe(['not money received' => 1, 'not completed' => 1])
        ->and($import->summary['columns'])->toMatchArray(['receipt' => 'Receipt No.', 'amount' => 'Paid In', 'account' => 'A/C No.', 'time' => 'Completion Time']);
    $rows = MpesaTransaction::query()->orderBy('source_row')->get()->keyBy('trans_id');
    expect($rows['QK00000001']->customer_id)->toBe($this->alice->id) // "cus 0001" matches CUS-0001
        ->and($rows['QK00000002']->customer_id)->toBe($this->bob->id) // a connection number works too
        ->and($rows['QK00000002']->amount)->toBe('1000.00')
        ->and($rows['QK00000001']->paid_at->timezone('Africa/Nairobi')->format('Y-m-d H:i'))->toBe('2026-11-01 08:15')
        ->and($rows['QK00000003']->status)->toBe('NEEDS_REVIEW')
        ->and($rows['QK00000009']->status)->toBe('ALREADY_RECORDED')
        ->and(Payment::count())->toBe(1);
});

it('records matched payments oldest charge first, holds what the admin wants to place, and never takes a statement twice', function () {
    $import = $this->mpesa->stageStatement(($this->statement)(), $this->admin);
    $bobRow = MpesaTransaction::query()->where('trans_id', 'QK00000002')->sole();

    expect($this->mpesa->recordImport($import, $this->admin, [$bobRow->id]))->toBe(['recorded' => 1, 'already' => 0, 'review' => 1]);

    $payment = Payment::query()->where('transaction_reference', 'QK00000001')->sole();
    $september = Bill::query()->whereHas('connection', fn ($q) => $q->where('customer_id', $this->alice->id))->orderBy('billing_period')->first();
    expect($payment->customer_id)->toBe($this->alice->id)
        ->and($payment->amount)->toBe('600.00')
        ->and($september->fresh()->status)->toBe('PAID') // 500.00 September first, then 100.00 to October
        ->and($bobRow->fresh()->status)->toBe('NEEDS_REVIEW')
        // Paid 19 days before the statement was read: too late for a "thank you" text.
        ->and(SmsMessage::query()->where('kind', 'payment_received')->where('customer_id', $this->alice->id)->exists())->toBeFalse();

    $again = $this->mpesa->stageStatement(($this->statement)(), $this->admin);
    expect($again->summary['seen_before'])->toBe(4)->and($again->transactions()->count())->toBe(0);
});

it('lets an admin send a payment to the charge the customer named, with a reason', function () {
    $import = $this->mpesa->stageStatement(($this->statement)(), $this->admin);
    $unknown = MpesaTransaction::query()->where('trans_id', 'QK00000003')->sole();
    $fee = ReconnectionRequest::create([
        'request_number' => 'REC-'.Str::uuid(), 'customer_id' => $this->alice->id, 'connection_id' => $this->alice->connections()->value('id'),
        'fee_amount' => '1000.00', 'assessed_at' => '2026-11-10', 'requested_by' => $this->admin->id, 'status' => 'PENDING', 'operation_key' => (string) Str::uuid(), 'request_payload_hash' => str_repeat('a', 64),
    ]);

    expect(fn () => $this->mpesa->assign($unknown, $this->alice, $this->admin, 'reconnection_request_id', $fee->id))
        ->toThrow(ValidationException::class, 'Say why');
    $this->mpesa->assign($unknown, $this->alice, $this->admin, 'reconnection_request_id', $fee->id, 'Customer called: this is for reconnection');

    expect($unknown->fresh()->status)->toBe('RECORDED')
        ->and(PaymentAllocation::query()->where('reconnection_request_id', $fee->id)->sum('amount'))->toEqual('250.00')
        ->and(fn () => $this->mpesa->assign($unknown->fresh(), $this->alice, $this->admin))->toThrow(ValidationException::class, 'already been dealt with');
});

it('marks a payment as not a customer payment, with a reason', function () {
    $this->mpesa->stageStatement(($this->statement)(), $this->admin);
    $unknown = MpesaTransaction::query()->where('trans_id', 'QK00000003')->sole();

    expect(fn () => $this->mpesa->ignore($unknown, $this->admin, ' '))->toThrow(ValidationException::class);
    $this->mpesa->ignore($unknown, $this->admin, 'Owner topped up the float');

    expect($unknown->fresh())->status->toBe('IGNORED')->note->toBe('Owner topped up the float');
});

it('runs the whole flow from the M-Pesa page', function () {
    // Livewire deletes temporary uploads older than a day on each upload; with the test clock moved
    // forward, a just-uploaded file would look a week old, so upload at the real time.
    $this->travelBack();
    $this->actingAs($this->admin);
    $page = Livewire::test('admin.payments.mpesa')
        ->set('statement', new File('statement.csv', fopen(($this->statementPath)(), 'r')))->call('readStatement')->assertHasNoErrors()
        ->assertSee('2 matched')->assertSee('Record 2 payments');
    $bobRow = MpesaTransaction::query()->where('trans_id', 'QK00000002')->sole();

    $page->call('toggleHold', $bobRow->id)->assertSee('Record 1 payment')
        ->call('recordStatement')->assertDispatched('toast')
        ->assertSee('Needs attention · 2')
        ->call('startAssign', $bobRow->id)->call('assign')->assertHasNoErrors()
        ->assertSee('Needs attention · 1')
        // With the statement closed, the payment still waiting comes before the next upload.
        ->call('closeStatement')->assertSeeInOrder(['queue-heading', 'Upload a Paybill statement'], false);

    expect($bobRow->fresh()->status)->toBe('RECORDED');
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($agent)->get(route('admin.payments.mpesa'))->assertForbidden();
});

it('rejects statements it cannot read', function () {
    expect(fn () => $this->mpesa->stageStatement(UploadedFile::fake()->createWithContent('s.csv', "Name,Value\nA,1\n"), $this->admin))
        ->toThrow(ValidationException::class, 'No table with a receipt number')
        ->and(fn () => $this->mpesa->stageStatement(UploadedFile::fake()->create('s.xlsx', 10), $this->admin))
        ->toThrow(ValidationException::class, 'CSV');
});

describe('Safaricom notifications (Daraja C2B)', function () {
    beforeEach(function () {
        $this->token = str_repeat('t', 40);
        config(['mpesa.c2b.enabled' => true, 'mpesa.c2b.callback_token' => $this->token]);
        $this->notify = fn (array $overrides = [], ?string $token = null) => $this->postJson(route('mpesa.c2b.confirmation', ['token' => $token ?? $this->token]), array_replace([
            'TransactionType' => 'Pay Bill', 'TransID' => 'RKTQDM7W6S', 'TransTime' => '20261120083000', 'TransAmount' => '450.00',
            'BusinessShortCode' => '123456', 'BillRefNumber' => 'CUS-0001', 'MSISDN' => '2547 ***** 678', 'FirstName' => 'ALICE', 'LastName' => 'W',
        ], $overrides));
    });

    it('stores a notification for review and answers Safaricom', function () {
        ($this->notify)()->assertOk()->assertJson(['ResultCode' => '0']);
        ($this->notify)()->assertOk(); // Safaricom retries: stored once

        expect(MpesaTransaction::query()->sole())->status->toBe('MATCHED')->customer_id->toBe($this->alice->id)->source->toBe('C2B')
            ->and(Payment::query()->where('transaction_reference', 'RKTQDM7W6S')->exists())->toBeFalse();
    });

    it('leaves matched payments for an administrator while callbacks are not limited to Safaricom', function () {
        // Only the URL token guards the callback then: a leaked URL must not clear a debt and reconnect the water.
        config(['mpesa.c2b.auto_record' => true, 'mpesa.c2b.allowed_ips' => []]);

        ($this->notify)()->assertOk();

        expect(MpesaTransaction::query()->sole()->status)->toBe('MATCHED')
            ->and(Payment::query()->where('transaction_reference', 'RKTQDM7W6S')->exists())->toBeFalse();
    });

    it('records matched payments straight away once automatic recording is set up', function () {
        $this->artisan('mpesa:system-user')->assertSuccessful();
        config(['mpesa.c2b.auto_record' => true, 'mpesa.c2b.allowed_ips' => ['127.0.0.1']]);

        ($this->notify)()->assertOk();

        $payment = Payment::query()->where('transaction_reference', 'RKTQDM7W6S')->sole();
        expect($payment->customer_id)->toBe($this->alice->id)
            ->and($payment->recordedBy->name ?? User::find($payment->recorded_by)->name)->toBe('Automatic (system)')
            ->and(MpesaTransaction::query()->sole()->status)->toBe('RECORDED');
    });

    it('refuses calls without the secret, when switched off, or from other addresses', function () {
        ($this->notify)([], str_repeat('x', 40))->assertNotFound();
        config(['mpesa.c2b.allowed_ips' => ['196.201.214.200']]);
        ($this->notify)()->assertForbidden();
        config(['mpesa.c2b.allowed_ips' => [], 'mpesa.c2b.enabled' => false]);
        ($this->notify)()->assertNotFound();
        expect(MpesaTransaction::count())->toBe(0);
    });

    it('rejects malformed notifications', function () {
        ($this->notify)(['TransID' => 'bad'])->assertStatus(422);
        // Never via a float or a rolled-over date, and never a database overflow (500 made Safaricom retry).
        ($this->notify)(['TransAmount' => '1e3'])->assertStatus(422);
        ($this->notify)(['TransAmount' => '99999999999999'])->assertStatus(422);
        ($this->notify)(['TransTime' => '20261332083000'])->assertStatus(422);
        expect(MpesaTransaction::count())->toBe(0);

        ($this->notify)(['TransAmount' => '450'])->assertOk();
        expect((string) MpesaTransaction::query()->sole()->amount)->toBe('450.00');
    });

    it('registers the callback URLs with Daraja', function () {
        config(['mpesa.consumer_key' => 'key', 'mpesa.consumer_secret' => 'secret', 'mpesa.shortcode' => '123456']);
        Http::fake([
            'sandbox.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'abc', 'expires_in' => '3599']),
            'sandbox.safaricom.co.ke/mpesa/c2b/v2/registerurl' => Http::response(['ResponseCode' => '0', 'ResponseDescription' => 'Success']),
        ]);

        $this->artisan('mpesa:register-urls')->assertSuccessful();

        Http::assertSent(fn ($request) => str_contains($request->url(), 'registerurl')
            && $request['ShortCode'] === '123456' && str_contains($request['ConfirmationURL'], '/mpesa/c2b/'.$this->token.'/confirmation'));
        expect(app(DarajaClient::class)->baseUrl())->toBe('https://sandbox.safaricom.co.ke');
    });
});
