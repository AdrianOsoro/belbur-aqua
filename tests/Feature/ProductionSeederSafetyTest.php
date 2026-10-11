<?php

use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoBillingSeeder;
use Database\Seeders\DemoCustomerSeeder;
use Database\Seeders\DemoMeterSeeder;
use Database\Seeders\DemoPaymentSeeder;
use Database\Seeders\DemoServiceFeeSeeder;
use Database\Seeders\DevelopmentDataSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

function setProductionSeederEnvironment(string $key, ?string $value): void
{
    if ($value === null) {
        unset($_ENV[$key], $_SERVER[$key]);
        putenv($key);

        return;
    }

    $_ENV[$key] = $_SERVER[$key] = $value;
    putenv($key.'='.$value);
}

beforeEach(function () {
    $this->adminSeederEnvironment = [];

    foreach (['BELBUR_ADMIN_EMAIL', 'BELBUR_ADMIN_NAME', 'BELBUR_ADMIN_PASSWORD'] as $key) {
        $this->adminSeederEnvironment[$key] = [
            'env' => $_ENV[$key] ?? null,
            'server' => $_SERVER[$key] ?? null,
            'process' => getenv($key),
        ];
    }

    setProductionSeederEnvironment('BELBUR_ADMIN_EMAIL', 'seed-admin@example.com');
    setProductionSeederEnvironment('BELBUR_ADMIN_NAME', 'Seed Administrator');
    setProductionSeederEnvironment('BELBUR_ADMIN_PASSWORD', 'Initial-secure-password-42!');

    $this->app['env'] = 'production';
    config(['app.env' => 'production', 'hashing.driver' => 'bcrypt']);
});

afterEach(function () {
    foreach ($this->adminSeederEnvironment as $key => $original) {
        setProductionSeederEnvironment($key, null);

        if ($original['env'] !== null) {
            $_ENV[$key] = $original['env'];
        }

        if ($original['server'] !== null) {
            $_SERVER[$key] = $original['server'];
        }

        if ($original['process'] !== false) {
            putenv($key.'='.$original['process']);
        }
    }
});

it('blocks unsafe seeders in production before database access', function (string $seeder) {
    DB::shouldReceive('connection')->never();
    DB::shouldReceive('transaction')->never();

    expect(fn () => (new $seeder)->run())
        ->toThrow(RuntimeException::class, class_basename($seeder).' cannot');
})->with([
    DatabaseSeeder::class,
    DevelopmentDataSeeder::class,
    DemoBillingSeeder::class,
    DemoCustomerSeeder::class,
    DemoMeterSeeder::class,
    DemoPaymentSeeder::class,
    DemoServiceFeeSeeder::class,
]);

it('does not let force bypass the default production guard', function () {
    expect(fn () => Artisan::call('db:seed', ['--force' => true]))
        ->toThrow(RuntimeException::class, 'DatabaseSeeder cannot create test users in production.');

    $this->assertDatabaseCount('users', 0);
});

it('rejects invalid administrator environment values before hashing or database access', function (string $key, ?string $value) {
    setProductionSeederEnvironment($key, $value);

    DB::shouldReceive('connection')->never();
    Hash::shouldReceive('make')->never();

    try {
        (new AdminUserSeeder)->run();
        $this->fail('Expected invalid administrator configuration to be rejected.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toContain('BELBUR_ADMIN');

        if ($value !== null && trim($value) !== '') {
            expect($exception->getMessage())->not->toContain($value);
        }

        expect($exception->getMessage())->not->toContain('Initial-secure-password-42!');
    }
})->with([
    'missing email' => ['BELBUR_ADMIN_EMAIL', null],
    'empty email' => ['BELBUR_ADMIN_EMAIL', ''],
    'invalid email' => ['BELBUR_ADMIN_EMAIL', 'invalid-email-value'],
    'boolean email' => ['BELBUR_ADMIN_EMAIL', '(true)'],
    'oversized email' => ['BELBUR_ADMIN_EMAIL', str_repeat('a', 250).'@example.com'],
    'missing password' => ['BELBUR_ADMIN_PASSWORD', null],
    'empty password' => ['BELBUR_ADMIN_PASSWORD', ''],
    'blank password' => ['BELBUR_ADMIN_PASSWORD', str_repeat(' ', 12)],
    'weak password' => ['BELBUR_ADMIN_PASSWORD', 'short-value'],
    'boolean password' => ['BELBUR_ADMIN_PASSWORD', '(false)'],
    'oversized bcrypt password' => ['BELBUR_ADMIN_PASSWORD', str_repeat('p', 73)],
    'oversized multibyte bcrypt password' => ['BELBUR_ADMIN_PASSWORD', str_repeat('é', 37)],
    'blank name' => ['BELBUR_ADMIN_NAME', '   '],
    'boolean name' => ['BELBUR_ADMIN_NAME', '(true)'],
    'oversized name' => ['BELBUR_ADMIN_NAME', str_repeat('n', 256)],
]);

it('creates a verified active administrator with hashed credentials in production', function () {
    Artisan::call('db:seed', ['--class' => AdminUserSeeder::class, '--force' => true]);

    $admin = User::query()->sole();

    expect($admin->email)->toBe('seed-admin@example.com')
        ->and($admin->name)->toBe('Seed Administrator')
        ->and($admin->role)->toBe('ADMIN')
        ->and($admin->active)->toBeTrue()
        ->and($admin->email_verified_at)->not->toBeNull()
        ->and($admin->password)->not->toBe('Initial-secure-password-42!')
        ->and(Hash::check('Initial-secure-password-42!', $admin->password))->toBeTrue();
});

it('keeps the existing default administrator name when the optional name is absent', function () {
    setProductionSeederEnvironment('BELBUR_ADMIN_NAME', null);

    Artisan::call('db:seed', ['--class' => AdminUserSeeder::class, '--force' => true]);

    expect(User::query()->sole()->name)->toBe('Belbur Administrator');
});

it('does not overwrite administrator credentials or profile on rerun', function () {
    Artisan::call('db:seed', ['--class' => AdminUserSeeder::class, '--force' => true]);
    $admin = User::query()->sole();
    $original = $admin->getAttributes();

    setProductionSeederEnvironment('BELBUR_ADMIN_NAME', 'Changed Seeder Name');
    setProductionSeederEnvironment('BELBUR_ADMIN_PASSWORD', 'Replacement-password-99!');
    $this->travel(1)->hours();

    Artisan::call('db:seed', ['--class' => AdminUserSeeder::class, '--force' => true]);

    $this->assertDatabaseCount('users', 1);
    expect($admin->fresh()->getAttributes())->toBe($original)
        ->and(Hash::check('Initial-secure-password-42!', $admin->fresh()->password))->toBeTrue()
        ->and(Hash::check('Replacement-password-99!', $admin->fresh()->password))->toBeFalse();
});

it('does not change an existing account matching the administrator email', function (string $role, bool $active) {
    $user = User::factory()->create([
        'email' => 'seed-admin@example.com',
        'name' => 'Existing Account',
        'password' => Hash::make('Existing-account-password-77!'),
        'role' => $role,
        'active' => $active,
        'email_verified_at' => null,
    ]);
    $original = $user->fresh()->getAttributes();
    $this->travel(1)->hours();

    Artisan::call('db:seed', ['--class' => AdminUserSeeder::class, '--force' => true]);

    $this->assertDatabaseCount('users', 1);
    expect($user->fresh()->getAttributes())->toBe($original)
        ->and(Hash::check('Existing-account-password-77!', $user->fresh()->password))->toBeTrue()
        ->and(Hash::check('Initial-secure-password-42!', $user->fresh()->password))->toBeFalse();
})->with([
    'active administrator' => ['ADMIN', true],
    'inactive administrator' => ['ADMIN', false],
    'active meter agent' => ['METER_AGENT', true],
    'inactive meter agent' => ['METER_AGENT', false],
]);
