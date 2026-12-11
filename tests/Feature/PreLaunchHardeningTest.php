<?php

use App\Models\Customer;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustHosts;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'active' => true]));
    $this->customer = Customer::create(['customer_number' => 'LCK-1', 'name' => 'Shown Customer', 'status' => 'ACTIVE']);
    $this->other = Customer::create(['customer_number' => 'LCK-2', 'name' => 'Other Customer', 'status' => 'ACTIVE']);
});

// (Review before launch: these account screens left customerId open, so a tampered request could act on a
// different customer from the one on screen. The other customer screens already locked it.)
it('refuses a request that swaps the customer on an account screen', function (string $component) {
    Livewire::test($component, ['customerId' => $this->customer->id])->set('customerId', $this->other->id);
})->with([
    'admin.billing.account-bills',
    'admin.billing.account-payments',
    'admin.billing.account-statement',
    'admin.billing.account-summary',
    'admin.billing.record-account-adjustment',
    'admin.customers.customer-collections',
])->throws(CannotUpdateLockedPropertyException::class);

// (Review before launch: with no trusted hosts, a password reset asked for with a made-up Host header mailed a
// link to that host, carrying the reset token.)
it('answers only for the application URL host', function () {
    expect(app(Kernel::class)->hasMiddleware(TrustHosts::class))->toBeTrue();

    $patterns = (new TrustHosts(app()))->hosts();
    $matches = fn (string $host) => collect($patterns)->contains(fn (string $pattern) => preg_match('{'.$pattern.'}i', $host) === 1);

    expect($matches((string) parse_url((string) config('app.url'), PHP_URL_HOST)))->toBeTrue()
        ->and($matches('attacker.example'))->toBeFalse();
});
