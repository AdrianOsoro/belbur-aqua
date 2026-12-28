<?php

use App\Models\Activity;
use App\Models\BillingPeriod;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\ReadingService;
use App\Services\WorkOrderService;
use App\Support\ActivityPresenter;
use App\Support\Decimal;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

// Wording office staff read, and small display polish.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-12 10:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
});

it('never tells staff to read developer files', function () {
    config(['sms.driver' => 'log', 'backup.report_token' => null]);

    foreach (['admin.messages.index', 'admin.payments.mpesa', 'admin.backups.index'] as $route) {
        $this->get(route($route))->assertOk()->assertDontSee('DEPLOYMENT.md')->assertDontSee('BACKUP_REPORT_TOKEN');
    }
    $this->get(route('admin.messages.index'))->assertSee('Ask your system administrator');
});

it('shows activity in plain words, on the business clock', function (string $field, mixed $value, string $shown) {
    expect(ActivityPresenter::value($field, $value))->toBe($shown);
})->with([
    'role code' => ['role', 'METER_AGENT', 'Meter agent'],
    'status code' => ['status', 'DISCONNECTED', 'Disconnected'],
    'category code' => ['tariff_category', 'COMMERCIAL', 'Commercial'],
    'meter number untouched' => ['meter_number', 'MTR004', 'MTR004'],
    'empty' => ['phone', null, '—'],
    'yes/no' => ['sms_opt_out', true, 'yes'],
    'UTC moment in Nairobi time' => ['closed_at', '2026-11-12 01:59:24', '12 Nov 2026 04:59'],
    'calendar date' => ['connected_at', '2026-01-05', '5 Jan 2026'],
]);

it('labels fields and settings in words, and hides email verification noise', function () {
    expect(ActivityPresenter::field('sms.low_balance'))->toBe('Warn when SMS credit falls below (KES)')
        ->and(ActivityPresenter::field('tariff_category'))->toBe('Tariff category');

    Activity::query()->create(['actor_id' => $this->admin->id, 'action' => 'updated', 'subject_type' => 'User', 'subject_id' => '9',
        'changes' => ['role' => ['ADMIN', 'METER_AGENT'], 'email_verified_at' => [null, '2026-11-12 01:59:24']]]);

    $this->get(route('admin.activity.index'))->assertOk()
        ->assertSee('Meter agent')->assertDontSee('METER_AGENT')->assertDontSee('Email Verified At')->assertDontSee('Email verified at');
});

it('offers no dark mode, and calls the account pages "Your account"', function () {
    $this->get('/settings/appearance')->assertNotFound();
    $this->get(route('profile.edit'))->assertOk()->assertSee('Your account')->assertDontSee('settings/appearance')
        ->assertSee("window.localStorage.setItem('flux.appearance', 'light')", escape: false);
});

it('uses one name for the new connections page', function () {
    $this->get(route('admin.service-fees.index'))->assertOk()->assertSee('New connections')->assertDontSee('New service fees');
});

it('marks estimated readings and closed months on the corrections list', function () {
    $tariff = TariffSchedule::create(['name' => 'Polish', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);
    $customer = Customer::create(['customer_number' => 'WP-1', 'name' => 'Polish Customer', 'status' => 'ACTIVE']);
    $connection = Connection::create(['connection_number' => 'WP-CON-1', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'WP-M-1', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
    app(ReadingService::class)->record($installation, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-20'), '10', $this->admin);
    MeterReading::query()->update(['is_estimated' => true]);
    BillingPeriod::query()->updateOrCreate(['period' => '2026-09-01'], ['status' => 'CLOSED', 'closed_at' => now()]);

    Livewire::test('admin.readings.correct-reading')->assertSee('Estimated')->assertSee('Month closed');
});

it('shows quantities and tariff bands the way people write them', function () {
    expect(Decimal::quantity('22107.0000'))->toBe('22,107')
        ->and(Decimal::quantity('0.1000'))->toBe('0.1')
        ->and(Decimal::quantity('44.4665'))->toBe('44.4665')
        ->and(TariffSchedule::bandLimit('3.9999'))->toBe('under 4 m³')
        ->and(TariffSchedule::bandLimit('20.9999'))->toBe('under 21 m³')
        ->and(TariffSchedule::bandLimit('9.5'))->toBe('up to 9.5 m³');
});

it('lets any active staff member raise a field job, but not a deactivated account', function () {
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $gone = User::factory()->create(['role' => 'ADMIN', 'active' => false]);

    expect(app(WorkOrderService::class)->raise('test:1', ['type' => 'METER_FAULT', 'title' => 'Dial broken'], $agent)->exists)->toBeTrue()
        ->and(fn () => app(WorkOrderService::class)->raise('test:2', ['type' => 'METER_FAULT', 'title' => 'x'], $gone))->toThrow(AuthorizationException::class);
});

it('says why a single meter could not be estimated where the admin is looking', function () {
    $customer = Customer::create(['customer_number' => 'WP-2', 'name' => 'No History', 'status' => 'ACTIVE']);
    $connection = Connection::create(['connection_number' => 'WP-CON-2', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'WP-M-2', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);

    Livewire::test('admin.billing.billing-run')->set('month', '2026-10')->call('askEstimate', $connection->id)->call('confirmEstimate')
        ->assertHasErrors('estimate')
        ->assertDispatched('toast', type: 'error', message: 'Not estimated: No bill from an actual reading yet, so there is nothing to base an estimate on.');
});

it('leaves empty fields and internal numbers out of what a new record says in the activity log', function () {
    expect(ActivityPresenter::noise('notes', null))->toBeTrue()
        ->and(ActivityPresenter::noise('expense_category_id', 8))->toBeTrue()
        ->and(ActivityPresenter::noise('recorded_by', 1))->toBeTrue()
        ->and(ActivityPresenter::noise('amount', '0.00'))->toBeFalse()
        ->and(ActivityPresenter::noise('paid_by', 'MPESA'))->toBeFalse()
        ->and(ActivityPresenter::value('paid_by', 'MPESA'))->toBe('M-Pesa');
});

it('opens Who owes when a Financial reports link names a tab that does not exist', function () {
    Livewire::withQueryParams(['tab' => 'billing'])->test('admin.reports.finance')
        ->assertSet('tab', 'aged')->assertSee('Unpaid charges by how long they are overdue');
});

it('shows the message tiles that matter, and the others only when they hold something', function () {
    Livewire::test('admin.messages.sms-messages')
        ->assertSeeHtml('$set(\'status\', \'SENT\')')->assertSeeHtml('$set(\'status\', \'FAILED\')')
        ->assertDontSeeHtml('$set(\'status\', \'PAUSED\')');
});
