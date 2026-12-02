<?php

namespace App\Mpesa;

use App\Support\RustTools;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Runs the Rust reader alongside the PHP one on every real statement and logs where they disagree.
 * The PHP reader's answer is always the one used: the Rust reader cannot change what is recorded,
 * and if it is missing or crashes the upload carries on as if it were not there.
 *
 * Logs name only row numbers and field paths, never values: statements hold customers' names and numbers.
 */
final class ComparingStatementReader implements ReadsStatements
{
    public function __construct(private StatementReader $php, private RustStatementReader $rust) {}

    public function read(string $path, int $maxRows): array
    {
        $started = hrtime(true);
        try {
            $rust = ['statement' => self::comparable($this->rust->read($path, $maxRows))];
        } catch (ValidationException $rejected) {
            $rust = ['error' => $rejected->errors()['statement'][0] ?? $rejected->getMessage()];
        } catch (Throwable $failed) {
            Log::warning('Rust statement reader failed; the PHP reader was used alone.', ['exception' => $failed->getMessage()]);
            $rust = null;
        }
        $rustMs = (hrtime(true) - $started) / 1e6;

        $started = hrtime(true);
        try {
            $statement = $this->php->read($path, $maxRows);
            $php = ['statement' => self::comparable($statement)];
        } catch (ValidationException $rejected) {
            $php = ['error' => $rejected->errors()['statement'][0] ?? $rejected->getMessage()];
            $statement = $rejected;
        }
        $phpMs = (hrtime(true) - $started) / 1e6;

        if ($rust !== null) {
            $differences = self::differences($php, $rust);
            $context = ['php_ms' => round($phpMs, 1), 'rust_ms' => round($rustMs, 1), 'rows' => count($php['statement']['rows'] ?? [])];
            $differences === []
                ? Log::info('Statement readers agree.', $context)
                : Log::warning('Statement readers disagree.', $context + ['differences' => array_slice($differences, 0, 25), 'difference_count' => count($differences)]);
            RustTools::recordComparison('statement-reader', $differences === []);
        }

        if ($statement instanceof ValidationException) {
            throw $statement;
        }

        return $statement;
    }

    /**
     * A reader's answer with times as Unix timestamps, so two answers can be compared with `===`.
     *
     * @param  array<string, mixed>  $statement
     * @return array<string, mixed>
     */
    public static function comparable(array $statement): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $statement['rows'];
        $statement['rows'] = array_map(function (array $row): array {
            $paidAt = $row['paid_at'];
            $row['paid_at'] = $paidAt instanceof CarbonInterface ? $paidAt->getTimestamp() : $paidAt;

            return $row;
        }, $rows);

        return $statement;
    }

    /**
     * Paths where two nested arrays differ, such as "statement.rows.3.amount" (key order counts, as it
     * does for the columns and raw cells a person sees).
     *
     * @return list<string>
     */
    public static function differences(mixed $left, mixed $right, string $path = ''): array
    {
        if (! is_array($left) || ! is_array($right)) {
            return $left === $right ? [] : [$path === '' ? '(root)' : $path];
        }
        $differences = [];
        $sameKeys = array_diff_key($left, $right) === [] && array_diff_key($right, $left) === [];
        if ($sameKeys && array_keys($left) !== array_keys($right)) {
            $differences[] = ($path === '' ? '' : $path.'.').'(key order)';
        }
        foreach (array_unique(array_merge(array_keys($left), array_keys($right))) as $key) {
            $at = $path === '' ? (string) $key : $path.'.'.$key;
            if (! array_key_exists($key, $left) || ! array_key_exists($key, $right)) {
                $differences[] = $at.(array_key_exists($key, $left) ? ' (missing from Rust)' : ' (only in Rust)');

                continue;
            }
            array_push($differences, ...self::differences($left[$key], $right[$key], $at));
        }

        return $differences;
    }
}
