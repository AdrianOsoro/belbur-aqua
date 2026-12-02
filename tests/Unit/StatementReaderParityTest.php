<?php

use App\Mpesa\ComparingStatementReader;
use App\Mpesa\RustStatementReader;
use App\Mpesa\StatementReader;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/*
 * The Rust port (belbur-aqua-rust) must read every statement exactly as the PHP StatementReader does.
 * Each file in tests/Fixtures/mpesa-statements is read by both, and their answers compared field by field.
 * Add a file here whenever a real statement surprises either reader.
 *
 * Skipped unless the Rust reader is installed: deploy/fetch-statement-reader.sh. After adding a fixture, also run
 * tools/statement-reader/export-expected.php so belbur-aqua-rust's own tests check it.
 */

uses(TestCase::class);

beforeEach(function () {
    config(['app.business_timezone' => 'Africa/Nairobi']);
    $binary = (string) config('mpesa.statement.rust_binary');
    if (! is_executable($binary)) {
        $this->markTestSkipped('The Rust statement reader is not installed (deploy/fetch-statement-reader.sh).');
    }
    $this->rust = new RustStatementReader($binary);
});

/** @return array{statement: array<string, mixed>}|array{error: string} */
function statementOutcome(callable $read): array
{
    try {
        return ['statement' => ComparingStatementReader::comparable($read())];
    } catch (ValidationException $rejected) {
        return ['error' => $rejected->errors()['statement'][0]];
    }
}

dataset('statements', fn () => collect(glob(__DIR__.'/../Fixtures/mpesa-statements/*.csv') ?: [])
    ->mapWithKeys(fn (string $path) => [basename($path) => [$path]])
    ->all());

it('reads each statement the same way in Rust as in PHP', function (string $path, int $maxRows = 10000) {
    $php = statementOutcome(fn () => app(StatementReader::class)->read($path, $maxRows));
    $rust = statementOutcome(fn () => $this->rust->read($path, $maxRows));

    expect(ComparingStatementReader::differences($php, $rust))->toBe([])
        ->and($rust)->toBe($php);
})->with('statements');

it('refuses a statement with too many rows with the same message', function () {
    $path = base_path('tests/Fixtures/mpesa-statements/portal-export.csv');

    expect(statementOutcome(fn () => $this->rust->read($path, 2)))
        ->toBe(statementOutcome(fn () => app(StatementReader::class)->read($path, 2)))
        ->toHaveKey('error');
});

it('refuses a file that cannot be opened with the same message', function () {
    $missing = sys_get_temp_dir().'/no-such-statement-'.uniqid().'.csv';

    expect(statementOutcome(fn () => $this->rust->read($missing, 10)))
        ->toBe(statementOutcome(fn () => app(StatementReader::class)->read($missing, 10)));
});

it('compare mode returns the PHP answer and logs that the readers agree', function () {
    Log::spy();
    $path = __DIR__.'/../Fixtures/mpesa-statements/portal-export.csv';
    $reader = new ComparingStatementReader(new StatementReader, $this->rust);

    expect(ComparingStatementReader::comparable($reader->read($path, 10000)))
        ->toBe(ComparingStatementReader::comparable((new StatementReader)->read($path, 10000)));
    Log::shouldHaveReceived('info')->withArgs(fn (string $message) => $message === 'Statement readers agree.')->once();
});

it('compare mode carries on with PHP alone when the Rust reader is missing', function () {
    Log::spy();
    $path = __DIR__.'/../Fixtures/mpesa-statements/portal-export.csv';
    $reader = new ComparingStatementReader(new StatementReader, new RustStatementReader('/nonexistent/statement-reader'));

    expect($reader->read($path, 10000)['rows'])->toHaveCount(4);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_starts_with($message, 'Rust statement reader failed'))->once();
});

it('names where two answers differ without their values', function () {
    expect(ComparingStatementReader::differences(
        ['statement' => ['rows' => [['amount' => '1.00', 'payer' => 'JANE']]]],
        ['statement' => ['rows' => [['amount' => '1.00', 'payer' => 'JOHN']]]],
    ))->toBe(['statement.rows.0.payer'])
        ->and(ComparingStatementReader::differences(['statement' => []], ['error' => 'x']))
        ->toBe(['statement (missing from Rust)', 'error (only in Rust)']);
});
