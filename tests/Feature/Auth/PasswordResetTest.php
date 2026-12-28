<?php

use App\Actions\Fortify\ResetUserPassword;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::resetPasswords());
});

test('reset password link screen can be rendered', function () {
    $response = $this->get(route('password.request'));

    $response->assertOk();
});

test('reset password link can be requested', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.request'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class);
});

test('reset password screen can be rendered', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.request'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
        $response = $this->get(route('password.reset', $notification->token));

        $response->assertOk();

        return true;
    });
});

test('password can be reset with valid token', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.request'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
        $response = $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login', absolute: false));

        return true;
    });
});

test('says to ask an administrator instead of promising an email while email is not set up', function () {
    config(['monitoring.expected' => true, 'mail.default' => 'log']);
    $this->get(route('password.request'))->assertOk()->assertSee('Password reset emails are not set up yet')->assertDontSee('Email password reset link');

    config(['mail.default' => 'smtp']);
    $this->get(route('password.request'))->assertOk()->assertSee('Email password reset link');
});

test('a password reset signs out every other place the account was signed in', function () {
    config(['session.driver' => 'database']);
    $user = User::factory()->create();
    $other = User::factory()->create();
    foreach ([$user, $other] as $i => $who) {
        DB::table('sessions')->insert(['id' => 'open-'.$i, 'user_id' => $who->id, 'payload' => '', 'last_activity' => time()]);
    }

    app(ResetUserPassword::class)->reset($user, ['password' => 'A-new-Passw0rd-2026', 'password_confirmation' => 'A-new-Passw0rd-2026']);

    expect(DB::table('sessions')->pluck('user_id')->all())->toBe([$other->id])->and($user->fresh()->remember_token)->toBeNull();
});
