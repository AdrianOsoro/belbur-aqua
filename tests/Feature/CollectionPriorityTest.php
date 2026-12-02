<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\CollectionPriorityService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

// Who to call first among the customers due for disconnection (collection-priority from belbur-aqua-rust).

beforeEach(function () {
    config(['sms.send.payment_received' => false, 'sms.send.bill_issued' => false, 'billing.reading_cutoff_day' => 25,
        'billing.collections.disconnect_after_days' => 30, 'billing.collections.disconnect_min_arrears' => '1000.00']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'T', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $make = function (string $n): MeterInstallation {
        $customer = Customer::create(['customer_number' => "CP-{$n}", 'name' => "Priority {$n}", 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['connection_number' => "CP-CON-{$n}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);

        return MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "CP-M-{$n}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
    };
    $this->stopped = $make('1');
    $this->payer = $make('2');
    // Bills of 1,000 for August to October, each made at month end (due 15 days later).
    foreach (['2026-08' => '10', '2026-09' => '20', '2026-10' => '30'] as $month => $value) {
        $this->travelTo(Carbon::parse($month.'-28 09:00', 'Africa/Nairobi'));
        foreach ([$this->stopped, $this->payer] as $meter) {
            app(ReadingService::class)->record($meter, Carbon::parse($month.'-01'), Carbon::parse($month.'-28'), $value, $this->admin);
        }
    }
    // The payer paid August's bill on time and October's after it was made; September is still owed.
    $payerCustomer = $this->payer->connection->customer;
    $august = Bill::query()->where('connection_id', $this->payer->connection_id)->whereDate('billing_period', '2026-08-01')->sole();
    app(PaymentService::class)->recordAndAllocate($payerCustomer, $august, '1000.00', 'CASH', Carbon::parse('2026-09-05 10:00', 'Africa/Nairobi'), $this->admin);
    $october = Bill::query()->where('connection_id', $this->payer->connection_id)->whereDate('billing_period', '2026-10-01')->sole();
    $this->travelTo(Carbon::parse('2026-11-05 11:00', 'Africa/Nairobi'));
    app(PaymentService::class)->recordAndAllocate($payerCustomer, $october, '1000.00', 'CASH', Carbon::parse('2026-11-05 10:00', 'Africa/Nairobi'), $this->admin);
    $this->travelTo(Carbon::parse('2026-12-02 09:00', 'Africa/Nairobi'));
});

it('sends only payment behaviour of the customers due, never their names', function () {
    $export = app(CollectionPriorityService::class)->export();
    $byId = collect($export['customers'])->keyBy('customer_id');
    $stopped = $byId[$this->stopped->connection->customer_id];
    $payer = $byId[$this->payer->connection->customer_id];

    expect($export['today'])->toBe('2026-12-02')
        ->and($stopped['payments'])->toBe([])
        ->and(collect($stopped['bills'])->pluck('paid_on')->all())->toBe([null, null, null])
        ->and($payer['payments'])->toBe(['2026-09-05', '2026-11-05'])
        ->and(collect($payer['bills'])->pluck('paid_on')->all())->toBe(['2026-09-05', null, '2026-11-05'])
        ->and(json_encode($export))->not->toContain('Priority 1')->not->toContain('0712345678');
});

it('offers who to call first once worked out, showing the reasons', function () {
    $component = Livewire::actingAs($this->admin)->test('admin.service-management.disconnections');
    $component->assertDontSee('Who to call first');

    app(CollectionPriorityService::class)->keep([
        ['customer_id' => $this->payer->connection->customer_id, 'score' => 0, 'reasons' => ['Paid on time on 5 of the last 6 bills: a reminder may be enough.']],
        ['customer_id' => $this->stopped->connection->customer_id, 'score' => 30, 'reasons' => ['No payment in the last 12 months.']],
    ]);

    Livewire::actingAs($this->admin)->test('admin.service-management.disconnections')
        ->assertSee('Who to call first')
        ->set('dueOrder', 'priority')
        ->assertSeeInOrder(['Priority 1', 'No payment in the last 12 months.', 'Priority 2', 'a reminder may be enough']);
});

it('does nothing, and says so, while collection-priority is not installed', function () {
    config(['billing.collection_priority_binary' => '/nonexistent/collection-priority']);
    $this->artisan('collections:prioritise')->expectsOutputToContain('collection-priority is not installed')->assertSuccessful();
});

it('orders the list each morning with the real collection-priority', function () {
    $binary = getenv('COLLECTION_PRIORITY_BINARY');
    if ($binary === false || ! is_executable($binary)) {
        $this->markTestSkipped('COLLECTION_PRIORITY_BINARY is not set to a built collection-priority.');
    }
    config(['billing.collection_priority_binary' => $binary]);

    $this->artisan('collections:prioritise')->expectsOutputToContain('Who to call first: 2 customers ordered.')->assertSuccessful();

    $rows = DB::table('collection_priorities')->orderByDesc('score')->get();
    expect($rows->pluck('customer_id')->all())->toBe([$this->stopped->connection->customer_id, $this->payer->connection->customer_id])
        ->and(json_decode($rows[0]->reasons, true))->toContain('No payment in the last 12 months.')
        ->and(json_decode($rows[0]->reasons, true))->toContain('Owed more at the end of each of the last three months.');
});
