<?php

use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::view('dashboard', 'dashboard')->name('dashboard');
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
        '/payments',
        'admin.payments.record-payment'
    )->name('payments.record');

    Route::livewire(
        '/customers',
        'admin.customers.manage-customers'
    )->name('customers.index');

    Route::livewire(
        '/billing/accounts',
        'admin.billing.customer-account'
    )->name('billing.accounts');

    Route::livewire(
        '/readings/corrections',
        'admin.readings.correct-reading'
    )->name('readings.corrections');

});

require __DIR__.'/settings.php';