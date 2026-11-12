<?php

use App\Models\Activity;
use App\Models\Customer;
use App\Models\User;
use App\Services\PaymentReversalService;
use App\Services\PaymentService;
use App\Support\Settings;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Livewire\Livewire;

// Small figures that were wrong or misleading on screen.

beforeEach(function () {
    // Late evening in Nairobi: already the next day in Australia, so a device clock would be off by a day.
    $this->travelTo(Carbon::parse('2026-11-12 23:30:00', 'Africa/Nairobi'));
    config(['sms.send.payment_received' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
});

it('dates the page header by the business day and tells the browser to use Kenyan time', function () {
    $this->get(route('admin.backups.index'))->assertOk()
        ->assertSee('<time id="ba-local-date">12 Nov 2026</time>', escape: false)
        ->assertSee("timeZone: 'Africa\\/Nairobi'", escape: false);
});

it('does not log a settings change when nothing changed', function () {
    config(['sms.low_balance' => '500']);

    expect(Settings::save(['sms.low_balance' => '500.00', 'sms.paused' => false], $this->admin))->toBe([])
        ->and(Activity::query()->where('action', 'setting changed')->count())->toBe(0);
    expect(Settings::save(['sms.low_balance' => '750'], $this->admin))->toBe(['sms.low_balance']);
});

it('separates reversed money from payments moved to another account on the cash-up', function () {
    $customer = Customer::create(['customer_number' => 'SF-1', 'name' => 'Cash Customer', 'status' => 'ACTIVE']);
    $other = Customer::create(['customer_number' => 'SF-2', 'name' => 'Right Customer', 'status' => 'ACTIVE']);
    $pay = fn (string $amount, string $ref) => app(PaymentService::class)->recordAndAllocate($customer, null, $amount, 'CASH', CarbonImmutable::parse('2026-11-12 09:00', 'Africa/Nairobi'), $this->admin, $ref);
    app(PaymentReversalService::class)->reverse($pay('300', 'R1'), $this->admin, 'Counterfeit note');
    app(PaymentReversalService::class)->transfer($pay('400', 'R2'), $other, $this->admin, 'Wrong account');

    Livewire::test('admin.reports.cash-up')
        ->assertSeeText('more moved to another account (not money out)')
        ->assertSeeText('reversed today');
});

it('records each sign-in for the Staff page', function () {
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true, 'last_login_at' => null]);

    event(new Login('web', $agent, false));

    expect($agent->fresh()->last_login_at?->timezone('Africa/Nairobi')->format('Y-m-d H:i'))->toBe('2026-11-12 23:30');
    $this->get(route('admin.staff.index'))->assertSee('12 Nov 2026 23:30');
});
