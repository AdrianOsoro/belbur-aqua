<?php

use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::view('dashboard', 'dashboard')->name('dashboard');
});

Route::middleware([
    'auth',
    'role:ADMIN,METER_AGENT',
])->group(function () {

    Route::livewire(
        '/readings',
        'meter-readings.record-reading'
    )->name('readings.record');

});

require __DIR__.'/settings.php';
