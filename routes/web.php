<?php

use App\Queries\AdminOverview;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    // Meter agents only record readings, so they go straight to that screen.
    Route::get('dashboard', fn (AdminOverview $overview) => request()->user()->role === 'ADMIN'
        ? view('dashboard', $overview->data())
        : redirect()->route('readings.record')
    )->name('dashboard');
});

/*
|--------------------------------------------------------------------------
| Meter operations
|--------------------------------------------------------------------------
|
| Both Admin and Meter Agent can record meter readings.
|
*/

Route::middleware([
    'auth',
    'role:ADMIN,METER_AGENT',
])->group(function () {

    Route::livewire(
        '/readings',
        'meter-readings.record-reading'
    )->name('readings.record');
});

/*
|--------------------------------------------------------------------------
| Admin operations
|--------------------------------------------------------------------------
|
| Only administrators can access billing, payments, customers,
| meters, reports, settings, etc.
|
*/

Route::middleware([
    'auth',
    'role:ADMIN',
])->prefix('admin')->name('admin.')->group(function () {

    Route::livewire(
        '/reports/data-health',
        'admin.reports.data-health'
    )->name('reports.data-health');

    Route::livewire(
        '/payments',
        'admin.payments.record-payment'
    )->name('payments.record');

    Route::livewire(
        '/customers/cutover',
        'admin.customers.cutover'
    )->name('customers.cutover');

    Route::livewire(
        '/customers/import',
        'admin.customers.import-customers'
    )->name('customers.import');

    Route::livewire(
        '/customers',
        'admin.customers.manage-customers'
    )->name('customers.index');

    Route::livewire(
        '/billing/accounts',
        'admin.billing.customer-account'
    )->name('billing.accounts');

    Route::livewire(
        '/billing/accounts/{customer}',
        'admin.billing.customer-account-detail'
    )->name('billing.accounts.show');

    Route::livewire(
        '/readings/corrections',
        'admin.readings.correct-reading'
    )->name('readings.corrections');

    Route::livewire(
        '/service-management/new-service-fees',
        'admin.service-management.new-service-fees'
    )->name('service-fees.index');

    Route::livewire(
        '/service-management/disconnections',
        'admin.service-management.disconnections'
    )->name('disconnections.index');

    Route::livewire(
        '/service-management/reconnections',
        'admin.service-management.reconnections'
    )->name('reconnections.index');

    Route::livewire(
        '/billing/run',
        'admin.billing.billing-run'
    )->name('billing.run');

    Route::livewire(
        '/billing/tariffs',
        'admin.billing.tariffs'
    )->name('billing.tariffs');

});

require __DIR__.'/settings.php';
