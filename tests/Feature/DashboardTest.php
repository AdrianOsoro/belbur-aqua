<?php

use App\Models\User;

test('guests are redirected to the login page', function () {
    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('login'));
});

test('administrators see the overview dashboard', function () {
    $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'active' => true]));

    $this->get(route('dashboard'))->assertOk()->assertSee('Overview');
});

test('meter agents go straight to recording readings', function () {
    $this->actingAs(User::factory()->create(['role' => 'METER_AGENT', 'active' => true]));

    $this->get(route('dashboard'))->assertRedirect(route('readings.record'));
    $this->get(route('readings.record'))->assertOk()->assertSee('Record Reading')->assertDontSee('Dashboard');
});
