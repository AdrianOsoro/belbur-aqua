<?php

use App\Http\Controllers\SmsDeliveryReportController;
use App\Models\Activity;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Models\WorkOrder;
use App\Queries\CollectionsWorklist;
use App\Services\AccountService;
use App\Services\AccountSettlementService;
use App\Services\CollectionAgreementService;
use App\Services\ConnectionChangeService;
use App\Services\PaymentReversalService;
use App\Services\PaymentService;
use App\Services\WorkOrderService;
use App\Sms\Messenger;
use App\Support\Settings;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-15 09:00:00', 'Africa/Nairobi'));
    config(['app.business_timezone' => 'Africa/Nairobi', 'sms.send.payment_received' => false,
        'billing.collections.disconnect_after_days' => 30, 'billing.collections.disconnect_min_arrears' => '1000.00']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->tariff = TariffSchedule::create(['name' => 'T', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $this->customer = Customer::create(['customer_number' => 'RF-1', 'name' => 'Review Fix', 'status' => 'ACTIVE', 'phone' => '0712000222', 'alt_phone' => '0733000444']);
    $this->connection = Connection::create(['connection_number' => 'RF-CON', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $installation = MeterInstallation::create(['connection_id' => $this->connection->id, 'meter_id' => Meter::create(['meter_number' => 'RF-M', 'status' => 'INSTALLED'])->id, 'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
    $reading = MeterReading::create(['meter_installation_id' => $installation->id, 'billing_period' => '2026-09-01', 'reading_date' => '2026-09-05', 'reading_value' => '10', 'recorded_by' => $this->admin->id]);
    $this->bill = Bill::create(['bill_number' => 'RF-B', 'connection_id' => $this->connection->id, 'meter_reading_id' => $reading->id, 'tariff_schedule_id' => $this->tariff->id,
        'billing_period' => '2026-09-01', 'previous_reading' => '0', 'current_reading' => '10', 'consumption' => '10', 'rate_per_m3' => '300',
        'consumption_charge' => '3000', 'standing_fee' => '0', 'total_charges' => '3000', 'due_date' => '2026-09-16', 'status' => 'UNPAID']);
    $this->sendToField = fn () => Livewire::test('admin.service-management.disconnections')->call('orderDisconnection', $this->connection->id);
    $this->openJobs = fn () => WorkOrder::query()->open()->where('type', 'DISCONNECTION')->count();
});

it('takes a customer off the field list when they pay up, agree a plan or are put on hold', function (string $how) {
    ($this->sendToField)();
    expect(($this->openJobs)())->toBe(1);

    match ($how) {
        'pays' => app(PaymentService::class)->recordAndAllocate($this->customer, null, '3000', 'CASH', now(), $this->admin, 'R1'),
        'plan' => app(CollectionAgreementService::class)->createPlan($this->customer, '3000', 3, Carbon::parse('2026-11-20'), 'MONTHLY', $this->admin, notify: false),
        'hold' => app(CollectionAgreementService::class)->hold($this->customer, Carbon::parse('2026-11-30'), 'Disputed bill', $this->admin),
        'writeoff' => app(AccountSettlementService::class)->writeOff($this->customer, '3000', 'Agreed settlement of old dispute', $this->admin),
    };

    expect(($this->openJobs)())->toBe(0)
        ->and(WorkOrder::query()->first())->status->toBe('CANCELLED')->outcome->toContain('No longer due');
})->with(['pays', 'plan', 'hold', 'writeoff']);

it('refuses Send to field from a page opened before the customer stopped being due', function (string $how) {
    $page = Livewire::test('admin.service-management.disconnections');
    match ($how) {
        'hold' => app(CollectionAgreementService::class)->hold($this->customer, Carbon::parse('2026-11-30'), 'Disputed bill', $this->admin),
        'pays' => app(PaymentService::class)->recordAndAllocate($this->customer, null, '3000', 'CASH', now(), $this->admin, 'R1'),
    };

    $page->call('orderDisconnection', $this->connection->id)->assertDispatched('toast', type: 'error');
    // Ticked before: no longer listed, but named, not dropped without a word.
    $page->set('selected', [(string) $this->connection->id])->call('sendSelectedToField')
        ->assertSet('successMessage', fn (string $m) => str_starts_with($m, '0 customers added') && str_contains($m, 'Not added: Review Fix is no longer due'));
    expect(WorkOrder::query()->where('type', 'DISCONNECTION')->count())->toBe(0);
})->with(['hold', 'pays']);

it('keeps a job open while the customer still owes, and leaves jobs raised by hand alone', function () {
    ($this->sendToField)();
    app(PaymentService::class)->recordAndAllocate($this->customer, null, '500', 'CASH', now(), $this->admin, 'R1');
    $manual = app(WorkOrderService::class)->create(['type' => 'DISCONNECTION', 'connection_id' => $this->connection->id, 'title' => 'Illegal bypass'], $this->admin);
    app(PaymentService::class)->recordAndAllocate($this->customer, null, '2500', 'CASH', now(), $this->admin, 'R2');

    expect($manual->fresh()->status)->toBe('OPEN')->and(($this->openJobs)())->toBe(1);
});

it('only counts a disconnection warning sent about the current debt', function () {
    SmsMessage::query()->create(['customer_id' => $this->customer->id, 'kind' => 'disconnection_warning', 'subject' => 'customer:old', 'phone' => '+254712000222', 'body' => 'old', 'status' => 'SENT', 'created_at' => CarbonImmutable::parse('2026-03-01')]);
    $row = app(CollectionsWorklist::class)->dueForDisconnection()->first();
    expect($row->warned_at)->toBeNull();

    config(['billing.collections.auto_field_after_days' => 7]);
    $this->artisan('collections:field-list')->assertSuccessful();
    expect(WorkOrder::query()->count())->toBe(0);
});

it('refuses a second refund or write-off that would pass the limit', function () {
    app(PaymentService::class)->recordAndAllocate($this->customer, null, '4000', 'CASH', now(), $this->admin, 'R1'); // KES 1,000 credit
    $settle = app(AccountSettlementService::class);
    $settle->refundCredit($this->customer, '1000', 'M-Pesa', 'QX1', 'Moving out', $this->admin);
    expect(fn () => $settle->refundCredit($this->customer, '1000', 'M-Pesa', 'QX2', 'Moving out', $this->admin))->toThrow(ValidationException::class);
    expect(app(AccountService::class)->accountBalance($this->customer))->toBe('0.00');
});

it('replies to BAL on the number that texted in', function () {
    $token = str_repeat('t', 40);
    config(['sms.inbound_token' => $token]);
    $this->post('/sms/inbound/'.$token, ['from' => '+254733000444', 'text' => 'BAL'])->assertOk();

    expect(SmsMessage::query()->where('kind', 'self_service')->value('phone'))->toBe('+254733000444');
});

it('applies a settings change to work done after it, and returns a reset setting to its default', function () {
    config(['sms.templates.payment_received' => 'Default wording']);
    Settings::save(['sms.templates.payment_received' => 'New wording'], $this->admin);
    config(['sms.templates.payment_received' => 'Stale wording held by an old worker']);

    Settings::apply();
    expect(config('sms.templates.payment_received'))->toBe('New wording');

    Settings::reset('sms.templates.payment_received', $this->admin);
    expect(config('sms.templates.payment_received'))->toBe('Default wording');
});

it('promises the default the reset really restores, not the config file\'s fallback', function () {
    // As from .env under cached config: the file's own fallback for test mode is Off.
    config(['sms.test_mode' => true]);
    Settings::save(['sms.test_mode' => false], $this->admin);
    Settings::apply();

    Livewire::actingAs($this->admin)->test('admin.settings.settings')
        ->call('confirmReset', Settings::field('sms.test_mode'))->assertSet('resetting.default', 'On')
        ->call('resetConfirmed');
    expect(config('sms.test_mode'))->toBeTrue();
});

it('leaves a void bill void when the payment on it is reversed', function () {
    $payment = app(PaymentService::class)->recordAndAllocate($this->customer, null, '3000', 'CASH', now(), $this->admin, 'R1');
    DB::table('bills')->where('id', $this->bill->id)->update(['status' => 'VOID']);

    app(PaymentReversalService::class)->reverse($payment, $this->admin, 'Entered twice');

    expect($this->bill->fresh()->status)->toBe('VOID');
});

it('records the status a connection had before it was closed', function () {
    $this->tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    app(ConnectionChangeService::class)->close($this->connection, '10', Carbon::parse('2026-11-15'), 'Moved out', $this->admin);

    $entry = Activity::query()->where('action', 'closed')->latest('id')->first();
    expect($entry->changes['status'])->toBe(['ACTIVE', 'CLOSED']);
});

it('starts the field countdown again for a customer with no mobile number when an old debt comes back', function () {
    config(['billing.collections.auto_field_after_days' => 7, 'sms.send.disconnection_warning' => true]);
    $this->customer->update(['phone' => null]);
    $this->artisan('sms:collections')->assertSuccessful();
    expect(SmsMessage::query()->where('kind', 'disconnection_warning')->where('status', SmsMessage::SKIPPED)->count())->toBe(1);
    // Paid the next day: nothing to send the crew for.
    $this->travel(1)->days();
    $payment = app(PaymentService::class)->recordAndAllocate($this->customer, null, '3000', 'CASH', now(), $this->admin, 'R1');

    // Five weeks later the payment is reversed: the old attempt no longer stands.
    $this->travelTo(Carbon::parse('2026-12-21 09:00:00', 'Africa/Nairobi'));
    app(PaymentReversalService::class)->reverse($payment, $this->admin, 'Cheque bounced');
    $this->artisan('collections:field-list')->assertSuccessful();
    expect(WorkOrder::query()->count())->toBe(0);

    // A new attempt (dated key), then the field visit a week after it, not the same morning; no attempt every day.
    $this->artisan('sms:collections')->assertSuccessful();
    $this->travel(1)->days();
    $this->artisan('sms:collections')->assertSuccessful();
    expect(SmsMessage::query()->where('kind', 'disconnection_warning')->count())->toBe(2);
    $this->artisan('collections:field-list')->assertSuccessful();
    expect(WorkOrder::query()->count())->toBe(0);
    $this->travel(7)->days();
    $this->artisan('collections:field-list')->assertSuccessful();
    expect(WorkOrder::query()->where('type', 'DISCONNECTION')->open()->count())->toBe(1);
});

it('does not reopen a field job for a customer who paid or agreed a plan', function (string $how) {
    ($this->sendToField)();
    match ($how) {
        'pays' => app(PaymentService::class)->recordAndAllocate($this->customer, null, '3000', 'CASH', now(), $this->admin, 'R1'),
        'plan' => app(CollectionAgreementService::class)->createPlan($this->customer, '3000', 3, Carbon::parse('2026-11-20'), 'MONTHLY', $this->admin, notify: false),
    };
    $job = WorkOrder::query()->sole();
    expect($job->status)->toBe('CANCELLED')
        ->and(fn () => app(WorkOrderService::class)->reopen($job, $this->admin))->toThrow(ValidationException::class, 'no longer due');
})->with(['pays', 'plan']);

it('reopens a field job cancelled by mistake while the customer is still due', function () {
    ($this->sendToField)();
    $job = WorkOrder::query()->sole();
    app(WorkOrderService::class)->cancel($job, 'Cancelled by mistake', $this->admin);

    expect(app(WorkOrderService::class)->reopen($job->fresh(), $this->admin)->status)->toBe('OPEN');
});

it('does not count a customer already on the field list as added by Send ticked to field', function () {
    $page = Livewire::test('admin.service-management.disconnections')->set('selected', [(string) $this->connection->id]);
    ($this->sendToField)();

    $page->call('sendSelectedToField')->assertSet('successMessage', fn (string $m) => str_starts_with($m, '0 customers added') && str_contains($m, '1 was already on it.'));
    expect(WorkOrder::query()->count())->toBe(1);
});

it('does not send a warning again every day to a phone that was off, and sends the crew a week later', function () {
    config(['billing.collections.auto_field_after_days' => 7, 'sms.send.disconnection_warning' => true]);
    $this->artisan('sms:collections')->assertSuccessful();
    $warning = SmsMessage::query()->where('kind', 'disconnection_warning')->sole();
    SmsDeliveryReportController::apply($warning, 'Failed', 'AbsentSubscriber');
    $sentAt = $warning->fresh()->created_at;

    foreach (range(1, 7) as $day) {
        $this->travel(1)->days();
        $this->artisan('sms:collections')->assertSuccessful();
    }
    expect(SmsMessage::query()->where('kind', 'disconnection_warning')->count())->toBe(1)
        ->and($warning->fresh())->status->toBe(SmsMessage::FAILED)->created_at->equalTo($sentAt)->toBeTrue();
    $this->artisan('collections:field-list')->assertSuccessful();
    expect(WorkOrder::query()->where('type', 'DISCONNECTION')->open()->count())->toBe(1);
});

it('sends a reminder again only when it failed on our side, not when the phone was off', function (string $reason, bool $again) {
    DB::table('bills')->where('id', $this->bill->id)->update(['due_date' => '2026-10-20']);
    SmsMessage::query()->create(['customer_id' => $this->customer->id, 'kind' => 'overdue_reminder', 'subject' => 'bill:'.$this->bill->id,
        'phone' => '+254712000222', 'body' => 'Reminder', 'status' => SmsMessage::SENT]);
    SmsDeliveryReportController::apply(SmsMessage::query()->sole(), 'Failed', $reason);

    expect(app(CollectionsWorklist::class)->dueForReminder()->pluck('id')->all())->toBe($again ? [$this->bill->id] : []);
})->with([['AbsentSubscriber', false], ['DeliveryFailure', false], ['InsufficientBalance', true]]);

it('warns a phone number added after an attempt with no number', function () {
    config(['sms.send.disconnection_warning' => true]);
    $this->customer->update(['phone' => null]);
    $this->artisan('sms:collections')->assertSuccessful();
    $this->travel(2)->days();
    $this->customer->update(['phone' => '0712000222']);
    $this->artisan('sms:collections')->assertSuccessful();

    expect(SmsMessage::query()->where('kind', 'disconnection_warning')->where('phone', '+254712000222')->exists())->toBeTrue();
});

it('leaves texts not delivered to a phone that was off out of Try failed texts again', function () {
    $make = fn (string $reason) => tap(SmsMessage::query()->create(['customer_id' => $this->customer->id, 'kind' => 'overdue_reminder', 'subject' => 'bill:'.$reason,
        'phone' => '+254712000222', 'body' => 'Reminder', 'status' => SmsMessage::SENT]), fn ($m) => SmsDeliveryReportController::apply($m, 'Failed', $reason));
    $make('AbsentSubscriber');
    $credit = $make('InsufficientBalance');

    expect(Messenger::retryableFailed()->pluck('id')->all())->toBe([$credit->id]);
});

it('sends a reminder again to a corrected number after it failed on the old one', function () {
    DB::table('bills')->where('id', $this->bill->id)->update(['due_date' => '2026-10-20']);
    $old = SmsMessage::query()->create(['customer_id' => $this->customer->id, 'kind' => 'overdue_reminder', 'subject' => 'bill:'.$this->bill->id,
        'phone' => '+254712000222', 'body' => 'Reminder', 'status' => SmsMessage::SENT]);
    SmsDeliveryReportController::apply($old, 'Failed', 'UserIsInactive');
    expect(app(CollectionsWorklist::class)->dueForReminder()->pluck('id')->all())->toBe([]);

    $this->customer->update(['phone' => '0722000333']);
    expect(app(CollectionsWorklist::class)->dueForReminder()->pluck('id')->all())->toBe([$this->bill->id]);
});

it('warns again on the thirtieth day, with no day in between when no warning stands', function () {
    config(['sms.send.disconnection_warning' => true, 'billing.collections.rewarn_after_days' => 30, 'billing.collections.auto_field_after_days' => 0]);
    $this->artisan('sms:collections')->assertSuccessful();
    SmsMessage::query()->update(['status' => SmsMessage::SENT]);

    $this->travel(29)->days();
    expect(app(CollectionsWorklist::class)->dueForDisconnection()->first()->warned_at)->not->toBeNull();
    $this->artisan('sms:collections')->assertSuccessful();
    expect(SmsMessage::query()->where('kind', 'disconnection_warning')->count())->toBe(1);

    $this->travel(1)->days();
    $this->artisan('sms:collections')->assertSuccessful();
    expect(SmsMessage::query()->where('kind', 'disconnection_warning')->count())->toBe(2);
});

it('treats a number the network cannot route to as unreachable, not to be sent again daily', function () {
    expect(Messenger::PERMANENT_FAILURES)->toContain('CouldNotRoute')->toContain('RejectedByGateway');
    $failed = SmsMessage::query()->create(['customer_id' => $this->customer->id, 'kind' => 'disconnection_warning', 'subject' => 'customer:x',
        'phone' => '+254712000222', 'body' => 'Warning', 'status' => SmsMessage::FAILED, 'error' => 'CouldNotRoute']);

    expect(Messenger::retryableFailed()->pluck('id')->all())->not->toContain($failed->id);
});

it('sends the field job a week after an evening warning, by business day', function () {
    config(['billing.collections.auto_field_after_days' => 7, 'sms.send.disconnection_warning' => true]);
    $this->travelTo(Carbon::parse('2026-11-15 23:59:00', 'Africa/Nairobi'));
    $this->artisan('sms:collections')->assertSuccessful();
    SmsMessage::query()->update(['status' => SmsMessage::SENT]);

    $this->travelTo(Carbon::parse('2026-11-22 09:30:00', 'Africa/Nairobi'));
    $this->artisan('collections:field-list')->assertSuccessful();

    expect(WorkOrder::query()->where('type', 'DISCONNECTION')->value('title'))->toContain('warned 15 Nov');
});

it('sends a failed warning again by hand days later instead of calling it out of date', function () {
    config(['sms.driver' => 'africastalking', 'sms.africastalking.api_key' => 'k', 'sms.test_mode' => false, 'sms.paused' => false]);
    Queue::fake();
    $warning = SmsMessage::query()->create(['customer_id' => $this->customer->id, 'kind' => 'disconnection_warning', 'subject' => 'customer:'.$this->customer->id.':2026-09-16',
        'phone' => '+254712000222', 'body' => 'Warning', 'status' => SmsMessage::FAILED, 'error' => 'CouldNotRoute', 'created_at' => now()->subDays(3)]);

    expect(app(Messenger::class)->retry($warning))->toBeTrue();

    // Queued, rebuilt and dated now (the field countdown runs from now), and the send job lets it go.
    $sent = $warning->fresh();
    expect($sent->status)->toBe(SmsMessage::QUEUED)
        ->and($sent->created_at->greaterThanOrEqualTo(now()->subMinute()))->toBeTrue()
        ->and(app(Messenger::class)->checkBeforeSend($sent))->toBeTrue();

    // A customer who paid since is not warned on a retry.
    $sent->update(['status' => SmsMessage::FAILED, 'error' => 'CouldNotRoute', 'created_at' => now()->subDays(3)]);
    app(PaymentService::class)->recordAndAllocate($this->customer, null, '3000', 'CASH', now(), $this->admin, 'R23-P');
    expect(app(Messenger::class)->retry($sent->fresh()))->toBeFalse()
        ->and($sent->fresh()->status)->toBe(SmsMessage::SKIPPED);
});

it('does not send a failed warning again by hand while sending is paused', function () {
    $warning = SmsMessage::query()->create(['customer_id' => $this->customer->id, 'kind' => 'disconnection_warning', 'subject' => 'customer:p',
        'phone' => '+254712000222', 'body' => 'Warning', 'status' => SmsMessage::FAILED, 'error' => 'CouldNotRoute']);
    config(['sms.paused' => true]);

    Livewire::test('admin.messages.sms-messages')->call('retry', $warning->id)->assertDispatched('toast', type: 'warning');

    expect($warning->fresh()->status)->toBe(SmsMessage::FAILED);
});

it('refuses Send again anyway while sending is paused, but lets a staff alert go', function () {
    $maybe = SmsMessage::query()->create(['customer_id' => $this->customer->id, 'kind' => 'disconnection_warning', 'subject' => 'customer:u',
        'phone' => '+254712000222', 'body' => 'Warning', 'status' => SmsMessage::UNCONFIRMED, 'attempts' => 1]);
    config(['sms.paused' => true]);

    Livewire::test('admin.messages.sms-messages')->call('sendAnyway', $maybe->id)->assertDispatched('toast', type: 'warning');

    expect($maybe->fresh()->status)->toBe(SmsMessage::UNCONFIRMED);
});

it('keeps counting a warning sent again on purpose, even stuck mid-send or parked by the pause', function () {
    config(['sms.driver' => 'africastalking', 'sms.africastalking.api_key' => 'k', 'sms.test_mode' => false, 'sms.paused' => false]);
    Queue::fake();
    // Left SENDING by a worker that died before counting the attempt, days ago.
    $stuck = SmsMessage::query()->create(['customer_id' => $this->customer->id, 'kind' => 'disconnection_warning', 'subject' => 'customer:'.$this->customer->id.':2026-09-16',
        'phone' => '+254712000222', 'body' => 'Warning', 'status' => SmsMessage::SENDING, 'attempts' => 0, 'created_at' => now()->subDays(3), 'updated_at' => now()->subDays(3)]);

    expect(app(Messenger::class)->retry($stuck, $this->admin))->toBeTrue()
        ->and($stuck->fresh()->attempts)->toBeGreaterThan(0)
        ->and(app(Messenger::class)->checkBeforeSend($stuck->fresh()))->toBeTrue();

    // Parked by the pause before it went: it still counts as the warning.
    $stuck->update(['status' => SmsMessage::PAUSED]);
    expect(app(CollectionsWorklist::class)->dueForDisconnection()->first()->warned_at)->not->toBeNull();
});

it('does not count a warning that failed and was then parked by the pause as one that reached the customer', function () {
    $warning = SmsMessage::query()->create(['customer_id' => $this->customer->id, 'kind' => 'disconnection_warning', 'subject' => 'customer:'.$this->customer->id.':2026-09-16',
        'phone' => '+254712000222', 'body' => 'Warning', 'status' => SmsMessage::PAUSED, 'attempts' => 1, 'sent_at' => null, 'error' => 'Held: sending is paused']);

    expect(app(CollectionsWorklist::class)->dueForDisconnection()->first()->warned_at)->toBeNull();

    // One the gateway took (sent_at), sent again on purpose and then parked: it still counts.
    $warning->update(['sent_at' => now()->subHour()]);
    expect(app(CollectionsWorklist::class)->dueForDisconnection()->first()->warned_at)->not->toBeNull();
});

it('dates a held warning that never went out by when it really goes', function () {
    config(['sms.driver' => 'africastalking', 'sms.africastalking.api_key' => 'k', 'sms.test_mode' => false, 'sms.paused' => false]);
    Queue::fake();
    // Busy at the gateway (an attempt, nothing sent), then held by the pause overnight.
    $warning = SmsMessage::query()->create(['customer_id' => $this->customer->id, 'kind' => 'disconnection_warning', 'subject' => 'customer:'.$this->customer->id.':2026-09-16',
        'phone' => '+254712000222', 'body' => 'Warning', 'status' => SmsMessage::PAUSED, 'attempts' => 1, 'sent_at' => null, 'created_at' => now()->subDay()]);

    app(Messenger::class)->resumePaused();

    expect($warning->fresh()->created_at->greaterThanOrEqualTo(now()->subMinute()))->toBeTrue();
});

it('keeps counting a warning whose re-send failed, but not one the network reported undelivered', function () {
    $warning = SmsMessage::query()->create(['customer_id' => $this->customer->id, 'kind' => 'disconnection_warning', 'subject' => 'customer:'.$this->customer->id.':2026-09-16',
        'phone' => '+254712000222', 'body' => 'Warning', 'status' => SmsMessage::FAILED, 'attempts' => 2, 'sent_at' => now()->subDays(2),
        'error' => 'Not enough SMS credit (InsufficientBalance)', 'created_at' => now()->subDays(2)]);
    expect(app(CollectionsWorklist::class)->dueForDisconnection()->first()->warned_at)->not->toBeNull();

    $warning->update(['error' => 'Not delivered: the phone was off or out of coverage (AbsentSubscriber)']);
    $row = app(CollectionsWorklist::class)->dueForDisconnection()->first();
    expect($row->warned_at)->toBeNull()->and($row->unreachable_at)->not->toBeNull();
});

it('still puts customers on the disconnection list while warning texts are off, by itself and by hand', function () {
    config(['billing.collections.auto_field_after_days' => 3, 'sms.send.disconnection_warning' => false]);
    ($this->sendToField)();
    expect(($this->openJobs)())->toBe(1);

    WorkOrder::query()->delete();
    $this->artisan('sms:collections')->assertSuccessful();
    $this->artisan('collections:field-list')->assertSuccessful();
    expect(WorkOrder::query()->sole()->title)->toContain('no warning text sent')
        ->and(SmsMessage::query()->where('kind', 'disconnection_warning')->whereIn('status', [SmsMessage::QUEUED, SmsMessage::SENT])->count())->toBe(0);
});

it('switches warning texts on and off from the Disconnections page, for administrators only', function () {
    config(['sms.send.disconnection_warning' => false]);
    $page = Livewire::test('admin.service-management.disconnections')->assertSee('Warning texts are off.')
        ->call('setWarningTexts', true)->assertSee('Warning texts are on.');
    expect(Settings::saved()['sms.send.disconnection_warning'])->toBeTrue();
    $page->call('setWarningTexts', false)->assertSee('Warning texts are off.');
    expect(Settings::saved()['sms.send.disconnection_warning'])->toBeFalse();

    $this->admin->update(['role' => 'METER_AGENT']);
    $page->call('setWarningTexts', true)->assertForbidden();
});
