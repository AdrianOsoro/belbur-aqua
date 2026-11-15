<?php

use App\Support\Decimal;

it('normalizes plain decimals with half-away-from-zero rounding', function (string $value, int $scale, string $expected) {
    expect(Decimal::normalize($value, $scale))->toBe($expected);
})->with([
    ['0.005', 2, '0.01'],
    ['-0.005', 2, '-0.01'],
    ['0.0049', 2, '0.00'],
    ['-0.00001', 4, '0.0000'],
    ['+00012.345', 2, '12.35'],
    ['.5', 2, '0.50'],
    ['1.', 2, '1.00'],
    ['9.99995', 4, '10.0000'],
    ['-1.5', 0, '-2'],
    ['999999999999999999.995', 2, '1000000000000000000.00'],
]);

it('does arithmetic exactly and rounds only the result', function () {
    expect(Decimal::subtract('0.30', '0.10'))->toBe('0.20')
        ->and(Decimal::add('0.10', '0.20'))->toBe('0.30')
        ->and(Decimal::add('0.004', '0.004'))->toBe('0.01')
        ->and(Decimal::subtract('0.005', '0.004'))->toBe('0.00')
        ->and(Decimal::multiply('0.0001', '50.00'))->toBe('0.01')
        ->and(Decimal::multiply('-0.0001', '50.00'))->toBe('-0.01')
        ->and(Decimal::subtract('99999999.9999', '99999999.9998', 4))->toBe('0.0001');
});

it('compares normalized values at the requested scale', function () {
    expect(Decimal::compare('1.005', '1.01'))->toBe(0)
        ->and(Decimal::compare('3.9999', '4.0000', 4))->toBe(-1)
        ->and(Decimal::compare('-0.005', '0'))->toBe(-1)
        ->and(Decimal::compare('4.0001', '4', 4))->toBe(1);
});

it('rejects malformed and exponential decimals in every operation', function (string $value) {
    foreach ([
        fn () => Decimal::normalize($value),
        fn () => Decimal::add('0', $value),
        fn () => Decimal::subtract($value, '0'),
        fn () => Decimal::multiply('1', $value),
        fn () => Decimal::compare($value, '0'),
    ] as $operation) {
        expect($operation)->toThrow(InvalidArgumentException::class);
    }
})->with(['', ' ', ' 1', '1 ', '1e2', 'NaN', 'INF', '1,000', '.', '--1', "1\n"]);

it('rejects a negative scale', function () {
    expect(fn () => Decimal::normalize('1', -1))->toThrow(InvalidArgumentException::class);
});

it('reads a signed balance, minus meaning credit, with the same rules as an amount', function (string $typed, ?string $expected) {
    expect(Decimal::fromMoneyInput($typed, signed: true))->toBe($expected);
})->with([
    ['-800', '-800.00'], ['+800', '800.00'], ['- 1,200.50', '-1200.50'], ['-KES 50', '-50.00'], ['-0', '0.00'],
    ['1,5', null], ['-12.345', null], ['--5', null], ['5-', null],
]);
