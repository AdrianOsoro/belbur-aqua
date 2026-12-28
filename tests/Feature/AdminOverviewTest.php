<?php

use App\Models\BackupReport;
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
use App\Models\WorkOrder;
use App\Queries\CustomerSnapshot;
use App\Queries\RecentlyDone;
use App\Queries\TodayChecklist;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Support\ActivityPresenter;
use App\Support\MaskedMoney;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-11 09:00:00', 'Africa/Nairobi'));
    // These tests are about what is shown, not the reading convention: read the current month (reading day the 1st).
    config(['billing.reading_cutoff_day' => 1]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Overview', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);

    $this->install = function (string $suffix, string $name): MeterInstallation {
        $customer = Customer::create(['customer_number' => "CUS-OV{$suffix}", 'name' => $name, 'status' => 'ACTIVE']);
        $connection = Connection::create(['connection_number' => "CON-OV{$suffix}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'zone' => 'East', 'connected_at' => '2026-01-01']);

        return MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "M-OV{$suffix}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
        ]);
    };
});

it('shows this month\'s progress and the work still to do', function () {
    $read = ($this->install)('1', 'Read This Month');
    $unread = ($this->install)('2', 'Still To Read');
    $late = ($this->install)('3', 'Late Payer');
    $readings = app(ReadingService::class);
    config(['billing.collections.disconnect_min_arrears' => '500.00']);
    // September bill for the late payer (10 m³ = 600.00) is long overdue.
    $readings->record($late, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), '10', $this->admin);
    Bill::query()->whereDate('billing_period', '2026-09-01')->update(['due_date' => '2026-09-16']); // as if issued 1 Sep
    // November: one meter read and billed (20 m³ = 1,100.00); the other two still to read.
    $readings->record($read, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-10'), '20', $this->admin);
    app(PaymentService::class)->recordAndAllocate($read->connection->customer, null, '250.00', 'CASH', now(), $this->admin);

    $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()
        ->assertSeeInOrder(['Overview', 'Wednesday 11 November', 'Needs you today', 'Done for you', 'Collections', 'How much of each bill is paid', 'Customers overdue', 'Meters read'])
        ->assertSeeInOrder(['1', 'Customer over 30 days late', 'Review'])
        // What was saved today, whoever did it.
        ->assertSeeInOrder(['Done for you', '1 cash or bank payment recorded', 'Today', 'Collections'])->assertSee('2 meters read')
        // November's bills (1,100): the 250 went to them, and they are not due yet.
        ->assertSee('September 0%, November 23% so far')
        ->assertSeeInOrder(['23%', 'of Nov paid', 'Money received', 'KES 250', 'Still owed', 'KES 1,450'])
        ->assertSeeInOrder(['Customers overdue', '1', 'customer', '0 disconnected', '0 under 30 days', '1 for 30 days or more', 'Meters read', 'November', '1', 'of 3', '33%', '2 still to read']);
});

it('gives meter agents the walk list of meters still to read and the usual water use for a meter', function () {
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $read = ($this->install)('1', 'Already Read');
    $unread = ($this->install)('2', 'Next Stop');
    $readings = app(ReadingService::class);
    $readings->record($unread, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), '10', $this->admin);
    $readings->record($unread, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'), '30', $this->admin);
    $readings->record($read, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-10'), '5', $this->admin);

    $this->actingAs($agent);
    Livewire\Livewire::test('meter-readings.record-reading')
        ->assertSee('Still to read for November')->assertSee('Next Stop')->assertDontSee('Already Read')
        ->call('selectConnection', $unread->connection_id)
        ->assertViewHas('typicalUse', '15.0000')
        ->assertViewHas('previousReading', '30.0000')
        ->assertSee('Water used since last bill');
});

it('counts only unpaid and part-paid bills as overdue', function () {
    $readings = app(ReadingService::class);
    $partPaid = ($this->install)('4', 'Part Payer');
    $void = ($this->install)('5', 'Voided Bill');
    $readings->record($partPaid, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), '10', $this->admin);
    $readings->record($void, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), '10', $this->admin);
    Bill::query()->whereDate('billing_period', '2026-09-01')->update(['due_date' => '2026-09-16']); // as if issued 1 Sep
    app(PaymentService::class)->recordAndAllocate($partPaid->connection->customer, null, '100.00', 'CASH', now(), $this->admin);
    Bill::query()->where('connection_id', $void->connection_id)->update(['status' => 'VOID']);

    expect(app(CustomerSnapshot::class)->for($void->connection->customer)['overdue'])->toBe('0.00')
        ->and(app(CustomerSnapshot::class)->for($partPaid->connection->customer)['overdue'])->toBe('500.00');
});

it('hides money amounts behind the eye button until the administrator shows them, and remembers the choice', function () {
    $late = ($this->install)('1', 'Late Payer');
    app(ReadingService::class)->record($late, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), '10', $this->admin);
    Bill::query()->update(['due_date' => '2026-09-16']);

    // Hidden by default: the body class masks every amount, and each amount carries its masked twin.
    $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()
        ->assertSee('class="ba-admin ba-amounts-hidden"', false)
        ->assertSee('Show amounts')
        ->assertSee('<span data-money-value>KES 600</span><span data-money-mask="KES"></span>', false);

    $this->postJson(route('preferences.amounts'), ['hidden' => false])->assertNoContent();
    expect($this->admin->fresh()->hide_amounts)->toBeFalse();
    $this->get(route('dashboard'))->assertOk()->assertSee('class="ba-admin"', false);

    $this->postJson(route('preferences.amounts'), ['hidden' => true])->assertNoContent();
    expect($this->admin->fresh()->hide_amounts)->toBeTrue();
});

it('keeps the amounts preference to administrators', function () {
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);

    $this->actingAs($agent)->postJson(route('preferences.amounts'), ['hidden' => false])->assertForbidden();
    expect($agent->fresh()->hide_amounts)->toBeTrue();
});

it('hides amounts written into the Today list behind the eye button too', function () {
    expect((string) MaskedMoney::html('KES 76,453.59 cash <b>received</b>, and KES 500 more'))
        ->toBe('<span class="whitespace-nowrap tabular-nums"><span data-money-value>KES 76,453.59</span><span data-money-mask="KES"></span></span> cash &lt;b&gt;received&lt;/b&gt;, and <span class="whitespace-nowrap tabular-nums"><span data-money-value>KES 500</span><span data-money-mask="KES"></span></span> more');
});

it('keeps server, backup and cash notices off the overview\'s Today list, which still has the day\'s business', function () {
    $payer = ($this->install)('1', 'Cash Payer');
    app(PaymentService::class)->recordAndAllocate($payer->connection->customer, null, '6000.00', 'CASH', now(), $this->admin);
    $checklist = app(TodayChecklist::class);

    expect(array_column($checklist->items(), 'key'))->toContain('cash')
        ->and(array_column($checklist->forOverview(), 'key'))->not->toContain('cash');
    foreach ($checklist->forOverview() as $item) {
        expect(in_array($item['key'], TodayChecklist::NOT_ON_OVERVIEW, true) || str_starts_with($item['key'], 'system-'))->toBeFalse();
    }
    $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->assertDontSee('cash received is not recorded as banked');
});

it('shows five things at most until asked for the rest, most urgent first', function () {
    $late = ($this->install)('1', 'Late Payer');
    app(ReadingService::class)->record($late, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), '10', $this->admin);
    Bill::query()->update(['due_date' => '2026-09-16']);
    config(['billing.business.phone' => null, 'billing.collections.disconnect_min_arrears' => '500.00']);
    $text = ['customer_id' => $late->connection->customer_id, 'kind' => 'manual', 'phone' => '+254712000111', 'body' => 'Hello'];
    SmsMessage::query()->create($text + ['status' => SmsMessage::PAUSED]);
    SmsMessage::query()->create($text + ['status' => SmsMessage::FAILED, 'error' => 'Phone off']);
    WorkOrder::query()->create(['type' => 'LEAK', 'status' => 'OPEN', 'priority' => 'URGENT', 'title' => 'Burst pipe', 'source' => 'staff', 'created_by' => $this->admin->id]);
    MpesaTransaction::query()->create(['source' => 'STATEMENT', 'trans_id' => 'SYNOV00001', 'amount' => '100', 'paid_at' => now(), 'status' => MpesaTransaction::NEEDS_REVIEW]);

    $items = app(TodayChecklist::class)->forOverview();
    expect(count($items))->toBeGreaterThan(5)
        ->and(array_column($items, 'tone'))->toBe(collect($items)->pluck('tone')->sortBy(fn ($tone) => array_search($tone, ['red', 'amber', 'green', 'blue'], true))->values()->all());
    $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()
        ->assertSeeInOrder(['Urgent or late job', 'Customer over 30 days late', 'Show '.(count($items) - 5).' more'])
        ->assertSee('Bills and texts are missing')->assertSee('M-Pesa payment to match')->assertSee('Text not delivered');
});

it('says so when nothing is waiting', function () {
    config(['billing.business.phone' => '0712000000', 'billing.mpesa.paybill' => '123456']);
    expect(array_column(app(TodayChecklist::class)->forOverview(), 'key'))->toBe([]);

    $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->assertSee('Nothing needs you today.')->assertSee('Nothing in the last week.')->assertSee('No bills yet.')->assertSee('No water bills are overdue.')->assertSee('No meters to read yet.');
});

it('lists what was finished lately by its Nairobi day, latest first, without what was taken back', function () {
    $installation = ($this->install)('1', 'Paying Customer');
    $customer = $installation->connection->customer;
    $pay = fn (string $method, string $at) => app(PaymentService::class)->recordAndAllocate($customer, null, '100.00', $method, Carbon::parse($at, 'Africa/Nairobi'), $this->admin, $method === 'MPESA' ? 'SYN'.strtoupper(Str::random(7)) : null);
    $this->travelTo(Carbon::parse('2026-11-10 23:30', 'Africa/Nairobi'));
    $pay('CASH', '2026-11-10 23:30');
    expect(array_column(app(RecentlyDone::class)->latest(), 'text'))->toBe(['1 cash or bank payment recorded']);

    // Half past midnight in Nairobi is still yesterday in UTC.
    $this->travelTo(Carbon::parse('2026-11-11 00:30', 'Africa/Nairobi'));
    expect(app(RecentlyDone::class)->latest()[0]['when'])->toBe('Yesterday');
    $pay('MPESA', '2026-11-11 00:30');
    $pay('MPESA', '2026-11-11 00:30');
    $this->travelTo(Carbon::parse('2026-11-11 01:00', 'Africa/Nairobi'));
    BackupReport::query()->create(['kind' => BackupReport::BACKUP, 'status' => BackupReport::OK, 'source' => 'test', 'started_at' => now(), 'finished_at' => now()]);
    $this->travelTo(Carbon::parse('2026-11-11 08:00', 'Africa/Nairobi'));
    WorkOrder::query()->create(['type' => 'LEAK', 'status' => 'DONE', 'priority' => 'NORMAL', 'title' => 'Leak', 'source' => 'staff', 'created_by' => $this->admin->id, 'completed_at' => now()]);
    expect(array_column(app(RecentlyDone::class)->latest(), 'text'))->toBe(['1 job finished', 'Records backed up', '2 M-Pesa payments recorded'])
        ->and(array_column(app(RecentlyDone::class)->latest(5), 'when'))->toBe(['Today', 'Today', 'Today', 'Yesterday']);

    $this->travelTo(Carbon::parse('2026-11-11 09:00', 'Africa/Nairobi'));
    app(ReadingService::class)->record($installation, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-11'), '20', $this->admin);
    Payment::query()->where('method', 'MPESA')->update(['reversed_at' => now(), 'reversed_by' => $this->admin->id, 'reversal_reason' => 'Entered twice']);
    expect(array_column(app(RecentlyDone::class)->latest(), 'text'))->toBe(['1 meter read', '1 job finished', 'Records backed up'])
        ->and(app(RecentlyDone::class)->latest(2))->toHaveCount(2);

    // A week later only the last seven days are left.
    $this->travelTo(Carbon::parse('2026-11-17 09:00', 'Africa/Nairobi'));
    expect(app(RecentlyDone::class)->latest()[0])->toMatchArray(['text' => '1 meter read', 'when' => 'Wednesday']);
    $this->travelTo(Carbon::parse('2026-11-18 09:00', 'Africa/Nairobi'));
    expect(app(RecentlyDone::class)->latest())->toBe([]);
});

it('lists unusual bills while their texts wait, and not once they are sent', function () {
    $installation = ($this->install)('1', 'High User');
    app(ReadingService::class)->record($installation, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-10'), '90', $this->admin);
    $bill = Bill::query()->sole();
    DB::table('bill_reviews')->insert(['billing_period' => '2026-11-01', 'bills_reviewed' => 1, 'flagged' => 1, 'reviewed_at' => now()]);
    DB::table('bill_review_findings')->insert(['billing_period' => '2026-11-01', 'bill_id' => $bill->id, 'connection_id' => $bill->connection_id, 'rank' => 1, 'at_stake' => '10', 'consumption' => $bill->consumption, 'total_charges' => $bill->total_charges, 'reasons' => '[]']);
    SmsMessage::query()->where('subject_id', $bill->id)->delete();
    $text = SmsMessage::query()->create(['customer_id' => $installation->connection->customer_id, 'kind' => 'bill_issued', 'subject' => 'bill:'.$bill->id, 'phone' => '+254712000111', 'body' => 'Bill', 'status' => SmsMessage::HELD]);
    config(['billing.bill_review_binary' => '/bin/true']);
    $unusual = fn () => collect(app(TodayChecklist::class)->forOverview())->firstWhere('key', 'unusual-bills');

    expect(array_column(app(RecentlyDone::class)->latest(), 'text'))->toContain('1 bill checked');
    expect($unusual())->toMatchArray(['count' => 1, 'short' => 'Bill that looks unusual', 'verb' => 'Check'])->and($unusual()['url'])->toContain('month=2026-11');
    $text->update(['status' => SmsMessage::SENT]);
    expect($unusual())->toBeNull();
});

it('hides amounts written into message texts and the activity log with the eye button', function () {
    expect((string) ActivityPresenter::html('amount', '1500.00'))->toBe('<span data-money-value>1,500.00</span><span data-money-mask="KES"></span>')
        ->and((string) ActivityPresenter::html('meter_number', '24080402'))->toBe('24080402')
        ->and((string) ActivityPresenter::html('reason', '<b>Wrong</b> KES 50.00'))->toContain('&lt;b&gt;Wrong&lt;/b&gt;')->toContain('data-money-value>KES 50.00<');
});
