<?php

use App\Models\User;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;

test('profile page is displayed', function () {
    $this->actingAs($user = User::factory()->create());

    $this->get(route('profile.edit'))->assertOk();
});

test('profile information can be updated', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.profile')
        ->set('name', 'Test User')
        ->set('email', 'test@example.com')
        ->set('current_password', 'password')
        ->call('updateProfileInformation');

    $response->assertHasNoErrors()->assertSet('current_password', '');

    $user->refresh();

    expect($user->name)->toEqual('Test User');
    expect($user->email)->toEqual('test@example.com');
    expect($user->email_verified_at)->toBeNull();
});

test('email changes require the correct current password', function (string $password, string $rule) {
    $user = User::factory()->create();
    $originalName = $user->name;
    $originalEmail = $user->email;
    $verifiedAt = $user->email_verified_at;

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

    Livewire::test('pages::settings.profile')
        ->set('name', 'Unauthorized change')
        ->set('email', 'changed@example.com')
        ->set('current_password', $password)
        ->call('updateProfileInformation')
        ->assertHasErrors(['current_password' => $rule])
        ->assertSet('current_password', '');

    $user->refresh();

    expect($user->name)->toBe($originalName);
    expect($user->email)->toBe($originalEmail);
    expect($user->email_verified_at)->toEqual($verifiedAt);
})->with([
    'missing password' => ['', 'required'],
    'incorrect password' => ['wrong-password', 'current_password'],
]);

test('profile validation failures clear the current password', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    Livewire::test('pages::settings.profile')
        ->set('email', 'invalid-email')
        ->set('current_password', 'password')
        ->call('updateProfileInformation')
        ->assertHasErrors(['email'])
        ->assertSet('current_password', '');

    expect($user->fresh()->email)->toBe($user->email);
});

test('signed Livewire HTTP email updates enforce the current password check', function (string $password, bool $authorized) {
    $user = User::factory()->create();
    $originalName = $user->name;
    $originalEmail = $user->email;
    $verifiedAt = $user->email_verified_at;
    $page = $this->actingAs($user)->get(route('profile.edit'))->assertOk();

    preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
    expect($matches)->toHaveKey(1);

    $response = $this->withHeader('X-Livewire', 'true')->postJson(
        app(HandleRequests::class)->getUpdateUri(),
        ['components' => [[
            'snapshot' => html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'updates' => [
                'name' => 'Changed name',
                'email' => 'changed@example.com',
                'current_password' => $password,
            ],
            'calls' => [['path' => '', 'method' => 'updateProfileInformation', 'params' => []]],
        ]]],
    )->assertOk();

    $snapshot = json_decode($response->json('components.0.snapshot'), true, flags: JSON_THROW_ON_ERROR);
    expect($snapshot['data']['current_password'])->toBe('');

    $user->refresh();

    expect($user->name)->toBe($authorized ? 'Changed name' : $originalName);
    expect($user->email)->toBe($authorized ? 'changed@example.com' : $originalEmail);
    expect($user->email_verified_at)->toEqual($authorized ? null : $verifiedAt);
})->with([
    'missing password' => ['', false],
    'incorrect password' => ['wrong-password', false],
    'correct password' => ['password', true],
]);

test('email verification status is unchanged when email address is unchanged', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.profile')
        ->set('name', 'Test User')
        ->set('email', $user->email)
        ->call('updateProfileInformation');

    $response->assertHasNoErrors();

    $user->refresh();

    expect($user->name)->toBe('Test User');
    expect($user->email_verified_at)->not->toBeNull();
});

test('user can delete their account', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser');

    $response
        ->assertHasNoErrors()
        ->assertRedirect('/');

    expect($user->fresh())->toBeNull();
    expect(auth()->check())->toBeFalse();
});

test('correct password must be provided to delete account', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'wrong-password')
        ->call('deleteUser');

    $response->assertHasErrors(['password']);

    expect($user->fresh())->not->toBeNull();
});
