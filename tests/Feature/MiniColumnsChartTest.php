<?php

use Illuminate\Support\Facades\Blade;

$chart = fn (mixed $partial): string => Blade::render(
    '<x-chart.mini-columns :labels="$labels" :first="$first" :second="$second" summary="Bills and payments" :partial="$partial" />',
    ['labels' => ['Jul', 'Aug', 'Sep', 'Oct'], 'first' => [10.0, 12.0, 11.0, 9.0], 'second' => [9.0, 11.0, 8.0, 4.0], 'partial' => $partial],
);

it('marks every month still running "so far", not only the first', function () use ($chart) {
    $html = $chart([2, 3]);

    // Sep and Oct carry "so far"; Jul and Aug do not.
    expect(substr_count($html, 'so far'))->toBe(2)
        ->and($html)->toMatch('/Sep<span[^>]*>so far<\/span>/')
        ->and($html)->toMatch('/Oct<span[^>]*>so far<\/span>/')
        ->and($html)->not->toMatch('/Jul<span[^>]*>so far/');
});

it('still takes a single month, as the money flow chart passes it, or none', function () use ($chart) {
    expect(substr_count($chart(3), 'so far'))->toBe(1)
        ->and($chart(3))->toMatch('/Oct<span[^>]*>so far<\/span>/')
        ->and(substr_count($chart(null), 'so far'))->toBe(0)
        ->and(substr_count($chart([]), 'so far'))->toBe(0);
});
