<?php

// Migrations run in file-name order. A file named for a day still to come sorts after anything
// `php artisan make:migration` creates today, so a new migration would run before it: before the
// columns or tables it may need exist. Name new migrations for today (make:migration does), or,
// for several on one day, today with a rising suffix (2026_11_29_000001, 000002 ...).

it('names no migration for a day still to come', function () {
    $today = date('Y_m_d'); // the machine's real date: tests that travel in time do not move it
    $future = collect(glob(dirname(__DIR__, 2).'/database/migrations/*.php'))
        ->map(fn (string $path) => basename($path))
        ->filter(fn (string $name) => substr($name, 0, 10) > $today)
        ->values()->all();

    expect($future)->toBe([], 'Migrations dated after today ('.$today.'): rename them to today with a rising suffix.');
});

it('names every migration with a date and a six-digit sequence, so the order is the order they were written', function () {
    $badly = collect(glob(dirname(__DIR__, 2).'/database/migrations/*.php'))
        ->map(fn (string $path) => basename($path))
        ->reject(fn (string $name) => preg_match('/\A\d{4}_\d{2}_\d{2}_\d{6}_[a-z0-9_]+\.php\z/', $name) === 1)
        ->values()->all();

    expect($badly)->toBe([]);
});
