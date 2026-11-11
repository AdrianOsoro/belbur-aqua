<?php

use App\Models\User;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::middleware(['web', 'auth', 'ability:manage'])
        ->get('/test-admin-only', fn () => 'Admin Area');

    Route::middleware(['web', 'auth', 'ability:record-readings'])
        ->get('/test-meter-readings', fn () => 'Meter Readings');
});

it('allows an admin into the admin area', function () {
    $admin = User::factory()->create([
        'role' => 'ADMIN',
        'active' => true,
    ]);

    $this->actingAs($admin)
        ->get('/test-admin-only')
        ->assertOk();
});

it('blocks a meter agent from the admin area', function () {
    $agent = User::factory()->create([
        'role' => 'METER_AGENT',
        'active' => true,
    ]);

    $this->actingAs($agent)
        ->get('/test-admin-only')
        ->assertForbidden();
});

it('allows a meter agent into the reading area', function () {
    $agent = User::factory()->create([
        'role' => 'METER_AGENT',
        'active' => true,
    ]);

    $this->actingAs($agent)
        ->get('/test-meter-readings')
        ->assertOk();
});

it('blocks inactive users', function () {
    $user = User::factory()->create([
        'role' => 'METER_AGENT',
        'active' => false,
    ]);

    $this->actingAs($user)
        ->get('/test-meter-readings')
        ->assertForbidden();
});
