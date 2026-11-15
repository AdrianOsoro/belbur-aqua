<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\AccountAdjustmentService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Services\ReconnectionService;
use App\Sms\CustomerNotifications;
use App\Sms\Messenger;
use App\Sms\SmsGateway;
use App\Support\SystemHealth;
use Carbon\Carbon;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

// Launch blockers found by the pre-launch deep test on the real data.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['sms.paused' => false, 'sms.daily_limit' => 0, 'sms.test_mode' => false, 'sms.test_numbers' => '', 'sms.send.payment_received' => false,
        'sms.bill_review' => true, 'billing.reconnection_fee' => '1000.00', 'monitoring.alert_phones' => '']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->gateway = new class implements SmsGateway
    {
        /** @var list<array{0: string, 1: string}> */
        public array $sent = [];

        public string $answer = 'SENT';

        public function send(string $phone, string $message): array
        {
            $this->sent[] = [$phone, $message];

            return $this->answer === 'SENT' ? ['status' => 'SENT', 'provider_message_id' => 'AT-'.count($this->sent)] : ['status' => $this->answer, 'error' => 'Gateway busy'];
        }

        public function balance(): ?string
        {
            return null;
        }
    };
    app()->instance(SmsGateway::class, $this->gateway);
    $tariff = TariffSchedule::create(['name' => 'Launch', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $n = 0;
    $this->installation = function (string $phone = '0712345678') use (&$n): MeterInstallation {
        $n++;
        $customer = Customer::create(['customer_number' => "LB-{$n}", 'name' => "Customer {$n}", 'status' => 'ACTIVE', 'phone' => $phone]);
        $connection = Connection::create(['connection_number' => "LB-CON-{$n}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);

        return MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "LB-M-{$n}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
    };
    $this->billOn = function (MeterInstallation $installation, string $month, string $value, string $issued): Bill {
        $now = now();
        $this->travelTo(Carbon::parse($issued.' 09:00:00', 'Africa/Nairobi'));
        $bill = app(ReadingService::class)->record($installation, Carbon::parse($month), Carbon::parse($issued), $value, $this->admin);
        $this->travelTo($now);

        return $bill;
    };
    $this->heldTextFor = fn (Bill $bill) => SmsMessage::query()->where('kind', 'bill_issued')->where('subject', 'bill:'.$bill->id)->firstOrFail();
});

it('lets Africa\'s Talking, Safaricom and the backup tool call in without a CSRF token, outside tests too', function () {
    // The CSRF check skips itself while tests run, which hid this: force it on, as on the server.
    app()->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
    {
        protected function runningUnitTests()
        {
            return false;
        }
    });
    config(['sms.inbound_token' => str_repeat('t', 40)]);
    auth()->logout();

    $this->post('/sms/inbound/'.str_repeat('t', 40), ['from' => '+254799000001', 'text' => 'BAL'])->assertOk();
    foreach (['/sms/delivery/', '/backups/report/'] as $path) {
        expect($this->post($path.str_repeat('x', 40), [])->status())->not->toBe(419);
    }
    expect($this->post('/mpesa/c2b/'.str_repeat('x', 40).'/confirmation', [])->status())->not->toBe(419)
        // Ordinary pages still need the token.
        ->and($this->post('/logout')->status())->toBe(419);
});

it('reads an M-Pesa statement through a method the browser can reach', function () {
    // "upload" is Livewire's own browser helper ($wire.upload): a form calling it never reached the server.
    $page = Livewire::test('admin.payments.mpesa');
    expect(method_exists($page->instance(), 'upload'))->toBeFalse()
        ->and(method_exists($page->instance(), 'readStatement'))->toBeTrue()
        ->and(file_get_contents(resource_path('views/components/admin/payments/⚡mpesa.blade.php')))->toContain('wire:submit="readStatement"');
});

it('skips held bill texts that are out of date instead of sending a backlog', function () {
    $installation = ($this->installation)();
    $june = ($this->billOn)($installation, '2026-06-01', '3', '2026-07-01');
    $september = ($this->billOn)($installation, '2026-09-01', '6', '2026-10-01');
    $october = ($this->billOn)($installation, '2026-10-01', '9', '2026-11-10');

    $sent = app(Messenger::class)->release(SmsMessage::query()->where('kind', 'bill_issued')->get());

    expect($sent)->toBe(1)->and($this->gateway->sent)->toHaveCount(1)
        ->and($this->gateway->sent[0][1])->toContain('October 2026')
        ->and(($this->heldTextFor)($june)->fresh()->status)->toBe(SmsMessage::SKIPPED)
        ->and(($this->heldTextFor)($september)->fresh()->error)->toContain('a later bill has been issued')
        ->and(($this->heldTextFor)($october)->fresh()->status)->toBe(SmsMessage::SENT);
});

it('skips a bill text whose due date has passed even without a later bill', function () {
    $bill = ($this->billOn)(($this->installation)(), '2026-09-01', '3', '2026-10-01');
    $messenger = app(Messenger::class);
    $messenger->release([($this->heldTextFor)($bill)]);

    expect(($this->heldTextFor)($bill)->fresh()->error)->toContain('due date (16 Oct 2026) has passed')
        ->and($this->gateway->sent)->toBe([])->and($messenger->skipped)->toBe(1);
});

it('sends a waiting text to the customer\'s current phone, and not to an inactive customer', function () {
    $installation = ($this->installation)('0712000001');
    $bill = ($this->billOn)($installation, '2026-10-01', '3', '2026-11-10');
    $installation->connection->customer->update(['phone' => '0722000002']);

    app(Messenger::class)->release([($this->heldTextFor)($bill)]);
    expect($this->gateway->sent[0][0])->toBe('+254722000002');

    $other = ($this->installation)();
    $otherBill = ($this->billOn)($other, '2026-10-01', '3', '2026-11-10');
    $other->connection->update(['status' => 'CLOSED']);
    $other->connection->customer->update(['status' => 'INACTIVE']);
    app(Messenger::class)->release([($this->heldTextFor)($otherBill)]);
    expect(($this->heldTextFor)($otherBill)->fresh()->status)->toBe(SmsMessage::SKIPPED);
});

it('writes bill texts that add up, saying how much was paid and what credit covers', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    $bill = ($this->billOn)($installation, '2026-10-01', '5', '2026-11-10'); // 500.00
    $notifications = app(CustomerNotifications::class);

    app(PaymentService::class)->recordAndAllocate($customer, null, '200.00', 'CASH', now(), $this->admin);
    expect($notifications->billBody($bill->fresh()))->toContain('Bill KES 500.00 (KES 200.00 paid)')
        ->toContain('Bill KES 500.00 (KES 200.00 paid). TOTAL DUE KES 300.00'); // no "Arrears KES 0.00"

    // An opening credit (a credit adjustment) covers more than the rest of the bill.
    app(AccountAdjustmentService::class)->record($customer, 'CREDIT_ADJUSTMENT', '450.00', Carbon::parse('2026-11-15'), $this->admin, 'Opening credit');
    expect($notifications->billBody($bill->fresh()))->toContain('Less credit KES 300.00. TOTAL DUE KES 0.00. Credit left KES 150.00');
});

it('keeps test mode in charge of texts written while sending was paused', function () {
    config(['sms.test_mode' => true, 'sms.paused' => true]);
    $installation = ($this->installation)();
    app(Messenger::class)->queue($installation->connection->customer, 'manual', 'Hello');

    expect(SmsMessage::query()->where('kind', 'manual')->value('status'))->toBe(SmsMessage::LOGGED);

    // Later, live and unpaused: nothing old goes out.
    config(['sms.test_mode' => false, 'sms.paused' => false]);
    app(Messenger::class)->resumePaused();
    expect($this->gateway->sent)->toBe([]);
});

it('drops a paused reminder once the customer has paid, and paused texts older than two days', function () {
    config(['sms.paused' => true]);
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    app(Messenger::class)->queue($customer, 'overdue_reminder', 'Please pay', 'reminder:1');
    app(Messenger::class)->queue($customer, 'manual', 'Old notice');
    SmsMessage::query()->where('kind', 'manual')->update(['created_at' => now()->subDays(3)]);

    config(['sms.paused' => false]);
    app(Messenger::class)->resumePaused();

    // The reminder: the customer owes nothing. The staff message is not a time-sensitive kind, so it goes.
    expect(SmsMessage::query()->where('kind', 'overdue_reminder')->value('error'))->toContain('no longer owes')
        ->and(collect($this->gateway->sent)->pluck(1)->all())->toBe(['Old notice']);
});

it('sends staff alerts despite the pause, the daily limit and test mode, and counts only what went out', function () {
    config(['monitoring.alert_phones' => '0711000001', 'sms.paused' => true, 'sms.test_mode' => true, 'sms.daily_limit' => 1]);
    SystemHealth::record(new RuntimeException('Something broke'));

    Artisan::call('system:alert');
    expect(Artisan::output())->toContain('1 alert text sent')->and($this->gateway->sent)->toHaveCount(1);

    // A failed send frees today's slot, so the next hourly check tries again.
    // A different kind of problem (a failed background task), so it is not "already texted today".
    DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
        'payload' => json_encode(['displayName' => 'App\\Jobs\\SendSms']), 'exception' => 'RuntimeException: down', 'failed_at' => now()]);
    $this->gateway->answer = 'RETRY';
    Artisan::call('system:alert');
    expect(Artisan::output())->toContain('0 alert texts sent')->toContain('Not sent to +254711000001');
    $this->gateway->answer = 'SENT';
    Artisan::call('system:alert');
    expect(Artisan::output())->toContain('1 alert text sent');
});

it('pays overdue water and a reconnection fee before a bill that is not yet due', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    ($this->billOn)($installation, '2026-09-01', '6', '2026-10-01'); // 600, overdue
    $current = ($this->billOn)($installation, '2026-10-01', '9', '2026-11-10'); // 300, due 25 Nov
    $installation->connection->update(['status' => 'DISCONNECTED']);
    $request = app(ReconnectionService::class)->request($installation->connection, $this->admin);

    // Exactly what the customer is told to pay: overdue water + the fee.
    app(PaymentService::class)->recordAndAllocate($customer, null, '1600.00', 'MPESA', now(), $this->admin, 'RL12AB34CD');

    expect(app(ReconnectionService::class)->feeOutstanding($request->fresh()))->toBe('0.00')
        ->and($current->fresh()->status)->toBe('UNPAID')
        ->and(app(ReconnectionService::class)->approve($request->fresh(), $this->admin)->status)->toBe('APPROVED');
});
