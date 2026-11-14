<?php

use App\Http\Controllers\SmsDeliveryReportController;
use App\Jobs\SendSms;
use App\Models\AccountAdjustment;
use App\Models\Customer;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\CollectionAgreementService;
use App\Services\PaymentService;
use App\Sms\Messenger;
use App\Sms\SmsGateway;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;

function discoveryMessagingDelivery(string $id, string $status): void
{
    app(SmsDeliveryReportController::class)(Request::create('/sms/delivery/test', 'POST', [
        'id' => $id, 'status' => $status, 'failureReason' => 'AbsentSubscriber',
    ]), str_repeat('t', 40));
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 10:00:00', 'Africa/Nairobi'));
    config(['sms.paused' => false, 'sms.daily_limit' => 0, 'sms.test_mode' => false,
        'sms.inbound_token' => str_repeat('t', 40), 'sms.send.payment_received' => false,
        'sms.send.arrangement_agreed' => false, 'sms.send.instalment_reminder' => true]);
    Queue::fake();
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->customer = Customer::create(['name' => 'Discovery Customer', 'phone' => '0712345678', 'status' => 'ACTIVE']);
    $this->gateway = new class implements SmsGateway
    {
        public array $sent = [];

        public ?Closure $duringSend = null;

        public function send(string $phone, string $message): array
        {
            $id = 'DISCOVERY-'.(count($this->sent) + 1);
            $this->sent[] = ['phone' => $phone, 'body' => $message, 'id' => $id];
            if ($this->duringSend !== null) {
                $callback = $this->duringSend;
                $this->duringSend = null;
                $callback($id);
            }

            return ['status' => 'SENT', 'provider_message_id' => $id];
        }

        public function balance(): ?string
        {
            return null;
        }
    };
    app()->instance(SmsGateway::class, $this->gateway);
    $this->queued = fn (string $kind = 'manual', string $status = 'QUEUED', array $extra = []) => SmsMessage::create($extra + [
        'customer_id' => $this->customer->id, 'kind' => $kind, 'status' => $status,
        'phone' => '+254712345678', 'body' => 'Discovery synthetic message',
    ]);
    $this->send = fn (SmsMessage $message) => (new SendSms($message->id))->withFakeQueueInteractions()->handle($this->gateway);
    $this->opening = fn (string $amount = '1000.00') => AccountAdjustment::create([
        'customer_id' => $this->customer->id, 'type' => 'OPENING_BALANCE', 'amount' => $amount,
        'adjustment_date' => '2026-09-01', 'reason' => 'Synthetic reconciled arrears', 'created_by' => $this->admin->id,
    ]);
});

it('discovery honors STOP received after a campaign was expanded but before its queued announcement sends', function () {
    $message = ($this->queued)('announcement');
    $this->customer->update(['sms_opt_out' => true]);
    ($this->send)($message);

    expect($this->gateway->sent)->toBe([]);
});

it('discovery avoids sending an old account notice after the customer has been deactivated', function () {
    $message = ($this->queued)('disconnection_warning');
    $this->customer->update(['status' => 'INACTIVE']);
    ($this->send)($message);

    expect($this->gateway->sent)->toBe([]);
});

it('discovery refreshes the destination of a queued private account message after staff correct a phone', function () {
    $message = ($this->queued)();
    $this->customer->update(['phone' => '0722000111']);
    ($this->send)($message);

    expect(array_column($this->gateway->sent, 'phone'))->toBe(['+254722000111']);
});

it('discovery expires an interruption notice that spent a day in a stopped queue', function () {
    $message = ($this->queued)('interruption_notice', extra: ['created_at' => now()->subDay()]);
    ($this->send)($message);

    expect($this->gateway->sent)->toBe([]);
});

it('discovery does not treat a duplicate queue delivery as staff permission to resend a delivery-failed SMS', function () {
    $message = ($this->queued)();
    ($this->send)($message);
    discoveryMessagingDelivery('DISCOVERY-1', 'Failed');
    expect($message->fresh()->status)->toBe(SmsMessage::FAILED);
    // A second copy of the original queue job arrives after the delivery callback.
    ($this->send)($message);

    expect($this->gateway->sent)->toHaveCount(1);
});

it('discovery retains a delivery callback received before the HTTP send response is committed', function () {
    $message = ($this->queued)();
    $this->gateway->duringSend = fn (string $id) => discoveryMessagingDelivery($id, 'Success');
    ($this->send)($message);

    expect($message->fresh()->status)->toBe(SmsMessage::DELIVERED);
});

it('discovery reserves daily capacity before another message enters the provider handoff window', function () {
    config(['sms.daily_limit' => 1]);
    $first = ($this->queued)();
    $second = ($this->queued)();
    // Deterministically interleave another send after first's claim and before its provider response.
    $this->gateway->duringSend = fn () => ($this->send)($second);
    ($this->send)($first);

    expect($this->gateway->sent)->toHaveCount(1)
        ->and($second->fresh()->status)->toBe(SmsMessage::PAUSED);
});

it('discovery suppresses a paused disconnection warning after an administrator agrees a protected plan', function () {
    ($this->opening)();
    $message = ($this->queued)('disconnection_warning', SmsMessage::PAUSED);
    app(CollectionAgreementService::class)->createPlan($this->customer, '1000', 2, now()->addDay(), 'MONTHLY', $this->admin, notify: false);
    app(Messenger::class)->resumePaused();
    ($this->send)($message);

    expect($this->gateway->sent)->toBe([]);
});

it('discovery retries an upcoming instalment reminder after a missing customer phone is corrected', function () {
    ($this->opening)();
    $this->customer->update(['phone' => null]);
    $agreements = app(CollectionAgreementService::class);
    $plan = $agreements->createPlan($this->customer, '1000', 2, now()->addDay(), 'MONTHLY', $this->admin, notify: false);
    $agreements->remindUpcoming();
    expect(SmsMessage::where('kind', 'instalment_reminder')->sole()->status)->toBe(SmsMessage::SKIPPED);
    $this->customer->update(['phone' => '0712345678']);
    $agreements->remindUpcoming();

    expect(SmsMessage::where('kind', 'instalment_reminder')->sole()->status)->toBe(SmsMessage::QUEUED);
});

it('discovery counts a payment recorded after plan creation within the same minute supported by the payment form', function () {
    $this->travelTo(Carbon::parse('2026-11-20 10:00:45', 'Africa/Nairobi'));
    ($this->opening)();
    $agreements = app(CollectionAgreementService::class);
    $plan = $agreements->createPlan($this->customer, '1000', 2, now()->addDay(), 'MONTHLY', $this->admin, notify: false);
    // Date and time received defaults to Y-m-d\TH:i, losing seconds. A form opened after the plan
    // at 10:00:45 therefore submits 10:00:00 even though the receipt is recorded after agreement.
    app(PaymentService::class)->recordAndAllocate($this->customer, null, '500', 'CASH', now()->startOfMinute(), $this->admin);

    expect($agreements->progress($plan)['paid'])->toBe('500.00');
});

it('discovery excludes payments after an explicitly requested historical plan review date', function () {
    ($this->opening)();
    $agreements = app(CollectionAgreementService::class);
    $plan = $agreements->createPlan($this->customer, '1000', 2, now()->addDay(), 'MONTHLY', $this->admin, notify: false);
    $this->travelTo(Carbon::parse('2026-11-25 10:00:00', 'Africa/Nairobi'));
    app(PaymentService::class)->recordAndAllocate($this->customer, null, '500', 'CASH', now(), $this->admin);

    expect($agreements->progress($plan, Carbon::parse('2026-11-22'))['paid'])->toBe('0.00');
});

it('discovery control preserves exact cents when a debt is divided into uneven instalments', function () {
    ($this->opening)();
    $plan = app(CollectionAgreementService::class)->createPlan($this->customer, '1000', 3, now()->addDay(), 'MONTHLY', $this->admin, notify: false);

    expect($plan->instalments()->pluck('amount')->all())->toBe(['333.33', '333.33', '333.34']);
});

it('discovery control never downgrades delivered after a later failure callback', function () {
    $message = ($this->queued)();
    ($this->send)($message);
    discoveryMessagingDelivery('DISCOVERY-1', 'Success');
    discoveryMessagingDelivery('DISCOVERY-1', 'Failed');

    expect($message->fresh()->status)->toBe(SmsMessage::DELIVERED);
});
