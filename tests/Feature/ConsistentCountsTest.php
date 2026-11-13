<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\ServiceFee;
use App\Models\User;
use App\Queries\AdminOverview;
use App\Queries\CustomerDirectory;
use App\Queries\TodayChecklist;
use App\Services\AccountService;
use App\Support\AdminNavigation;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

// The same thing is counted the same way everywhere: the dashboard, Customers, Reconnections and the menu.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-12 09:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    // Disconnected and owing nothing but a new-service fee: paid up for water, so ready to reconnect.
    $this->feeOnly = Customer::create(['customer_number' => 'CC-1', 'name' => 'Fee Only', 'status' => 'ACTIVE']);
    $connection = Connection::create(['connection_number' => 'CC-CON-1', 'customer_id' => $this->feeOnly->id, 'status' => 'DISCONNECTED']);
    ServiceFee::create(['connection_id' => $connection->id, 'standard_fee' => '3000.00', 'piping_fee' => '500.00', 'assessed_at' => '2026-10-01', 'created_by' => $this->admin->id]);
    // A closed account with a disconnected connection: not a disconnected customer.
    $closed = Customer::create(['customer_number' => 'CC-2', 'name' => 'Moved Away', 'status' => 'INACTIVE']);
    Connection::create(['connection_number' => 'CC-CON-2', 'customer_id' => $closed->id, 'status' => 'DISCONNECTED']);
});

it('treats new-service fees as not water debt when deciding who is ready to reconnect', function () {
    expect(app(AccountService::class)->accountBalance($this->feeOnly))->toBe('3500.00')
        ->and(app(AccountService::class)->waterArrearsFor([$this->feeOnly->id])->all())->toBe([$this->feeOnly->id => '0.00'])
        ->and(app(AccountService::class)->waterArrears($this->feeOnly))->toBe('0.00');

    Livewire::test('admin.service-management.reconnections')
        ->assertViewHas('counts', fn ($counts) => $counts['ready'] === 1)
        ->assertSee('Overdue water bills')->assertSee('Paid up')->assertSeeText('Account balance')->assertSee('3,500.00')->assertSeeText('incl. fees');

    expect(app(TodayChecklist::class)->readyToReconnect()->pluck('customer_id')->all())->toBe([$this->feeOnly->id]);
});

it('counts disconnected customers the same on the dashboard and Customers page', function () {
    expect(app(AdminOverview::class)->data()['disconnected'])->toBe(1);

    $this->get(route('admin.customers.index'))->assertOk();
    expect(app(CustomerDirectory::class)->stats()['disconnected'] ?? null)->toBe(1);
});

it('explains what a menu badge adds up', function () {
    Cache::put('admin-navigation-badges', ['admin.disconnections.index' => 28, 'admin.reconnections.index' => 3]);

    expect(AdminNavigation::badges()['admin.disconnections.index'])->toBe(31)
        ->and(AdminNavigation::badgeTitles()['admin.disconnections.index'])->toBe('28 Disconnections, 3 Reconnections');
});
