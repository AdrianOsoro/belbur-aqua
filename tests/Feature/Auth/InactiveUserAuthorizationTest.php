<?php

use App\Models\Customer;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Passkey;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use ParagonIE\ConstantTime\Base64UrlSafe;

function authorizationSnapshot(string $html): string
{
    preg_match('/wire:snapshot="([^"]+)"/', $html, $matches);

    expect($matches)->toHaveKey(1);

    return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function authorizationUpdate(string $snapshot, string $method, array $updates = []): array
{
    return ['components' => [[
        'snapshot' => $snapshot,
        'updates' => $updates,
        'calls' => [['path' => '', 'method' => $method, 'params' => []]],
    ]]];
}

test('inactive sessions cannot access application or authenticated Fortify endpoints', function (string $path) {
    $user = User::factory()->create(['active' => false, 'role' => 'ADMIN']);

    $this->actingAs($user)->get($path)->assertForbidden();
})->with([
    '/dashboard', '/settings', '/settings/profile', '/settings/appearance',
    '/settings/security', '/admin/customers', '/admin/payments', '/readings',
    '/user/confirm-password', '/user/passkeys/options', '/passkeys/confirm/options',
]);

test('inactive users may still log out', function () {
    $user = User::factory()->create(['active' => false]);

    $this->actingAs($user)->post(route('logout'))->assertRedirect(route('home'));

    $this->assertGuest();
});

test('inactive users cannot authenticate with passwords or enter two factor challenges', function (bool $twoFactor) {
    $factory = User::factory();
    $user = ($twoFactor ? $factory->withTwoFactor() : $factory)->create(['active' => false]);

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
        'remember' => true,
    ])->assertSessionHasErrors('email')->assertSessionMissing('login.id');

    $this->assertGuest();
})->with([false, true]);

test('deactivation during a pending two factor challenge rejects both authentication factors without consuming recovery codes', function (array $factor) {
    $user = User::factory()->withTwoFactor()->create(['active' => true]);
    $codes = $user->two_factor_recovery_codes;

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));

    $user->update(['active' => false]);

    $this->post(route('two-factor.login.store'), $factor)
        ->assertForbidden()->assertSessionMissing('login.id')->assertSessionMissing('login.remember');

    expect($user->fresh()->two_factor_recovery_codes)->toBe($codes);
    $this->assertGuest();
})->with([
    'recovery code' => [['recovery_code' => 'recovery-code-1']],
    'authenticator code' => [['code' => '123456']],
]);

test('inactive users cannot authenticate from remember me cookies', function () {
    $user = User::factory()->create(['active' => false]);
    $guard = Auth::guard('web');
    $cookie = implode('|', [$user->id, $user->remember_token, $user->password]);

    $this->withCookie($guard->getRecallerName(), $cookie)->get('/dashboard')
        ->assertRedirect(route('login'));

    $this->assertGuest();
});

test('verified passkey login requires an active account', function (bool $active) {
    $user = User::factory()->create(['active' => $active]);
    $passkey = new Passkey;
    $passkey->setRelation('user', $user);

    // Exercise the real HTTP controller and login authorization, not WebAuthn cryptography.
    $this->mock(VerifyPasskey::class)->shouldReceive('__invoke')->once()->andReturn($passkey);
    $this->get(route('passkey.login-options'))->assertOk();

    $response = $this->postJson(route('passkey.login'), [
        'credential' => [
            'id' => 'dGVzdA',
            'rawId' => 'dGVzdA',
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded(json_encode([
                    'type' => 'webauthn.get', 'challenge' => 'dGVzdA', 'origin' => config('app.url'),
                ])),
                'authenticatorData' => base64_encode(str_repeat("\0", 37)),
                'signature' => 'dGVzdA',
                'userHandle' => null,
            ],
        ],
    ]);

    if ($active) {
        $response->assertSuccessful();
        $this->assertAuthenticatedAs($user);
    } else {
        $response->assertUnprocessable();
        $this->assertGuest();
    }
})->with([false, true]);

test('Livewire HTTP updates enforce authorization revocation before customer writes', function (array $revocation) {
    $user = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $page = $this->actingAs($user)->get('/admin/customers')->assertOk();
    $snapshot = authorizationSnapshot($page->getContent());
    $endpoint = app(HandleRequests::class)->getUpdateUri();

    $this->withHeader('X-Livewire', 'true')->postJson($endpoint, authorizationUpdate($snapshot, 'createCustomer'))
        ->assertOk();

    $count = Customer::count();
    $user->update($revocation);

    // Separate HTTP requests share the application in Laravel tests, unlike PHP-FPM.
    app('livewire')->flushState();
    $this->postJson($endpoint, authorizationUpdate($snapshot, 'saveCustomer', [
        'name' => 'Unauthorized customer', 'phone' => '', 'status' => 'ACTIVE',
    ]))->assertForbidden();

    expect(Customer::count())->toBe($count);
})->with([
    'role revoked' => [['role' => 'METER_AGENT']],
    'account deactivated' => [['active' => false]],
]);

test('Livewire HTTP updates reject deactivation before settings writes', function () {
    $user = User::factory()->create(['active' => true]);
    $page = $this->actingAs($user)->get('/settings/profile')->assertOk();
    $snapshot = authorizationSnapshot($page->getContent());
    $user->update(['active' => false]);

    $this->withHeader('X-Livewire', 'true')->postJson(
        app(HandleRequests::class)->getUpdateUri(),
        authorizationUpdate($snapshot, 'updateProfileInformation', ['name' => 'Unauthorized change']),
    )->assertForbidden();

    expect($user->fresh()->name)->toBe($user->name);
});
