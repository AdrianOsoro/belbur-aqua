<?php

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\CustomerDirectory;
use App\Queries\CustomerTimeline;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Sms\PhoneNumber;
use Carbon\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-20 10:00', 'Africa/Nairobi'));
    config(['billing.reading_cutoff_day' => 1]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'Fixes', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);
    $this->customer = Customer::create(['name' => 'Mary Muigai', 'phone' => '0745436475', 'status' => 'ACTIVE']);
    $connection = Connection::create(['connection_number' => 'CON-FIX', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'zone' => 'Kikapu', 'connected_at' => '2026-01-01']);
    $this->installation = MeterInstallation::create([
        'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => '26021632', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
    ]);
});

it('finds a customer by the number on their meter', function () {
    Customer::create(['name' => 'Someone Else', 'status' => 'ACTIVE']);

    expect(app(CustomerDirectory::class)->quickSearch('26021632')->pluck('id')->all())->toBe([$this->customer->id]);
    Livewire::test('admin.customers.manage-customers')->set('search', '2602163')
        ->assertViewHas('customers', fn ($customers) => $customers->total() === 1);
});

it('keeps a typed mobile number as 07… however it was written', function () {
    Livewire::test('admin.customers.manage-customers')->call('createCustomer')
        ->set('name', 'Grace Chebet Kiprono')->set('phone', '+254 712 345 678')->call('saveCustomer')->assertHasNoErrors();

    expect(Customer::query()->where('name', 'Grace Chebet Kiprono')->value('phone'))->toBe('0712345678')
        ->and(PhoneNumber::forStorage('Office line 020 123'))->toBe('Office line 020 123')
        ->and(PhoneNumber::forStorage('  '))->toBeNull();
});

it('shows a month without a bill as no bill, not as no water used', function () {
    app(ReadingService::class)->record($this->installation, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-28'), '12', $this->admin);

    $use = collect(app(CustomerTimeline::class)->monthlyUse($this->customer))->keyBy(fn ($m) => $m['month']->format('Y-m'));
    expect($use['2026-10']['billed'])->toBeFalse()->and($use['2026-11']['billed'])->toBeTrue();

    Livewire::test('admin.customers.customer-overview', ['customerId' => $this->customer->id])
        ->assertSee('October 2026: no bill')->assertSee('November 2026: 12 cubic metres')->assertDontSee('October 2026: 0.0 cubic metres');
});

it('offers an opening balance only to a customer who has none', function () {
    Livewire::test('admin.billing.record-account-adjustment', ['customerId' => $this->customer->id])->assertSee('Opening balance');

    AccountAdjustment::create(['customer_id' => $this->customer->id, 'type' => 'OPENING_BALANCE', 'amount' => '1000.00',
        'adjustment_date' => '2026-11-19', 'reason' => 'Opening', 'created_by' => $this->admin->id]);
    Livewire::test('admin.billing.record-account-adjustment', ['customerId' => $this->customer->id])
        ->assertDontSee('<option value="OPENING_BALANCE"', false)->assertSee('Debit');
});

it('pays a balance brought forward before a newer bill dated earlier in its month', function () {
    // The imported balance is dated the cutover day (19 Nov); November's bill is dated 1 Nov, its billing month.
    $opening = AccountAdjustment::create(['customer_id' => $this->customer->id, 'type' => 'OPENING_BALANCE', 'amount' => '1000.00',
        'adjustment_date' => '2026-11-19', 'reason' => 'Opening', 'created_by' => $this->admin->id]);
    app(ReadingService::class)->record($this->installation, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-28'), '12', $this->admin);
    Bill::query()->update(['due_date' => '2026-12-05']); // both overdue now

    app(PaymentService::class)->recordAndAllocate($this->customer, null, '600.00', 'MPESA', now(), $this->admin, 'QX1FIX0001');

    expect((string) $opening->paymentAllocations()->sum('amount'))->toBe('600.00')
        ->and((string) Bill::query()->sole()->paymentAllocations()->sum('amount'))->toBe('0');
});

it('keeps every customer tab reachable on a phone, with a short name for connections', function () {
    Livewire::test('admin.billing.customer-account-detail', ['customer' => $this->customer])
        ->assertSeeHtml('<span class="md:hidden">Meters</span>')
        ->assertSeeHtml('relative ml-auto shrink-0 md:hidden');
});
