<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\CollectionsWorklist;
use App\Services\MeterReadingCorrectionService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Sms\CustomerNotifications;
use App\Sms\Messenger;
use Carbon\Carbon;

// Fixes from the fifth round of the pre-launch deep test.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['sms.paused' => false, 'sms.test_mode' => false, 'sms.send.payment_received' => false, 'billing.reading_cutoff_day' => 25,
        'billing.collections.disconnect_after_days' => 30, 'billing.collections.disconnect_min_arrears' => '1000.00', 'sms.inbound_token' => str_repeat('t', 40)]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'R3', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $n = 0;
    $this->installation = function () use (&$n): MeterInstallation {
        $n++;
        $customer = Customer::create(['customer_number' => "R5-{$n}", 'name' => "Customer {$n}", 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['connection_number' => "R5-CON-{$n}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);

        return MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "R5-M-{$n}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
    };
    $this->billOn = function (MeterInstallation $installation, string $month, string $value, string $issued): Bill {
        $now = now();
        $this->travelTo(Carbon::parse($issued.' 09:00:00', 'Africa/Nairobi'));
        $bill = app(ReadingService::class)->record($installation, Carbon::parse($month), Carbon::parse($issued), $value, $this->admin);
        $this->travelTo($now);

        return $bill;
    };
});

it('sends a flagged edited bill text when an administrator sends it on its own', function () {
    config(['sms.bill_review' => true]);
    $installation = ($this->installation)();
    $bill = ($this->billOn)($installation, '2026-10-01', '5', '2026-11-19');
    $text = SmsMessage::query()->where('subject', 'bill:'.$bill->id)->sole();
    $text->update(['body' => 'Edited: KES 500.00', 'edited_at' => now()]);
    $this->travel(1)->minutes();
    app(PaymentService::class)->recordAndAllocate($installation->connection->customer, null, '200.00', 'CASH', now(), $this->admin);

    expect(app(Messenger::class)->release([$text->fresh()], oneByOne: true))->toBe(1)
        ->and($text->fresh()->status)->not->toBe(SmsMessage::SKIPPED);
});

it('does not retry a warning the network reported blacklisted', function () {
    $customer = ($this->installation)()->connection->customer;
    $warning = SmsMessage::query()->create(['customer_id' => $customer->id, 'kind' => 'disconnection_warning', 'subject' => 'customer:'.$customer->id.':2026-10-16',
        'phone' => '254712345678', 'body' => 'old', 'status' => SmsMessage::SENT, 'provider_message_id' => 'ATX-9']);
    $this->post('/sms/delivery/'.str_repeat('t', 40), ['id' => 'ATX-9', 'status' => 'Failed', 'failureReason' => 'UserInBlacklist'])->assertOk();
    expect($warning->fresh()->status)->toBe(SmsMessage::FAILED);

    app(CustomerNotifications::class)->disconnectionWarning($customer, '1500.00', '16 Oct 2026');

    expect($warning->fresh()->status)->toBe(SmsMessage::FAILED)->and($warning->fresh()->body)->toBe('old');
});

it('offers an overdue reminder again once a missing phone is added', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    $bill = ($this->billOn)($installation, '2026-10-01', '5', '2026-11-01'); // 500 due 16 Nov
    SmsMessage::query()->create(['customer_id' => $customer->id, 'kind' => 'overdue_reminder', 'subject' => 'bill:'.$bill->id,
        'phone' => null, 'body' => 'old', 'status' => SmsMessage::SKIPPED, 'error' => 'No valid mobile number on the customer\'s account.']);
    $this->travelTo(Carbon::parse('2026-11-25 09:00:00', 'Africa/Nairobi'));

    expect(app(CollectionsWorklist::class)->dueForReminder()->pluck('id')->map(fn ($id) => (int) $id))->toContain($bill->id);
});

it('does not send a second STOP confirmation to a phone already opted out', function () {
    ($this->installation)();
    $this->post('/sms/inbound/'.str_repeat('t', 40), ['from' => '+254712345678', 'text' => 'STOP'])->assertOk();
    $this->travel(11)->minutes();
    $this->post('/sms/inbound/'.str_repeat('t', 40), ['from' => '+254712345678', 'text' => 'S.T.O.P'])->assertOk();

    expect(SmsMessage::query()->where('kind', 'self_service')->count())->toBe(1);
});

it('does not resend an older corrected text once a later correction went out', function () {
    config(['sms.bill_review' => false]);
    $installation = ($this->installation)();
    $bill = ($this->billOn)($installation, '2026-10-01', '5', '2026-11-19');
    app(MeterReadingCorrectionService::class)->correct($bill->meterReading, '4', $this->admin, 'Misread');
    $first = SmsMessage::query()->where('subject', 'like', 'bill:'.$bill->id.':corrected:%')->sole();
    $first->update(['status' => SmsMessage::FAILED]);
    app(MeterReadingCorrectionService::class)->correct($bill->meterReading->fresh(), '3', $this->admin, 'Misread again');

    app(Messenger::class)->retry($first->fresh());

    expect($first->fresh()->status)->toBe(SmsMessage::SKIPPED);
});
