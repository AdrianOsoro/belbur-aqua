<?php

use App\Models\BillingPeriod;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\User;
use App\Queries\CashUp;
use App\Services\AccountAdjustmentService;
use App\Services\CashDepositService;
use App\Services\PaymentReversalService;
use App\Services\PaymentService;
use App\Services\ServiceFeeService;
use App\Support\BusinessDate;
use Carbon\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

// The small points of the December 2026 audit ("Later" in its report).

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->customer = Customer::create(['customer_number' => 'SML-1', 'name' => 'Small Points', 'status' => 'ACTIVE', 'phone' => '0712345678']);
    $this->actingAs($this->admin);
});

it('refuses an adjustment, a fee and a deposit dated in a closed month, and repeats an adjustment saved before it closed', function () {
    $connection = Connection::create(['connection_number' => 'SML-CON-1', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $october = Carbon::parse('2026-10-15');
    $key = (string) Str::uuid();
    $adjust = fn (?string $key) => app(AccountAdjustmentService::class)->record($this->customer, 'DEBIT_ADJUSTMENT', '100.00', $october, $this->admin, 'Meter seal', operationKey: $key);
    $saved = $adjust($key);
    BillingPeriod::query()->updateOrCreate(['period' => '2026-10-01'], ['status' => 'CLOSED']);

    expect($adjust($key)->id)->toBe($saved->id)
        ->and(fn () => $adjust((string) Str::uuid()))->toThrow(ValidationException::class, 'October 2026 is closed')
        ->and(fn () => app(ServiceFeeService::class)->create($connection, '1000', '0', $october, $this->admin))->toThrow(ValidationException::class, 'October 2026 is closed')
        ->and(fn () => app(CashDepositService::class)->record($october, '100', 'SLIP-1', $this->admin))->toThrow(ValidationException::class, 'October 2026 is closed');
});

it('counts today\'s money on Record payment as Cash-up does, also after reversing an older payment', function () {
    $payments = app(PaymentService::class);
    $old = $payments->recordAndAllocate($this->customer, null, '1000.00', 'CASH', now()->subDay(), $this->admin);
    $payments->recordAndAllocate($this->customer, null, '300.00', 'CASH', now(), $this->admin);
    $payments->recordAndAllocate($this->customer, null, '250.00', 'BANK', now(), $this->admin, 'SLIP-9');
    app(PaymentReversalService::class)->reverse($old, $this->admin, 'Wrong amount typed');

    $page = Livewire::test('admin.payments.record-payment');
    expect($page->viewData('todayTotals')->total)->toBe('-450.00')
        ->and($page->viewData('todayTotals')->total)->toBe(app(CashUp::class)->day(BusinessDate::today())['total'])
        ->and($page->viewData('todayByMethod')->all())->toBe(['BANK' => '250.00', 'CASH' => '-700.00']);
});

it('saves only the details the customer form has, and wants a plain number for the first reading', function () {
    $form = Livewire::test('admin.customers.manage-customers')->call('editCustomer', $this->customer->id)
        ->set('details.customer_number', 'STOLEN-1')->set('details.email', 'a@example.com')->call('saveCustomer')->assertHasNoErrors();
    expect($this->customer->fresh()->customer_number)->toBe('SML-1')->and($this->customer->fresh()->email)->toBe('a@example.com');

    $form->call('createCustomer')->set('name', 'New Person')->set('phone', '0722000001')->set('newConnection.meterNumber', 'SML-M-1');
    foreach (['1e3', '100000000', '1.23456', '-1'] as $reading) {
        $form->set('newConnection.initialReading', $reading)->call('saveCustomer')->assertHasErrors('newConnection.initialReading');
    }
    $form->set('newConnection.initialReading', '25.5')->call('saveCustomer')->assertHasNoErrors();
});

it('answers "Forgot password" the same for a stranger, a member of staff and one asking twice', function () {
    Notification::fake();
    auth()->logout();
    $answers = array_map(fn (string $email) => $this->from('/forgot-password')->post('/forgot-password', ['email' => $email])
        ->assertRedirect('/forgot-password')->assertSessionHasNoErrors()->getSession()->get('status'), ['nobody@example.com', $this->admin->email, $this->admin->email]);
    expect(array_unique($answers))->toHaveCount(1)->and($answers[0])->not->toBeEmpty();
    Notification::assertCount(1);
});

it('asks for the password again before the Security page\'s buttons work, once its confirmation has run out', function () {
    $this->admin->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_recovery_codes' => encrypt('["old"]'), 'two_factor_confirmed_at' => now()])->save();
    session(['auth.password_confirmed_at' => now()->subHours(4)->getTimestamp()]);
    Livewire::test('pages::settings.security')->call('disable')->assertRedirect(route('password.confirm'));
    Livewire::test('pages::settings.two-factor.recovery-codes')->call('regenerateRecoveryCodes')->assertRedirect(route('password.confirm'));
    expect($this->admin->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue()
        ->and(decrypt($this->admin->fresh()->two_factor_recovery_codes))->toBe('["old"]')
        ->and(session('url.intended'))->toBe(route('security.edit'));

    session(['auth.password_confirmed_at' => now()->getTimestamp()]);
    Livewire::test('pages::settings.security')->call('disable')->assertNoRedirect();
    expect($this->admin->fresh()->hasEnabledTwoFactorAuthentication())->toBeFalse();
});

it('checks on every request to an administrator\'s component that an administrator is asking', function () {
    foreach (glob(resource_path('views/components/admin/*/⚡*.blade.php')) ?: [] as $file) {
        $code = (string) file_get_contents($file);
        if (str_contains($code, 'extends CustomerEditingComponent')) {
            continue; // its parent's
        }
        expect(preg_match('/function boot\(.*?\n    \}/s', $code, $boot))->toBe(1, basename($file).' has no boot()')
            ->and($boot[0])->toMatch('/Gate::allows\(|\$this->administrator\(\)/');
    }
});
