<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\MpesaTransaction;
use App\Models\PaymentArrangement;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Models\WorkOrder;
use App\Queries\TodayChecklist;
use App\Services\AccountService;
use App\Services\ConnectionStatusService;
use App\Services\MissedReadingService;
use App\Services\PaymentService;
use App\Services\WorkOrderService;
use App\Support\Decimal;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-15 09:00:00', 'Africa/Nairobi'));
    config(['app.business_timezone' => 'Africa/Nairobi', 'sms.send.payment_received' => false, 'sms.send.missed_reading' => true,
        'billing.collections.disconnect_after_days' => 30, 'billing.collections.disconnect_min_arrears' => '1000.00',
        'billing.business.mpesa_paybill' => '522533', 'billing.business.mpesa_account' => '8104670', 'billing.business.phone' => '0720550358']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'T', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $this->customer = Customer::create(['customer_number' => 'AU-1', 'name' => 'Auto Customer', 'status' => 'ACTIVE', 'phone' => '0712000111']);
    $this->connection = Connection::create(['connection_number' => 'AU-CON', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $this->installation = MeterInstallation::create(['connection_id' => $this->connection->id, 'meter_id' => Meter::create(['meter_number' => 'AU-M', 'status' => 'INSTALLED'])->id, 'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
    $reading = MeterReading::create(['meter_installation_id' => $this->installation->id, 'billing_period' => '2026-09-01', 'reading_date' => '2026-09-05', 'reading_value' => '10', 'recorded_by' => $this->admin->id]);
    Bill::create(['bill_number' => 'AU-B', 'connection_id' => $this->connection->id, 'meter_reading_id' => $reading->id, 'tariff_schedule_id' => $tariff->id,
        'billing_period' => '2026-09-01', 'previous_reading' => '0', 'current_reading' => '10', 'consumption' => '10', 'rate_per_m3' => '200',
        'consumption_charge' => '2000', 'standing_fee' => '0', 'total_charges' => '2000', 'due_date' => '2026-09-16', 'status' => 'UNPAID']);
    $this->keys = fn () => collect(app(TodayChecklist::class)->items())->pluck('key')->all();
});

it('lists what needs the admin today, most urgent first', function () {
    MpesaTransaction::query()->create(['source' => 'C2B', 'trans_id' => 'QK00000001', 'amount' => '100', 'paid_at' => now(), 'status' => MpesaTransaction::NEEDS_REVIEW]);
    app(WorkOrderService::class)->create(['type' => 'LEAK', 'priority' => 'URGENT'], $this->admin);

    // September's round ended on 25 October and it is still open: close it.
    expect(($this->keys)())->toBe(['jobs', 'mpesa', 'disconnect', 'close']);
    $this->get(route('dashboard'))->assertOk()->assertSee('Today')->assertSee('could not be matched');
});

it('points out a disconnected customer who has paid up', function () {
    app(ConnectionStatusService::class)->disconnect($this->connection, Carbon::parse('2026-11-01'), 'Arrears', $this->admin);
    expect(($this->keys)())->not->toContain('reconnect');

    app(PaymentService::class)->recordAndAllocate($this->customer, null, '2000', 'CASH', now(), $this->admin, 'R1');
    expect(($this->keys)())->toContain('reconnect')
        ->and(app(TodayChecklist::class)->readyToReconnect()->pluck('connection_number')->all())->toBe(['AU-CON']);
});

it('texts the customer when the agent could not reach the meter, but not for a broken meter', function () {
    app(MissedReadingService::class)->report($this->installation, Carbon::parse('2026-11-01'), 'GATE_LOCKED', $this->agent);
    expect(SmsMessage::query()->where('kind', 'missed_reading')->first()->body)->toContain('The gate was locked: please let us in next time')->not->toContain('nobody home');

    app(MissedReadingService::class)->report($this->installation, Carbon::parse('2026-11-01'), 'METER_BROKEN', $this->agent);
    expect(SmsMessage::query()->where('kind', 'missed_reading')->count())->toBe(1);
});

it('puts customers on the field list a set number of days after their warning, when switched on', function () {
    SmsMessage::query()->create(['customer_id' => $this->customer->id, 'kind' => 'disconnection_warning', 'subject' => 'customer:x', 'phone' => '254712000111', 'body' => 'warn', 'status' => 'SENT', 'created_at' => CarbonImmutable::now()->subDays(8)]);

    $this->artisan('collections:field-list')->assertSuccessful();
    expect(WorkOrder::query()->count())->toBe(0);

    config(['billing.collections.auto_field_after_days' => 7]);
    $this->artisan('collections:field-list')->assertSuccessful();
    $this->artisan('collections:field-list')->assertSuccessful();
    expect(WorkOrder::query()->where('type', 'DISCONNECTION')->count())->toBe(1);
});

it('lists exactly who an alert is about, most urgent first, and links to a page filtered to them', function () {
    $other = Customer::create(['customer_number' => 'AU-2', 'name' => 'Smaller Debt', 'status' => 'ACTIVE']);
    $connection = Connection::create(['connection_number' => 'AU-CON-2', 'customer_id' => $other->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'AU-M2', 'status' => 'INSTALLED'])->id, 'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
    $reading = MeterReading::create(['meter_installation_id' => $installation->id, 'billing_period' => '2026-09-01', 'reading_date' => '2026-09-05', 'reading_value' => '6', 'recorded_by' => $this->admin->id]);
    Bill::create(['bill_number' => 'AU-B2', 'connection_id' => $connection->id, 'meter_reading_id' => $reading->id, 'tariff_schedule_id' => TariffSchedule::query()->value('id'),
        'billing_period' => '2026-09-01', 'previous_reading' => '0', 'current_reading' => '6', 'consumption' => '6', 'rate_per_m3' => '200',
        'consumption_charge' => '1200', 'standing_fee' => '0', 'total_charges' => '1200', 'due_date' => '2026-09-16', 'status' => 'UNPAID']);

    $item = collect(app(TodayChecklist::class)->items())->firstWhere('key', 'disconnect');
    expect(array_column($item['rows'], 'label'))->toBe(['Auto Customer', 'Smaller Debt'])
        ->and($item['url'])->toContain('due=unsent');

    // Once one is on the field list, the filtered page and the alert leave them out.
    Livewire::test('admin.service-management.disconnections')->call('orderDisconnection', $this->connection->id, true);
    Livewire::withQueryParams(['due' => 'unsent'])->test('admin.service-management.disconnections')
        ->assertSee('Smaller Debt')->assertDontSee('Auto Customer');
    expect(array_column(collect(app(TodayChecklist::class)->items())->firstWhere('key', 'disconnect')['rows'], 'label'))->toBe(['Smaller Debt']);

    $this->get(route('dashboard'))->assertOk()->assertSee('Show who')->assertSee('Smaller Debt');
});

it('opens a record in its own window from the full-width lists', function () {
    app(ConnectionStatusService::class)->disconnect($this->connection, Carbon::parse('2026-11-01'), 'Arrears', $this->admin);

    Livewire::test('admin.service-management.reconnections')
        ->assertSet('showDetail', false)
        ->call('selectConnection', $this->connection->id)
        ->assertSet('showDetail', true)
        ->assertSee('Charge reconnection fee')
        ->call('clearSelection')
        ->assertSet('showDetail', false)
        ->set('show', 'ready')
        ->assertDontSee('AU-CON');

    Livewire::withQueryParams(['connection' => (string) $this->connection->id])->test('admin.service-management.reconnections')->assertSet('showDetail', true);
    Livewire::test('admin.billing.tariffs')->assertSee('New tariff');
});

it('works through the disconnection list without going back to it, or disconnects ticked customers at once', function () {
    $make = function (string $n, string $amount) {
        $customer = Customer::create(['customer_number' => 'Q-'.$n, 'name' => 'Queue '.$n, 'status' => 'ACTIVE']);
        $connection = Connection::create(['connection_number' => 'Q-CON-'.$n, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
        $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'Q-M-'.$n, 'status' => 'INSTALLED'])->id, 'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
        $reading = MeterReading::create(['meter_installation_id' => $installation->id, 'billing_period' => '2026-09-01', 'reading_date' => '2026-09-05', 'reading_value' => '5', 'recorded_by' => $this->admin->id]);
        Bill::create(['bill_number' => 'Q-B-'.$n, 'connection_id' => $connection->id, 'meter_reading_id' => $reading->id, 'tariff_schedule_id' => TariffSchedule::query()->value('id'),
            'billing_period' => '2026-09-01', 'previous_reading' => '0', 'current_reading' => '5', 'consumption' => '5', 'rate_per_m3' => '200',
            'consumption_charge' => $amount, 'standing_fee' => '0', 'total_charges' => $amount, 'due_date' => '2026-09-16', 'status' => 'UNPAID']);

        return $connection;
    };
    $b = $make('B', '1500');
    $c = $make('C', '1200');
    // Order by overdue: Auto Customer (2000), Queue B (1500), Queue C (1200).

    $page = Livewire::withQueryParams(['due' => 'unsent', 'start' => '1'])->test('admin.service-management.disconnections')
        ->assertSet('selectedConnectionId', $this->connection->id)
        ->assertSee('1 of 3')
        ->call('step', 1)->assertSet('selectedConnectionId', $b->id)
        ->call('step', -1)->assertSet('selectedConnectionId', $this->connection->id)
        ->call('disconnect')
        ->assertSet('selectedConnectionId', $b->id)
        ->assertSet('showDetail', true)
        ->assertSee('Disconnected Auto Customer');
    expect($this->connection->fresh()->status)->toBe('DISCONNECTED');

    $page->call('clearSelection')->call('selectAll')->assertSet('selected', [(string) $b->id, (string) $c->id])
        ->call('reviewBulk')->assertHasNoErrors()
        ->call('disconnectSelected')
        ->assertSee('2 disconnected');
    expect($b->fresh()->status)->toBe('DISCONNECTED')->and($c->fresh()->status)->toBe('DISCONNECTED');
});

it('sends ticked customers to the field list at once', function () {
    SmsMessage::query()->create(['customer_id' => $this->customer->id, 'kind' => 'disconnection_warning', 'subject' => 'customer:x', 'phone' => '254712000111', 'body' => 'warn', 'status' => 'SENT', 'created_at' => CarbonImmutable::now()->subDay()]);
    Livewire::test('admin.service-management.disconnections')
        ->set('selected', [(string) $this->connection->id])
        ->call('sendSelectedToField')
        ->assertSee('1 customer added to the field list');
    expect(WorkOrder::query()->where('type', 'DISCONNECTION')->count())->toBe(1);
});

it('moves on to the next meter on the walk list after saving a reading', function () {
    TariffSchedule::query()->first()->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $second = Connection::create(['connection_number' => 'AU-CON-W', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    MeterInstallation::create(['connection_id' => $second->id, 'meter_id' => Meter::create(['meter_number' => 'AU-MW', 'status' => 'INSTALLED'])->id, 'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
    $this->actingAs($this->agent);

    $page = Livewire::withQueryParams(['start' => '1'])->test('meter-readings.record-reading')
        ->assertSet('selectedConnectionId', $this->connection->id)
        ->set('currentReading', '15')
        ->call('recordReading')
        ->assertHasNoErrors()
        ->assertSet('selectedConnectionId', $second->id)
        ->assertSee('Now showing the next meter on the list')
        // The figure just saved stays visible, so a typo can still be caught; the next form gets focus.
        ->assertSee('Saved 15 m³ (5.0 m³ used) for')
        ->assertDispatched('reading-form-opened')->assertDispatched('reading-saved')
        // Agents are told what a missing photo costs: the bill text waits for the office.
        ->assertSee("No photo yet: the customer's bill text will wait for the office to check this reading.", false);
});

it('moves on to the next job, the next reconnection and the next M-Pesa payment after dealing with one', function () {
    $jobs = app(WorkOrderService::class);
    $first = $jobs->create(['type' => 'LEAK', 'priority' => 'URGENT', 'title' => 'First'], $this->admin);
    $second = $jobs->create(['type' => 'LEAK', 'priority' => 'URGENT', 'title' => 'Second'], $this->admin);
    Livewire::withQueryParams(['show' => 'urgent', 'start' => '1'])->test('admin.jobs.jobs')
        ->assertSet('openId', $first->id)->assertSee('1 of 2')
        ->set('outcome', 'Fixed')->call('complete')
        ->assertSet('openId', $second->id);

    $a = MpesaTransaction::query()->create(['source' => 'C2B', 'trans_id' => 'QK00000011', 'amount' => '100', 'paid_at' => now()->subHour(), 'status' => MpesaTransaction::NEEDS_REVIEW]);
    $b = MpesaTransaction::query()->create(['source' => 'C2B', 'trans_id' => 'QK00000012', 'amount' => '100', 'paid_at' => now(), 'status' => MpesaTransaction::NEEDS_REVIEW]);
    Livewire::withQueryParams(['start' => '1'])->test('admin.payments.mpesa')
        ->assertSet('assigningId', $a->id)
        ->call('assignTo', $a->id, $this->customer->id)
        ->assertSet('assigningId', $b->id);

    app(ConnectionStatusService::class)->disconnect($this->connection, Carbon::parse('2026-11-01'), 'Arrears', $this->admin);
    Livewire::withQueryParams(['start' => '1'])->test('admin.service-management.reconnections')
        ->assertSet('selectedConnectionId', $this->connection->id)->assertSee('1 of 1');
});

it('walks the customers whose payment plan broke from the customer page', function () {
    $plan = PaymentArrangement::query()->create(['customer_id' => $this->customer->id, 'total_amount' => '2000', 'status' => 'BROKEN', 'created_by' => $this->admin->id, 'ended_at' => now(), 'end_reason' => 'Instalment missed']);
    $item = collect(app(TodayChecklist::class)->items())->firstWhere('key', 'plans');
    expect($item['rows'][0]['url'])->toContain('flag%5D=broken_plan')->and($item['url'])->toContain('flag=broken_plan');
    $this->get($item['rows'][0]['url'])->assertOk()->assertSee('Auto Customer');
});

it('goes back to the first meter still unread after reading the last one on the list', function () {
    TariffSchedule::query()->first()->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $second = Connection::create(['connection_number' => 'AU-CON-W', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    MeterInstallation::create(['connection_id' => $second->id, 'meter_id' => Meter::create(['meter_number' => 'AU-MW', 'status' => 'INSTALLED'])->id, 'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
    $this->actingAs($this->agent);

    // The last meter on the list, opened by search: the first one is still unread.
    Livewire::test('meter-readings.record-reading')->call('selectConnection', $second->id)
        ->set('currentReading', '15')->call('recordReading')->assertHasNoErrors()
        ->assertDontSee('All done')->assertSet('selectedConnectionId', $this->connection->id);
});

it('shows what a disconnected customer pays to reconnect, and takes the payment from there', function () {
    config(['billing.reconnection_automatic' => true]);
    app(ConnectionStatusService::class)->disconnect($this->connection, Carbon::parse('2026-11-01'), 'Arrears', $this->admin);
    $water = app(AccountService::class)->overdueWaterArrears($this->customer);
    $total = Decimal::add($water, Decimal::normalize((string) config('billing.reconnection_fee')));

    Livewire::test('admin.service-management.reconnections')->call('selectConnection', $this->connection->id)
        ->assertSeeInOrder(['To reconnect, the customer pays', 'KES '.Decimal::format($total), 'Overdue water bills', 'KES '.Decimal::format($water), 'Reconnection fee', 'KES 1,000.00', 'Take payment', 'the system approves the reconnection'])
        ->assertSee(route('admin.payments.record', ['customer' => $this->customer->id, 'amount' => $total]));

    // Record payment opens with the customer and that amount filled in.
    Livewire::withQueryParams(['customer' => (string) $this->customer->id, 'amount' => $total])->test('admin.payments.record-payment')
        ->assertSet('selectedCustomerId', $this->customer->id)->assertSet('amount', $total);
    Livewire::withQueryParams(['customer' => (string) $this->customer->id, 'amount' => 'lots'])->test('admin.payments.record-payment')->assertSet('amount', '');
});
