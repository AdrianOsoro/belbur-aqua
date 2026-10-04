<?php

use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\TariffService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);


function tariffTestAdmin(): User
{
    return User::factory()->create([
        'role' => 'ADMIN',
        'active' => true,
    ]);
}


function belburTestBrackets(): array
{
    return [
        [
            'min_consumption' => '0.0000',
            'max_consumption' => '3.9999',
            'rate_per_m3' => '95.00',
        ],
        [
            'min_consumption' => '4.0000',
            'max_consumption' => '6.9999',
            'rate_per_m3' => '125.00',
        ],
        [
            'min_consumption' => '7.0000',
            'max_consumption' => '10.9999',
            'rate_per_m3' => '155.00',
        ],
        [
            'min_consumption' => '11.0000',
            'max_consumption' => '15.9999',
            'rate_per_m3' => '175.00',
        ],
        [
            'min_consumption' => '16.0000',
            'max_consumption' => '20.9999',
            'rate_per_m3' => '195.00',
        ],
        [
            'min_consumption' => '21.0000',
            'max_consumption' => null,
            'rate_per_m3' => '225.00',
        ],
    ];
}


test('admin can create a tariff schedule', function () {

    $admin = tariffTestAdmin();

    $tariff = app(TariffService::class)->create(
        'Belbur Tariff 2027',
        Carbon::parse('2027-01-01'),
        null,
        '200.00',
        15,
        belburTestBrackets(),
        $admin,
    );

    expect($tariff)
        ->toBeInstanceOf(TariffSchedule::class)
        ->and($tariff->name)
        ->toBe('Belbur Tariff 2027')
        ->and($tariff->standing_fee)
        ->toBe('200.00')
        ->and($tariff->due_days)
        ->toBe(15)
        ->and($tariff->brackets)
        ->toHaveCount(6);
});


test('tariff brackets preserve belbur rates', function () {

    $admin = tariffTestAdmin();

    $tariff = app(TariffService::class)->create(
        'Belbur Tariff 2027',
        Carbon::parse('2027-01-01'),
        null,
        '200.00',
        15,
        belburTestBrackets(),
        $admin,
    );

    expect($tariff->brackets[0]->rate_per_m3)
        ->toBe('95.00');

    expect($tariff->brackets[2]->rate_per_m3)
        ->toBe('155.00');

    expect($tariff->brackets[5]->rate_per_m3)
        ->toBe('225.00');
});


test('negative standing fee is rejected', function () {

    $admin = tariffTestAdmin();

    expect(fn () =>
        app(TariffService::class)->create(
            'Invalid Tariff',
            Carbon::parse('2027-01-01'),
            null,
            '-1.00',
            15,
            belburTestBrackets(),
            $admin,
        )
    )->toThrow(ValidationException::class);
});


test('negative tariff rate is rejected', function () {

    $admin = tariffTestAdmin();

    $brackets = belburTestBrackets();

    $brackets[0]['rate_per_m3'] = '-1.00';

    expect(fn () =>
        app(TariffService::class)->create(
            'Invalid Tariff',
            Carbon::parse('2027-01-01'),
            null,
            '200.00',
            15,
            $brackets,
            $admin,
        )
    )->toThrow(ValidationException::class);
});


test('overlapping brackets are rejected', function () {

    $admin = tariffTestAdmin();

    $brackets = belburTestBrackets();

    $brackets[1]['min_consumption'] =
        '3.0000';

    expect(fn () =>
        app(TariffService::class)->create(
            'Invalid Tariff',
            Carbon::parse('2027-01-01'),
            null,
            '200.00',
            15,
            $brackets,
            $admin,
        )
    )->toThrow(ValidationException::class);
});


test('only final bracket can have no upper limit', function () {

    $admin = tariffTestAdmin();

    $brackets = belburTestBrackets();

    $brackets[2]['max_consumption'] = null;

    expect(fn () =>
        app(TariffService::class)->create(
            'Invalid Tariff',
            Carbon::parse('2027-01-01'),
            null,
            '200.00',
            15,
            $brackets,
            $admin,
        )
    )->toThrow(ValidationException::class);
});


test('tariff end date cannot precede start date', function () {

    $admin = tariffTestAdmin();

    expect(fn () =>
        app(TariffService::class)->create(
            'Invalid Tariff',
            Carbon::parse('2027-01-01'),
            Carbon::parse('2026-12-31'),
            '200.00',
            15,
            belburTestBrackets(),
            $admin,
        )
    )->toThrow(ValidationException::class);
});


test('overlapping tariff schedules are rejected', function () {

    $admin = tariffTestAdmin();

    $service = app(TariffService::class);

    $service->create(
        'Belbur Tariff 2026',
        Carbon::parse('2026-01-01'),
        Carbon::parse('2026-12-31'),
        '200.00',
        15,
        belburTestBrackets(),
        $admin,
    );

    expect(fn () =>
        $service->create(
            'Overlapping Tariff',
            Carbon::parse('2026-06-01'),
            Carbon::parse('2027-05-31'),
            '250.00',
            15,
            belburTestBrackets(),
            $admin,
        )
    )->toThrow(ValidationException::class);
});