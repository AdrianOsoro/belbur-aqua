<?php

namespace App\Services;

use App\Models\MpesaTransaction;
use App\Queries\FuzzyMatchExport;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Runs fuzzy-match (belbur-aqua-rust) on the unmatched M-Pesa payments and the active customers, and keeps what it
 * found: the customers each payment most likely belongs to (payment_suggestions, shown on the M-Pesa page with a
 * one-click "Assign to ..." that goes through the usual assign and its confirmation) and customer records that are
 * probably one person (likely_duplicate_customers, for the data health page). It assigns nothing and changes no
 * customer: staff decide.
 *
 * Optional: without the binary (config mpesa.fuzzy_match_binary) it does nothing and the M-Pesa page shows only
 * its own suggestions, as before.
 */
final class FuzzyMatchService
{
    public const CONFIDENCES = ['very likely', 'likely', 'possible'];

    public function __construct(private readonly FuzzyMatchExport $export) {}

    public function binary(): string
    {
        return (string) config('mpesa.fuzzy_match_binary');
    }

    public function installed(): bool
    {
        return is_file($this->binary()) && is_executable($this->binary());
    }

    /** @return array{suggestions: int, many_fit: int, duplicates: int}|null what was kept, or null when fuzzy-match is not installed */
    public function run(): ?array
    {
        if (! $this->installed()) {
            return null;
        }
        $path = tempnam(sys_get_temp_dir(), 'fuzzy-match-');
        try {
            $stream = $path === false ? false : fopen($path, 'wb');
            if ($stream === false) {
                throw new RuntimeException('Could not write the export for fuzzy-match to a temporary file.');
            }
            $this->export->write($stream);
            fclose($stream);
            $result = Process::timeout(300)->run([$this->binary(), '--json', $path]);
        } finally {
            // It holds names and phone numbers: never left behind.
            if ($path !== false) {
                @unlink($path);
            }
        }
        // Exit 1 means something was found, not a failure.
        $report = json_decode($result->output(), true);
        if (! in_array($result->exitCode(), [0, 1], true) || ! is_array($report)) {
            throw new RuntimeException('fuzzy-match failed (exit '.$result->exitCode().'): '.mb_substr(trim($result->errorOutput()), 0, 500));
        }

        return $this->keep($report);
    }

    /**
     * Replace what was found with this report. Every field is checked first: anything malformed refuses the whole
     * report and keeps the last one: a payment or a pair listed twice, "very likely" said of any customer but the
     * first (or of two), a payment with both customers and a count of many that fit. Payments dealt with and
     * customers deactivated since the export are skipped.
     *
     * @param  array<mixed>  $report
     * @return array{suggestions: int, many_fit: int, duplicates: int}
     */
    public function keep(array $report): array
    {
        if (($report['format'] ?? null) !== FuzzyMatchExport::FORMAT || ! self::isList($report['suggestions'] ?? null) || ! self::isList($report['duplicates'] ?? null)) {
            throw new RuntimeException('fuzzy-match gave a report this app cannot read.');
        }
        $suggestions = [];
        $manyFit = [];
        foreach ($report['suggestions'] as $suggestion) {
            $id = is_array($suggestion) ? ($suggestion['transaction_id'] ?? null) : null;
            $many = is_array($suggestion) ? ($suggestion['many_fit'] ?? null) : null;
            $candidates = is_array($suggestion) ? ($suggestion['candidates'] ?? null) : null;
            // Either up to three customers, or none and how many fit about as well (more than three).
            if (! is_int($id) || isset($suggestions[$id]) || isset($manyFit[$id]) || ! self::isList($candidates)
                || ! ($many === null ? count($candidates) >= 1 && count($candidates) <= 3 : is_int($many) && $many > 3 && $candidates === [])) {
                throw new RuntimeException('fuzzy-match gave a suggestion this app cannot read.');
            }
            $seen = [];
            foreach ($candidates as $rank => $candidate) {
                $score = is_array($candidate) ? ($candidate['score'] ?? null) : null;
                if (! is_array($candidate) || ! is_int($candidate['customer_id'] ?? null) || isset($seen[$candidate['customer_id']])
                    || ! in_array($candidate['confidence'] ?? null, self::CONFIDENCES, true)
                    // "Very likely" is said of the first customer only (fuzzy-match 0.1.1 promises it; 0.1.0 was released without that fix).
                    || ($candidate['confidence'] === 'very likely' && $rank !== 0)
                    || ! (is_int($score) || is_float($score)) || $score < 0 || $score > 1
                    || ! self::sentences($candidate['reasons'] ?? null)) {
                    throw new RuntimeException('fuzzy-match gave a suggestion this app cannot read.');
                }
                $seen[$candidate['customer_id']] = true;
            }
            if ($many !== null) {
                $manyFit[$id] = $many;
            } else {
                $suggestions[$id] = $candidates;
            }
        }
        $duplicates = [];
        foreach ($report['duplicates'] as $duplicate) {
            $ids = is_array($duplicate) ? ($duplicate['customer_ids'] ?? null) : null;
            if (! is_array($duplicate) || ! self::isList($ids) || count($ids) !== 2 || ! is_int($ids[0]) || ! is_int($ids[1]) || $ids[0] >= $ids[1]
                || ! in_array($duplicate['confidence'] ?? null, self::CONFIDENCES, true) || ! self::sentences($duplicate['reasons'] ?? null)) {
                throw new RuntimeException('fuzzy-match gave a duplicate this app cannot read.');
            }
            if (isset($duplicates[$ids[0].':'.$ids[1]])) {
                throw new RuntimeException('fuzzy-match listed a pair of customers twice.');
            }
            $duplicates[$ids[0].':'.$ids[1]] = $duplicate;
        }

        return DB::transaction(function () use ($suggestions, $manyFit, $duplicates) {
            DB::table('payment_suggestions')->delete();
            DB::table('payment_many_fits')->delete();
            DB::table('likely_duplicate_customers')->delete();
            $now = BusinessDate::instant(BusinessDate::now());
            $customerIds = [];
            foreach ($suggestions as $candidates) {
                array_push($customerIds, ...array_column($candidates, 'customer_id'));
            }
            foreach ($duplicates as $duplicate) {
                array_push($customerIds, ...$duplicate['customer_ids']);
            }
            $active = DB::table('customers')->whereIntegerInRaw('id', array_values(array_unique($customerIds)))->where('status', 'ACTIVE')
                ->pluck('id')->map(fn ($id): int => (int) $id)->flip();
            $waiting = DB::table('mpesa_transactions')->whereIntegerInRaw('id', [...array_keys($suggestions), ...array_keys($manyFit)])->where('status', MpesaTransaction::NEEDS_REVIEW)
                ->pluck('id')->map(fn ($id): int => (int) $id)->flip();

            $kept = ['suggestions' => 0, 'many_fit' => 0, 'duplicates' => 0];
            foreach ($manyFit as $transactionId => $many) {
                if ($waiting->has($transactionId)) {
                    DB::table('payment_many_fits')->insert(['mpesa_transaction_id' => $transactionId, 'customers' => $many, 'found_at' => $now]);
                    $kept['many_fit']++;
                }
            }
            foreach ($suggestions as $transactionId => $candidates) {
                if (! $waiting->has($transactionId)) {
                    continue;
                }
                $rank = 0;
                foreach ($candidates as $candidate) {
                    if (! $active->has($candidate['customer_id'])) {
                        continue;
                    }
                    DB::table('payment_suggestions')->insert([
                        'mpesa_transaction_id' => $transactionId, 'customer_id' => $candidate['customer_id'], 'rank' => ++$rank,
                        'confidence' => $candidate['confidence'], 'score' => round((float) $candidate['score'], 2),
                        'reasons' => json_encode(array_map(fn (string $r) => mb_substr($r, 0, 500), $candidate['reasons']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        'found_at' => $now,
                    ]);
                }
                $kept['suggestions'] += $rank > 0 ? 1 : 0;
            }
            foreach ($duplicates as $duplicate) {
                [$first, $second] = $duplicate['customer_ids'];
                if (! $active->has($first) || ! $active->has($second)) {
                    continue;
                }
                DB::table('likely_duplicate_customers')->insert([
                    'customer_id' => $first, 'other_customer_id' => $second, 'confidence' => $duplicate['confidence'],
                    'reasons' => json_encode(array_map(fn (string $r) => mb_substr($r, 0, 500), $duplicate['reasons']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'found_at' => $now,
                ]);
                $kept['duplicates']++;
            }

            return $kept;
        });
    }

    /**
     * The kept suggestions for these payments, most likely first, keyed by payment: each row has customer_id, name,
     * customer_number, confidence, reasons (a list of sentences) and found_at (when, in business time: what the
     * reasons say about amounts owed was true then), for customers still active.
     *
     * @param  array<int>  $transactionIds
     * @return Collection<array-key, Collection<int, \stdClass>>
     */
    public function suggestionsFor(array $transactionIds): Collection
    {
        if ($transactionIds === []) {
            return collect();
        }

        return DB::table('payment_suggestions as s')->join('customers as c', 'c.id', '=', 's.customer_id')
            ->whereIntegerInRaw('s.mpesa_transaction_id', $transactionIds)->where('c.status', 'ACTIVE')
            ->orderBy('s.mpesa_transaction_id')->orderBy('s.rank')
            ->get(['s.mpesa_transaction_id', 's.customer_id', 'c.name', 'c.customer_number', 's.confidence', 's.reasons', 's.found_at'])
            ->map(function (\stdClass $row): object {
                $row->customer_id = (int) $row->customer_id;
                $row->reasons = array_values(array_filter((array) json_decode((string) $row->reasons, true), 'is_string'));
                $row->found_at = CarbonImmutable::parse((string) $row->found_at)->setTimezone(BusinessDate::timezone());

                return $row;
            })
            ->groupBy('mpesa_transaction_id');
    }

    /**
     * Payments for which more than three customers fit about as well, so none is suggested: keyed by payment, each with
     * customers (how many) and found_at (business time).
     *
     * @param  array<int>  $transactionIds
     * @return Collection<array-key, \stdClass>
     */
    public function manyFitFor(array $transactionIds): Collection
    {
        if ($transactionIds === []) {
            return collect();
        }

        return DB::table('payment_many_fits')->whereIntegerInRaw('mpesa_transaction_id', $transactionIds)
            ->get(['mpesa_transaction_id', 'customers', 'found_at'])
            ->map(function (\stdClass $row): object {
                $row->customers = (int) $row->customers;
                $row->found_at = CarbonImmutable::parse((string) $row->found_at)->setTimezone(BusinessDate::timezone());

                return $row;
            })
            ->keyBy('mpesa_transaction_id');
    }

    /** @phpstan-assert-if-true list<mixed> $value */
    private static function isList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value);
    }

    /** A non-empty list of sentences. */
    private static function sentences(mixed $reasons): bool
    {
        if (! self::isList($reasons) || $reasons === []) {
            return false;
        }
        foreach ($reasons as $reason) {
            if (! is_string($reason) || trim($reason) === '') {
                return false;
            }
        }

        return true;
    }
}
