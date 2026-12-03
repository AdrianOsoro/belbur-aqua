<?php

/*
 * Writes BillingService::calculateForTariff()'s answers for thousands of bills, for the Rust port's tests in
 * belbur-aqua-rust (crates/belbur-rules: the tariff simulator on the Tariffs page, as WebAssembly, and
 * bill-checker's independent nightly check):
 *
 *   php tools/belbur-rules/export-bills.php \
 *       ../belbur-aqua-rust/crates/belbur-rules/tests/fixtures/bill-php-answers.jsonl.gz
 *
 * Gzipped JSON lines: {"brackets": [[min, max|null, rate]], "standing_fee", "band_mode", "minimum_charge",
 * "levies": [[name, percent]], "previous", "current", "months", "answer": {consumption, rate_per_m3,
 * consumption_charge, standing_fee, minimum_top_up, water_bands, levies, levies_total, total_charges} |
 * {"refused": message}}. Every band edge (a ten-thousandth either
 * side, times the months), both band modes, with and without a minimum, then random readings with a fixed seed,
 * so the file only changes when the rules do. Re-run it whenever calculateForTariff changes.
 *
 * The calculation reads tariffs from the database, so the tariffs are made inside a transaction that is rolled
 * back: nothing is left behind.
 */

use App\Models\TariffSchedule;
use App\Services\BillingService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$target = $argv[1] ?? null;
if ($target === null || ! is_dir(dirname($target))) {
    fwrite(STDERR, "usage: php tools/belbur-rules/export-bills.php <output .jsonl.gz>\n");
    exit(1);
}

$tariffs = [
    // Belbur's real bands.
    [['0', '3.9999', '95.00'], ['4', '6.9999', '125.00'], ['7', '10.9999', '155.00'], ['11', '15.9999', '175.00'], ['16', '20.9999', '195.00'], ['21', null, '225.00']],
    // Odd rates and narrow bands.
    [['0', '0.9999', '162.50'], ['1', '2.4999', '33.33'], ['2.5', null, '99.99']],
    // One band for everything.
    [['0', null, '100.00']],
];
$standingFees = ['200.00', '0.00', '137.45'];
$minimums = [null, '300.00', '1234.56'];
// None; one; three, one of them awkward (a third of a percent).
$levySets = [[], [['Sewerage levy', '10.0000']], [['Sewerage levy', '10.0000'], ['Conservation levy', '2.5000'], ['Odd levy', '0.3333']]];

$billing = app(BillingService::class);
$out = fopen('compress.zlib://'.$target, 'wb9');
$written = 0;
mt_srand(20261203);

DB::beginTransaction();
try {
    $userId = (int) DB::table('users')->insertGetId(['name' => 'Fixture', 'email' => 'fixture-'.uniqid().'@example.invalid',
        'password' => 'x', 'role' => 'ADMIN', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $year = 1901; // long before any real tariff (they may not overlap one)
    foreach ($tariffs as $brackets) {
        foreach ($standingFees as $fee) {
            foreach ([TariffSchedule::WHOLE, TariffSchedule::STEPPED] as $mode) {
                foreach ($minimums as $minimum) {
                    foreach ($levySets as $levies) {
                        // A tariff of its own (its own year: tariffs of one category may not overlap).
                        $tariff = TariffSchedule::create(['name' => 'Fixture', 'category' => 'DOMESTIC', 'effective_from' => ($year++).'-01-01',
                            'effective_to' => ($year - 1).'-12-31', 'standing_fee' => $fee, 'due_days' => 15, 'created_by' => $userId,
                            'band_mode' => $mode, 'minimum_charge' => $minimum]);
                        foreach ($brackets as [$min, $max, $rate]) {
                            $tariff->brackets()->create(['min_consumption' => $min, 'max_consumption' => $max, 'rate_per_m3' => $rate]);
                        }
                        foreach ($levies as $position => [$levyName, $percent]) {
                            $tariff->levies()->create(['name' => $levyName, 'percent' => $percent, 'position' => $position + 1]);
                        }
                        foreach ([1, 2, 3, 7] as $months) {
                            // Every band edge times the months, a ten-thousandth either side, and zero.
                            $uses = ['0.0000', '0.0001'];
                            foreach ($brackets as [$min]) {
                                $edge = bcmul($min, (string) $months, 4);
                                foreach (['-0.0001', '0', '0.0001'] as $delta) {
                                    $use = bcadd($edge, $delta, 4);
                                    if (bccomp($use, '0', 4) >= 0) {
                                        $uses[] = $use;
                                    }
                                }
                            }
                            for ($i = 0; $i < 12; $i++) {
                                $uses[] = sprintf('%d.%04d', mt_rand(0, 40 * $months), mt_rand(0, 9999));
                            }
                            foreach (array_unique($uses) as $use) {
                                $previous = sprintf('%d.%04d', mt_rand(0, 99999), mt_rand(0, 9999));
                                $current = bcadd($previous, $use, 4);
                                try {
                                    $r = $billing->calculateForTariff($tariff, $previous, $current, null, $months);
                                    $answer = ['consumption' => $r['consumption'], 'rate_per_m3' => $r['rate_per_m3'], 'consumption_charge' => $r['consumption_charge'],
                                        'standing_fee' => $r['standing_fee'], 'minimum_top_up' => $r['minimum_top_up'], 'water_bands' => $r['water_bands'],
                                        'levies' => $r['levies'], 'levies_total' => $r['levies_total'], 'total_charges' => $r['total_charges']];
                                } catch (ValidationException $e) {
                                    $answer = ['refused' => (string) collect($e->errors())->flatten()->first()];
                                }
                                fwrite($out, json_encode(['brackets' => $brackets, 'standing_fee' => $fee, 'band_mode' => $mode, 'minimum_charge' => $minimum, 'levies' => $levies,
                                    'previous' => $previous, 'current' => $current, 'months' => $months, 'answer' => $answer],
                                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
                                $written++;
                            }
                        }
                    }
                }
            }
        }
    }
} finally {
    DB::rollBack();
}
fclose($out);
fwrite(STDERR, "{$written} cases written to {$target}\n");
