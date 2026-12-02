<?php

/*
 * Writes ConsumptionCheck::explain()'s answers for thousands of readings, for the Rust port's tests in
 * belbur-aqua-rust (crates/belbur-rules, which the meter agent's phone runs as WebAssembly):
 *
 *   php tools/belbur-rules/export-consumption.php \
 *       ../belbur-aqua-rust/crates/belbur-rules/tests/fixtures/consumption-php-answers.jsonl.gz
 *
 * Gzipped JSON lines: {"reading", "previous", "usual_use", "months", "again", "answer"}. Readings are placed
 * around every boundary (the 5 m³ minimum, exactly the limit, a ten-thousandth either side), then random ones
 * with a fixed seed, so the file only changes when the rule does. Re-run it whenever ConsumptionCheck changes.
 */

use App\Services\ConsumptionCheck;

require __DIR__.'/../../vendor/autoload.php';

$target = $argv[1] ?? null;
if ($target === null || ! is_dir(dirname($target))) {
    fwrite(STDERR, "usage: php tools/belbur-rules/export-consumption.php <output .jsonl.gz>\n");
    exit(1);
}

$out = fopen('compress.zlib://'.$target, 'wb9');
$written = 0;
$emit = function (string $reading, string $previous, ?string $usual, int $months, string $again) use ($out, &$written): void {
    fwrite($out, json_encode([
        'reading' => $reading, 'previous' => $previous, 'usual_use' => $usual, 'months' => $months, 'again' => $again,
        'answer' => ConsumptionCheck::explain($reading, $previous, $usual, $months, $again),
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
    $written++;
};
$plus = fn (string $previous, float $delta): string => bcadd($previous, sprintf('%.4F', $delta), 4);

$previousValues = ['0.0000', '20.0000', '5.5000', '12345.6789', '99999.9999', '0.0001'];
$usualValues = [null, '0.0000', '0.3333', '1.6667', '2.5000', '7.1429', '10.0000', '13.3333', '33.3333', '100.0000', '0.0001'];
foreach ($previousValues as $previous) {
    foreach ($usualValues as $usual) {
        foreach ([1, 2, 3, 7, 12] as $months) {
            $limit = (float) $usual > 0 ? 3 * (float) $usual * $months : 30.0 * $months;
            foreach ([4.9999, 5.0, 5.0001, $limit - 0.0001, $limit, $limit + 0.0001, $limit * 1.5, $limit * 10 + 0.0049, $limit + 0.005, 0.0] as $delta) {
                if ($delta >= 0) {
                    $emit($plus($previous, $delta), $previous, $usual, $months, 'save again');
                }
            }
        }
    }
}
// Readings PHP does not take as numbers, numbers it does, and the other wording.
foreach (['abc', '', ' 80 ', '80 ', '1e3', '.5', '80.', '-5', '+90'] as $reading) {
    $emit($reading, '20.0000', '10.0000', 1, 'save again');
}
$emit('99.0000', '20.0000', '10.0000', 2, 'review again');

// Random readings, with a fixed seed: odd usual uses, uses that end in half a cent after rounding.
mt_srand(20261203);
for ($i = 0; $i < 4000; $i++) {
    $previous = sprintf('%d.%04d', mt_rand(0, 200000), mt_rand(0, 9999));
    $usual = mt_rand(0, 5) === 0 ? null : sprintf('%d.%04d', mt_rand(0, 60), mt_rand(0, 9999));
    $months = mt_rand(1, 6);
    $delta = mt_rand(0, 4) === 0 ? mt_rand(0, 2000000) / 10000 : mt_rand(0, 3000) / 10 + mt_rand(0, 9) / 1000 + 0.0005;
    $emit($plus($previous, $delta), $previous, $usual, $months, 'save again');
}

fclose($out);
echo "Wrote {$written} cases to {$target}\n";
