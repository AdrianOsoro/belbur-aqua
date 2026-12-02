<?php

namespace App\Imports\Customers;

use App\Support\RustTools;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs the Rust import normalizer beside the PHP one on every real import and logs where they disagree. The
 * PHP answer is always the one used; if the Rust one is missing or fails, the import carries on without it.
 * Logs name only row positions and fields, never values: import files hold customers' names and phones.
 */
final class ComparingImportNormalizer implements NormalizesImportRows
{
    public function __construct(private CustomerImportNormalizer $php, private RustImportNormalizer $rust) {}

    public function normalizeAll(array $rows): array
    {
        $started = hrtime(true);
        $answers = $this->php->normalizeAll($rows);
        $phpMs = (hrtime(true) - $started) / 1e6;
        try {
            $started = hrtime(true);
            $rust = $this->rust->normalizeAll($rows);
            $rustMs = (hrtime(true) - $started) / 1e6;
        } catch (Throwable $failed) {
            Log::warning('Rust import normalizer failed; the PHP one was used alone.', ['exception' => $failed->getMessage()]);

            return $answers;
        }
        $differences = [];
        foreach ($answers as $i => $answer) {
            foreach ($answer['normalized'] as $field => $value) {
                if (($rust[$i]['normalized'][$field] ?? null) !== $value) {
                    $differences[] = 'row '.($i + 1).' '.$field;
                }
            }
            $codes = fn (array $issues) => array_map(fn (array $issue) => $issue['code'].':'.$issue['field'].':'.$issue['severity'].':'.$issue['message'], $issues);
            if ($codes($answer['issues']) !== $codes($rust[$i]['issues'] ?? [])) {
                $differences[] = 'row '.($i + 1).' issues';
            }
        }
        $context = ['rows' => count($rows), 'php_ms' => round($phpMs, 1), 'rust_ms' => round($rustMs, 1)];
        $differences === []
            ? Log::info('Import normalizers agree.', $context)
            : Log::warning('Import normalizers disagree.', $context + ['differences' => array_slice($differences, 0, 25), 'difference_count' => count($differences)]);
        RustTools::recordComparison('customer-import-normalizer', $differences === []);

        return $answers;
    }
}
