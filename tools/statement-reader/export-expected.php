<?php

/*
 * Writes what the PHP StatementReader answers for each statement in tests/Fixtures/mpesa-statements, as
 * <name>.expected.json beside a copy of the statement, for the Rust reader's tests in belbur-aqua-rust:
 *
 *   php tools/statement-reader/export-expected.php ../belbur-aqua-rust/crates/statement-reader/tests/fixtures
 *
 * Run it whenever a fixture is added or StatementReader changes, and commit the result in belbur-aqua-rust.
 * The output matches the Rust CLI's: paid_at in RFC 3339, and {"error": "..."} for a refused file.
 */

use App\Mpesa\StatementReader;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['app.business_timezone' => 'Africa/Nairobi']);

$target = $argv[1] ?? null;
if ($target === null || ! is_dir($target)) {
    fwrite(STDERR, "usage: php tools/statement-reader/export-expected.php <belbur-aqua-rust fixtures directory>\n");
    exit(1);
}

foreach (glob(__DIR__.'/../../tests/Fixtures/mpesa-statements/*.csv') ?: [] as $path) {
    try {
        $statement = (new StatementReader)->read($path, 10000);
        $statement['rows'] = array_map(fn (array $row) => [
            'row' => $row['row'], 'receipt' => $row['receipt'], 'paid_at' => $row['paid_at']->toRfc3339String(), 'amount' => $row['amount'],
            'account' => $row['account'], 'payer' => $row['payer'], 'raw' => (object) $row['raw'],
        ], $statement['rows']);
        $output = ['columns' => (object) $statement['columns'], 'rows' => $statement['rows'], 'skipped' => (object) $statement['skipped'], 'reversals' => $statement['reversals']];
    } catch (ValidationException $rejected) {
        $output = ['error' => $rejected->errors()['statement'][0]];
    }
    $name = basename($path, '.csv');
    copy($path, "{$target}/{$name}.csv");
    file_put_contents("{$target}/{$name}.expected.json", json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
    echo "{$name}\n";
}
