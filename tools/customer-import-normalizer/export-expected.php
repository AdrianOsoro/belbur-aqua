<?php

/*
 * Writes what the PHP CustomerImportNormalizer answers for a large corpus of source rows, for the Rust port's
 * tests in belbur-aqua-rust:
 *
 *   php tools/customer-import-normalizer/export-expected.php \
 *       ../belbur-aqua-rust/crates/customer-import-normalizer/tests/fixtures/php-answers.jsonl.gz
 *
 * Gzipped JSON lines (about 5 MB as text, 300 KB compressed), one object per line: {"values", "types", "normalized", "issues"}, with
 * "normalized" as a list in header order and each issue as [code, field, severity, message]. Today is 2030-06-15.
 * Every cell value in the pools below is tried in every field with each cell type, then a few thousand
 * random rows mix them (fixed seed, so the file only changes when the corpus or the PHP code does).
 * Inputs go through json_encode/json_decode before PHP sees them, so both sides read exactly the same row.
 *
 * Re-run it whenever CustomerImportNormalizer or PhoneNumber::kenyan changes, and commit the result there.
 */

use App\Imports\Customers\CustomerImportNormalizer;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Date;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$target = $argv[1] ?? null;
if ($target === null || ! is_dir(dirname($target))) {
    fwrite(STDERR, "usage: php tools/customer-import-normalizer/export-expected.php <output .jsonl.gz>\n");
    exit(1);
}

const TODAY = '2030-06-15';
config(['app.business_timezone' => 'Africa/Nairobi']);
$now = CarbonImmutable::parse(TODAY.' 12:00:00', 'Africa/Nairobi');
Date::setTestNow($now);
CarbonImmutable::setTestNow($now);

const HEADERS = [
    'CustomerID', 'Name', 'MeterNo', 'Phone', 'Zone', 'Address', 'ConnectionDate',
    'OpeningReading', 'OpeningReadingDate', 'OpeningArrears', 'Status', 'DisconnectedDate',
    'DisconnectedReason', 'ReconnectedDate', 'DisconnectedBy', 'DisconnectedNote',
];

// Cell values that exercise every branch: identifiers, phones, dates, decimals and money, free text, status.
$pool = [
    // identifiers and phones
    'CUS-0001', ' CUS-1', 'CUS-1 ', '1781431429743.0', '1781431429743.000', '1,781,432,392,467', '12,34', '1e5', '12.5E-3', '-1e2',
    '0712345678', '0725 597 104', '+254 725 597 104', '254712345678', '712345678', '0112345678', '0812345678', '12345', '07123456789',
    'ABC'."\u{200B}", 'A'."\t".'B', str_repeat('7', 31), str_repeat('X', 51), '１２３', 'CUS'."\u{00A0}".'1',
    // numbers as Excel stores them
    '123', '1.0', '1.5', '-3', '1e3', '1E+20', '1e4096', '1e4097', '1e-4097', '0.000', '1234567890123456', '123456789012345', '00042', '-0', '+7', '.5', '12.',
    // dates
    '2026-01-15', '2030-06-15', '2030-06-16', '1999-12-31', '2000-01-01', '2026-02-29', '2024-02-29', '0000-01-01', '0001-01-01',
    '2026-1-5', '15/01/2026', '2026-13-01', ' 2026-01-01', '2026-01-01T00:00',
    // decimals and money
    '318.13 ', "\t318.13", '1,234.50', 'KES 500', 'kes500', '(250.00)', 'KES (300)', '(KES 300)', 'Ksh.1,000.5', 'KSHS 75', 'SH(5)', 'sh. (5)',
    '( 12 )', '(-5)', '1.23456', '1.2345', '1.23', '-0.00', '123456789', '99999999.9999', '9999999999.99', '10000000000', "\u{00A0}500",
    '1,23', '-1,234.5', '12,345,678.901', 'KES', '()', '5 000', 'K'."\u{212A}".'S 5',
    // free text
    '  Alice  ', 'Alice', 'Alice'."\u{200D}".'Bob', '❤️', 'A'."\u{0007}", 'Line1'."\n".'Line2', 'Tab'."\t".'Here', "\u{3000}Zone\u{3000}",
    'Zone'."\u{2028}", str_repeat('n', 150), str_repeat('n', 151), str_repeat('z', 101), str_repeat('r', 300).'  ', str_repeat('é', 260),
    'ACTIVE', 'active', 'Active ', 'DISCONNECTED', 'pending', 'Closed', 'closed.', 'foo', 'é', "\u{FEFF}x", 'x'."\r\n".'y',
];
$specials = [null, '', 42, -5, 0, 1.5, 1.0, true, false, ['nested'], 12345678901234567890];
$types = ['text', 'number', 'date', 'formula', 'error', 'Text', 'weird', 5, null];

$normalizer = new CustomerImportNormalizer;
$out = fopen('compress.zlib://'.$target, 'wb9');
$written = 0;
$emit = function (array $values, array $typesFor) use ($normalizer, $out, &$written): void {
    $input = json_decode(json_encode(['values' => $values, 'types' => $typesFor], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true);
    $expected = $normalizer->normalize($input['values'], $input['types']);
    $line = [
        'values' => (object) $input['values'], 'types' => (object) $input['types'],
        'normalized' => array_values($expected['normalized']),
        'issues' => array_map(fn (array $i) => [$i['code'], $i['field'], $i['severity'], $i['message']], $expected['issues']),
    ];
    fwrite($out, json_encode($line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)."\n");
    $written++;
};

// Every value in every field, as text, number and date cells; the required fields filled in.
$base = ['CustomerID' => 'CUS-0001', 'Name' => 'Synthetic Customer'];
foreach (HEADERS as $field) {
    foreach ($pool as $value) {
        foreach (['text', 'number', 'date'] as $type) {
            $emit([$field => $value] + $base, [$field => $type]);
        }
    }
    foreach ($specials as $value) {
        $emit([$field => $value] + $base, [$field => 'number']);
        $emit([$field => $value] + $base, [$field => 'text']);
    }
    foreach ($types as $type) {
        $emit([$field => '2026-01-15'] + $base, [$field => $type]);
    }
}

// Date order across fields.
foreach ([['2026-01-10', '2026-01-05', null], ['2026-01-10', '2026-01-20', '2026-01-15'], [null, '2026-01-20', '2026-01-15'], ['2026-01-10', null, '2026-01-01']] as [$connected, $disconnected, $reconnected]) {
    $emit($base + ['ConnectionDate' => $connected, 'DisconnectedDate' => $disconnected, 'ReconnectedDate' => $reconnected], []);
}
$emit([], []);

// Random rows mixing everything (fixed seed).
mt_srand(20261203);
for ($i = 0; $i < 2000; $i++) {
    $values = [];
    $typesFor = [];
    foreach (HEADERS as $field) {
        $roll = mt_rand(0, 99);
        if ($roll < 25) {
            continue;
        }
        $values[$field] = $roll < 95 ? $pool[mt_rand(0, count($pool) - 1)] : $specials[mt_rand(0, count($specials) - 1)];
        $typeRoll = mt_rand(0, 99);
        if ($typeRoll >= 60) {
            $typesFor[$field] = $typeRoll < 85 ? 'number' : $types[mt_rand(0, count($types) - 1)];
        }
    }
    $emit($values, $typesFor);
}

fclose($out);
echo "Wrote {$written} rows to {$target}\n";
