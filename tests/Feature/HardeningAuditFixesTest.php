<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

// Fixes from the launch audit: sign-in and permission hardening.

it('signs out other devices and "remember me" cookies when you change your own password', function () {
    config(['session.driver' => 'database']);
    $user = User::factory()->create(['role' => 'ADMIN', 'active' => true, 'remember_token' => 'old-remember-token']);
    DB::table('sessions')->insert(['id' => 'other-device-session', 'user_id' => $user->id, 'ip_address' => '10.0.0.1', 'user_agent' => 'Phone', 'payload' => '', 'last_activity' => time()]);
    $this->actingAs($user);

    Livewire::test('pages::settings.security')
        ->set('current_password', 'password')->set('password', 'new-password')->set('password_confirmation', 'new-password')
        ->call('updatePassword')->assertHasNoErrors();

    expect(DB::table('sessions')->where('id', 'other-device-session')->exists())->toBeFalse()
        ->and($user->fresh()->remember_token)->not->toBe('old-remember-token');
});

it('refuses a login with a list for the email instead of failing with a server error', function () {
    $this->post(route('login.store'), ['email' => ['a@example.com', 'b@example.com'], 'password' => 'x'])
        ->assertSessionHasErrors('email');
});

it('keeps the meter agent out of office components even when mounted directly', function (string $component) {
    $this->actingAs(User::factory()->create(['role' => 'METER_AGENT', 'active' => true]));

    Livewire::test($component)->assertForbidden();
})->with(['admin.reports.water-statistics', 'admin.billing.tariffs', 'admin.billing.billing-run', 'admin.payments.record-payment', 'admin.customers.cutover']);
