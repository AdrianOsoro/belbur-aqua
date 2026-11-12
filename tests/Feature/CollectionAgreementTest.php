<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\PaymentArrangement;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\CollectionsWorklist;
use App\Services\CollectionAgreementService;
use App\Services\PaymentService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-15 09:00:00', 'Africa/Nairobi'));
    config([
        'app.business_timezone' => 'Africa/Nairobi',
        'billing.collections.disconnect_after_days' => 30, 'billing.collections.disconnect_min_arrears' => '1000.00',
        'billing.collections.reminder_after_days' => 7, 'billing.collections.reminder_window_days' => 60,
        'sms.send.payment_received' => false, 'sms.send.arrangement_agreed' => true, 'sms.send.instalment_reminder' => true,
    ]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'T', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);

    $this->customer = Customer::create(['customer_number' => 'PLAN-1', 'name' => 'Plan Customer', 'status' => 'ACTIVE', 'phone' => '0712345678']);
    $connection = Connection::create(['connection_number' => 'PLAN-CON-1', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE']);
    $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'PLAN-M', 'status' => 'INSTALLED'])->id, 'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
    // KES 3,000 overdue since September: due for disconnection and for a reminder.
    foreach (['2026-09-01' => '1500.00', '2026-10-01' => '1500.00'] as $period => $amount) {
        $reading = MeterReading::create(['meter_installation_id' => $installation->id, 'billing_period' => $period, 'reading_date' => $period, 'reading_value' => '10', 'recorded_by' => $this->admin->id]);
        Bill::create(['bill_number' => 'B-'.$period, 'connection_id' => $connection->id, 'meter_reading_id' => $reading->id, 'tariff_schedule_id' => $tariff->id,
            'billing_period' => $period, 'previous_reading' => '0', 'current_reading' => '10', 'consumption' => '10', 'rate_per_m3' => '150',
            'consumption_charge' => $amount, 'standing_fee' => '0', 'total_charges' => $amount, 'due_date' => CarbonImmutable::parse($period)->addDays(15)->toDateString(), 'status' => 'UNPAID']);
    }
    $this->service = app(CollectionAgreementService::class);
    $this->dueIds = fn () => app(CollectionsWorklist::class)->dueForDisconnection()->pluck('id')->all();
});

it('takes a customer on a plan out of reminders and the disconnection list', function () {
    expect(($this->dueIds)())->toBe([$this->customer->id])
        ->and(app(CollectionsWorklist::class)->dueForReminder())->not->toBeEmpty();

    $plan = $this->service->createPlan($this->customer, '3000', 3, Carbon::parse('2026-11-20'), 'MONTHLY', $this->admin);

    expect($plan->instalments()->pluck('amount')->map(fn ($a) => (string) $a)->all())->toBe(['1000.00', '1000.00', '1000.00'])
        ->and($plan->instalments()->pluck('due_date')->map->toDateString()->all())->toBe(['2026-11-20', '2026-12-20', '2027-01-20'])
        ->and(($this->dueIds)())->toBe([])
        ->and(app(CollectionsWorklist::class)->dueForReminder())->toBeEmpty()
        ->and(app(CollectionsWorklist::class)->protectedCustomers()->pluck('id')->all())->toBe([$this->customer->id])
        ->and(SmsMessage::query()->where('kind', 'arrangement_agreed')->count())->toBe(1);
});

it('splits an uneven total with the last instalment taking the cents', function () {
    $plan = $this->service->createPlan($this->customer, '1000', 3, Carbon::parse('2026-11-20'), 'WEEKLY', $this->admin, notify: false);

    expect($plan->instalments()->pluck('amount')->map(fn ($a) => (string) $a)->all())->toBe(['333.33', '333.33', '333.34']);
});

it('allows one active plan and refuses past first dates', function () {
    expect(fn () => $this->service->createPlan($this->customer, '3000', 3, Carbon::parse('2026-11-01'), 'MONTHLY', $this->admin))->toThrow(ValidationException::class);
    $this->service->createPlan($this->customer, '3000', 3, Carbon::parse('2026-11-20'), 'MONTHLY', $this->admin, notify: false);
    expect(fn () => $this->service->createPlan($this->customer, '3000', 3, Carbon::parse('2026-11-20'), 'MONTHLY', $this->admin))->toThrow(ValidationException::class);
});

it('breaks a plan when an instalment is missed, returning the customer to collections', function () {
    $plan = $this->service->createPlan($this->customer, '3000', 3, Carbon::parse('2026-11-20'), 'MONTHLY', $this->admin, notify: false);

    $this->travelTo(Carbon::parse('2026-11-22 09:00', 'Africa/Nairobi'));
    expect($this->service->reviewAll())->toBe(['completed' => 0, 'broken' => 0]); // within grace

    $this->travelTo(Carbon::parse('2026-11-24 09:00', 'Africa/Nairobi'));
    expect($this->service->reviewAll())->toBe(['completed' => 0, 'broken' => 1])
        ->and($plan->fresh()->status)->toBe(PaymentArrangement::BROKEN)
        ->and(($this->dueIds)())->toBe([$this->customer->id]);
});

it('keeps a plan on track while instalments are paid, and completes it when paid off', function () {
    $plan = $this->service->createPlan($this->customer, '3000', 2, Carbon::parse('2026-11-20'), 'MONTHLY', $this->admin, notify: false);
    $pay = fn (string $amount, string $ref) => app(PaymentService::class)->recordAndAllocate($this->customer, null, $amount, 'CASH', now(), $this->admin, $ref);

    $pay('1500', 'R1');
    $this->travelTo(Carbon::parse('2026-11-25 09:00', 'Africa/Nairobi'));
    expect($this->service->reviewAll())->toBe(['completed' => 0, 'broken' => 0])
        ->and($this->service->progress($plan)['nextDue']->sequence)->toBe(2);

    $pay('1500', 'R2');
    expect($this->service->reviewAll())->toBe(['completed' => 1, 'broken' => 0])
        ->and($plan->fresh()->status)->toBe(PaymentArrangement::COMPLETED);
});

it('reminds the customer two days before an instalment, once', function () {
    $this->service->createPlan($this->customer, '3000', 3, Carbon::parse('2026-11-17'), 'MONTHLY', $this->admin, notify: false);

    expect($this->service->remindUpcoming())->toBe(1)->and($this->service->remindUpcoming())->toBe(0)
        ->and(SmsMessage::query()->where('kind', 'instalment_reminder')->count())->toBe(1);
});

it('pauses collections until a date, and lifts the pause', function () {
    $hold = $this->service->hold($this->customer, Carbon::parse('2026-11-30'), 'Disputes October bill', $this->admin);
    expect(($this->dueIds)())->toBe([]);

    $this->travelTo(Carbon::parse('2026-12-01 09:00', 'Africa/Nairobi'));
    expect(($this->dueIds)())->toBe([$this->customer->id]);

    $this->travelBack();
    $this->travelTo(Carbon::parse('2026-11-15 09:00', 'Africa/Nairobi'));
    $this->service->releaseHold($hold, $this->admin);
    expect(($this->dueIds)())->toBe([$this->customer->id]);
    expect(fn () => $this->service->hold($this->customer, Carbon::parse('2027-06-01'), 'Too long a pause', $this->admin))->toThrow(ValidationException::class);
});

it('agrees a plan and pauses collections from the customer page', function () {
    Livewire::test('admin.customers.customer-collections', ['customerId' => $this->customer->id])
        ->call('open', 'plan')
        ->assertSet('planTotal', '3000.00')
        ->set('planCount', '2')
        ->call('createPlan')
        ->assertHasNoErrors()
        ->assertSee('Payment plan')
        ->call('open', 'hold')
        ->set('holdReason', 'Meter under test')
        ->call('createHold')
        ->assertHasNoErrors()
        ->assertSee('On hold until');

    $this->get(route('admin.billing.accounts.show', $this->customer))->assertOk()->assertSee('On a payment plan');
    $this->get(route('admin.disconnections.index'))->assertOk()->assertSee('left out on purpose');
});

it('runs the daily plan review command', function () {
    $this->artisan('collections:review-plans')->assertSuccessful();
});
