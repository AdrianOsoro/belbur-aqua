<?php

use App\Models\Activity;
use App\Models\Customer;
use App\Models\User;
use App\Services\StaffService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->create(['name' => 'Head Admin', 'role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->staff = app(StaffService::class);
});

it('serves the staff and activity pages to administrators only', function () {
    $this->get(route('admin.staff.index'))->assertOk()->assertSee('Head Admin');
    $this->get(route('admin.activity.index'))->assertOk();

    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($agent)->get(route('admin.staff.index'))->assertForbidden();
    $this->actingAs($agent)->get(route('admin.activity.index'))->assertForbidden();
});

it('adds a meter agent who can sign in straight away, and logs who did it', function () {
    Livewire::test('admin.staff.manage-staff')->call('add')
        ->set('name', 'Field Agent')->set('email', 'Agent@Example.test')->set('role', 'METER_AGENT')
        ->set('password', 'a-strong-password-1')->set('password_confirmation', 'a-strong-password-1')
        ->call('save')->assertHasNoErrors()->assertSee('Field Agent');

    $agent = User::query()->where('email', 'agent@example.test')->sole();
    expect($agent->role)->toBe('METER_AGENT')->and($agent->active)->toBeTrue()
        ->and($agent->email_verified_at)->not->toBeNull()
        ->and(Hash::check('a-strong-password-1', $agent->password))->toBeTrue();

    $entry = Activity::query()->where('subject_type', 'User')->where('subject_id', (string) $agent->id)->sole();
    expect($entry->actor_id)->toBe($this->admin->id)->and($entry->action)->toBe('created')
        ->and($entry->changes['password'])->toBe(['(hidden)', '(changed)'])
        ->and(json_encode($entry->changes))->not->toContain('a-strong-password-1');
});

it('never leaves the system without an active administrator', function () {
    expect(fn () => $this->staff->update($this->admin, $this->admin, 'Head Admin', $this->admin->email, 'METER_AGENT'))
        ->toThrow(ValidationException::class, 'your own administrator role')
        ->and(fn () => $this->staff->setActive($this->admin, $this->admin, false))
        ->toThrow(ValidationException::class, 'your own account');

    $second = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->staff->update($this->admin, $second, $second->name, $second->email, 'METER_AGENT');
    expect($second->fresh()->role)->toBe('METER_AGENT');

    // The only other admin is inactive: demoting via another admin is still refused for the last active one.
    $inactive = User::factory()->create(['role' => 'ADMIN', 'active' => false]);
    expect(fn () => $this->staff->update($inactive, $this->admin, 'x', $this->admin->email, 'METER_AGENT'))
        ->toThrow(AuthorizationException::class);
});

it('deactivates a member, signs them out, and lets them back in on reactivation', function () {
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    DB::table('sessions')->insert(['id' => 'agent-session', 'user_id' => $agent->id, 'payload' => '', 'last_activity' => time()]);

    Livewire::test('admin.staff.manage-staff')->call('setActive', $agent->id, false)->assertHasNoErrors();
    expect($agent->fresh()->active)->toBeFalse()->and(DB::table('sessions')->where('user_id', $agent->id)->exists())->toBeFalse();
    $this->actingAs($agent->fresh())->get(route('readings.record'))->assertForbidden();

    $this->actingAs($this->admin);
    Livewire::test('admin.staff.manage-staff')->call('setActive', $agent->id, true);
    expect($agent->fresh()->active)->toBeTrue();
});

it('resets a password, signs the person out everywhere and records it', function () {
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    DB::table('sessions')->insert(['id' => 'agent-session', 'user_id' => $agent->id, 'payload' => '', 'last_activity' => time()]);

    Livewire::test('admin.staff.manage-staff')->call('startReset', $agent->id)
        ->set('password', 'another-strong-pass-2')->set('password_confirmation', 'another-strong-pass-2')
        ->call('resetPassword')->assertHasNoErrors();

    expect(Hash::check('another-strong-pass-2', $agent->fresh()->password))->toBeTrue()
        ->and(DB::table('sessions')->where('user_id', $agent->id)->exists())->toBeFalse()
        ->and(Activity::query()->where('action', 'password_reset')->where('subject_id', (string) $agent->id)->exists())->toBeTrue();
});

it('logs changes to customers with before and after values, and shows them on the activity page', function () {
    $customer = Customer::create(['customer_number' => 'ACT-1', 'name' => 'Old Name', 'status' => 'ACTIVE']);
    $customer->update(['name' => 'New Name']);
    $customer->update(['updated_at' => now()->addMinute()]); // bookkeeping only: not logged

    $entries = Activity::query()->where('subject_type', 'Customer')->orderBy('id')->get();
    expect($entries->pluck('action')->all())->toBe(['created', 'updated'])
        ->and($entries[1]->changes)->toBe(['name' => ['Old Name', 'New Name']])
        ->and($entries[1]->subject_label)->toBe('ACT-1');

    Livewire::test('admin.activity.activity-log')->set('type', 'Customer')
        ->assertSee('ACT-1')->assertSee('Old Name')->assertSee('New Name')->assertSee('Head Admin');
});

it('locks every administrator row before checking the acting administrator, so two cannot deadlock', function (string $action) {
    $other = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $locks = [];
    DB::listen(function ($query) use (&$locks) {
        if (str_contains($query->sql, 'from "users"') && preg_match('/for (update|share)/', $query->sql, $m) === 1) {
            $locks[] = $m[1];
        }
    });

    match ($action) {
        'update' => $this->staff->update($other, $agent, 'Renamed Agent', $agent->email, 'METER_AGENT'),
        'deactivate' => $this->staff->setActive($other, $agent, false),
        'reset' => $this->staff->resetPassword($other, $agent, 'a-new-password-1'),
    };

    // Taking a share lock on the actor first, then asking for all administrator rows, deadlocked two
    // administrators editing staff at the same moment.
    expect($locks[0] ?? null)->toBe('update');
})->with(['update', 'deactivate', 'reset']);
