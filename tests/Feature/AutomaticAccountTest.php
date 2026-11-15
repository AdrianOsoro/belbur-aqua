<?php

use App\Models\User;
use App\Services\StaffService;
use App\Support\Staff;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * The automatic account (Staff::automatic) runs M-Pesa recording, reconnections and recurring jobs as an
 * administrator. It is found by its is_system flag, never by email, and nobody can sign in as it or change it.
 */

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => Staff::ADMIN, 'active' => true]);
});

it('creates the automatic account once and finds it by its flag', function () {
    $system = Staff::automatic();

    expect($system->is_system)->toBeTrue()->and($system->role)->toBe(Staff::ADMIN)
        ->and($system->email)->toBe(config('mpesa.c2b.system_user_email'))
        ->and(Staff::automatic()->id)->toBe($system->id)
        ->and(User::query()->where('is_system', true)->count())->toBe(1);
});

it('never treats a member of staff who took the automatic address as the automatic account', function () {
    $agent = User::factory()->create(['role' => Staff::METER_AGENT, 'email' => config('mpesa.c2b.system_user_email')]);

    $system = Staff::automatic();

    expect($system->id)->not->toBe($agent->id)->and($system->is_system)->toBeTrue()
        ->and($agent->fresh()->is_system)->toBeFalse();
});

it('refuses the reserved .invalid addresses on the profile and staff pages', function () {
    $this->actingAs($this->admin);
    Livewire::test('pages::settings.profile')->set('email', 'mpesa-automatic@belbur.invalid')->set('current_password', 'password')
        ->call('updateProfileInformation')->assertHasErrors(['email']);
    Livewire::test('admin.staff.manage-staff')->call('add')
        ->set('name', 'Field Agent')->set('email', 'someone@belbur.INVALID')->set('role', Staff::METER_AGENT)
        ->set('password', 'a-strong-password-1')->set('password_confirmation', 'a-strong-password-1')
        ->call('save')->assertHasErrors(['email']);
});

it('cannot be signed in to or sent a password reset link', function () {
    Notification::fake();
    $system = Staff::automatic();
    $system->forceFill(['password' => 'known-password-123'])->save();

    $this->post(route('login.store'), ['email' => $system->email, 'password' => 'known-password-123']);
    $this->assertGuest();

    $this->post(route('password.request'), ['email' => $system->email]);
    Notification::assertNothingSent();
});

it('cannot be edited, deactivated or reset from the staff page, where it is not listed', function () {
    $system = Staff::automatic();
    $staff = app(StaffService::class);

    expect(fn () => $staff->update($this->admin, $system, 'Renamed', 'new@example.test', Staff::ADMIN))->toThrow(ValidationException::class)
        ->and(fn () => $staff->setActive($this->admin, $system, false))->toThrow(ValidationException::class)
        ->and(fn () => $staff->resetPassword($this->admin, $system, 'a-new-password-1'))->toThrow(ValidationException::class);

    $this->actingAs($this->admin)->get(route('admin.staff.index'))->assertOk()->assertDontSee('Automatic (system)');
});
