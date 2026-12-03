<?php

namespace App\Mpesa;

use App\Models\Payment;
use App\Support\BusinessDate;
use App\Support\RustTools;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** @phpstan-import-type Reconciliation from StatementReconciliation */
final class RustReconciliation
{
    /**
     * @param  list<string>  $paths
     * @param  array<string,mixed>  $ledger
     */
    private function run(array $paths, array $ledger): ProcessResult
    {
        return Process::timeout(max(1, (int) config('mpesa.statement.reconciler_timeout', 30)))->input(json_encode($ledger, JSON_THROW_ON_ERROR))->run([
            (string) config('mpesa.statement.reconciler_binary'), '--json', ...(count($paths) === 2 ? ['--pair'] : []), ...$paths,
            (string) config('mpesa.statement.max_rows'), BusinessDate::timezone(), '-',
        ]);
    }

    /** @param list<string> $paths */
    public function compareRejection(array $paths, ValidationException $php): void
    {
        $agreed = false;
        try {
            $result = $this->run($paths, ['format' => count($paths), 'ranges' => [], 'from' => '', 'to' => '', 'codes' => [], 'ignored' => [], 'payments' => []]);
            // Compare the staff-facing validation message too. Wording changes count as a disagreement.
            $agreed = $result->exitCode() === 2 && strtok($result->errorOutput(), "\n") === ($php->errors()['statement'][0] ?? null);
        } catch (\Throwable) {
            // PHP's original validation error still goes back to the uploader.
        }
        RustTools::recordComparison('statement-reconciler', $agreed);
        if (! $agreed) {
            Log::warning('Statement reconciliations differ.', ['fields' => ['validation']]);
        }
    }

    /**
     * @param  array<string, mixed>  $ledger
     * @param  Collection<int, Payment>  $payments
     * @param  list<array{row?:int,file?:int,receipt:string,paid_at:CarbonImmutable,amount:string,payer:?string,account:?string}>  $rows
     * @return Reconciliation
     */
    public function report(string $path, array $ledger, Collection $payments, array $rows, ?OverlappingStatements $pair = null): array
    {
        $result = $this->run($pair->paths ?? [$path], $ledger);
        if (! in_array($result->exitCode(), [0, 1], true)) {
            throw new RuntimeException('The statement reconciler could not complete.');
        }
        $raw = json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($raw) || ($raw['from'] ?? null) !== $ledger['from'] || ($raw['to'] ?? null) !== $ledger['to']
            || ! is_int($raw['statement_count'] ?? null) || ! is_int($raw['recorded_count'] ?? null)
            || $raw['statement_count'] < 0 || ($raw['statement_count'] === 0) !== ($rows === []) || $raw['recorded_count'] < 0) {
            throw new RuntimeException('Invalid reconciliation totals.');
        }
        $money = static function (mixed $value): string {
            if (! is_string($value) || preg_match('/\A\d+\.\d{2}\z/', $value) !== 1) {
                throw new RuntimeException('Invalid reconciliation amount.');
            }

            return $value;
        };
        $list = static function (mixed $value): array {
            if (! is_array($value) || ! array_is_list($value)) {
                throw new RuntimeException('Invalid reconciliation findings.');
            }

            return $value;
        };
        $payment = static function (mixed $id) use ($payments): Payment {
            if (! is_int($id) || ($payment = $payments->get($id)) === null) {
                throw new RuntimeException('Unknown reconciliation payment.');
            }

            return $payment;
        };
        $report = [
            'from' => $raw['from'], 'to' => $raw['to'], 'statement_total' => $money($raw['statement_total'] ?? null),
            'statement_count' => $raw['statement_count'], 'recorded_total' => $money($raw['recorded_total'] ?? null), 'recorded_count' => $raw['recorded_count'],
            'not_on_statement' => [], 'not_recorded' => [], 'amounts_differ' => [], 'reversed_but_recorded' => [], 'without_code' => [],
        ];
        foreach ($list($raw['not_on_statement'] ?? null) as $id) {
            $p = $payment($id);
            $report['not_on_statement'][] = StatementReconciliation::payment($p) + ['reference' => array_key_first([StatementReconciliation::code((string) $p->transaction_reference) => true])];
        }
        $sourceRows = [];
        foreach ($rows as $source) {
            if (isset($source['row'])) {
                $sourceRows[$source['file'] ?? 1][$source['row']] = $source;
            }
        }
        foreach ($list($raw['not_recorded'] ?? null) as $item) {
            $file = $pair === null ? 1 : ($item['file'] ?? null);
            $record = $item['row'] ?? null;
            $row = is_int($file) && is_int($record) ? ($sourceRows[$file][$record] ?? null) : null;
            if ($row === null || $row['receipt'] !== ($item['receipt'] ?? null)) {
                throw new RuntimeException('Unknown reconciliation statement row.');
            }
            $report['not_recorded'][] = ['receipt' => array_key_first([$row['receipt'] => true]), 'amount' => $money($item['amount']),
                'paid_at' => $row['paid_at']->setTimezone(BusinessDate::timezone())->format('j M Y H:i'), 'payer' => $row['payer'], 'account' => $row['account']];
        }
        foreach (['amounts_differ', 'reversed_but_recorded'] as $key) {
            foreach ($list($raw[$key] ?? null) as $item) {
                $ids = array_map(fn ($id): int => $payment($id)->id, $list($item['payment_ids'] ?? null));
                if ($ids === [] || ! is_string($item['receipt'] ?? null)) {
                    throw new RuntimeException('Unknown reconciliation receipt.');
                }
                // PHP uses receipt codes as array keys, including historical ten-digit numeric codes.
                $entry = ['receipt' => array_key_first([$item['receipt'] => true])];
                if ($key === 'amounts_differ') {
                    $entry['statement'] = $money($item['statement'] ?? null);
                }
                $report[$key][] = $entry + ['recorded' => $money($item['recorded'] ?? null), 'payment_ids' => $ids];
            }
        }
        foreach ($list($raw['without_code'] ?? null) as $id) {
            $report['without_code'][] = StatementReconciliation::payment($payment($id));
        }

        if ($pair !== null) {
            // The labels must identify exactly the source records Laravel received. Fall back on any disagreement.
            $review = $list($raw['review_receipts'] ?? null);
            $details = [];
            foreach ($review as $index => $item) {
                if ($item['different_amounts'] ?? false) {
                    $details[$index] = [];
                    foreach ($list($item['payment_ids'] ?? null) as $id) {
                        $p = $payment($id);
                        if (StatementReconciliation::code((string) $p->transaction_reference) !== $item['receipt']) {
                            throw new RuntimeException('The recorded payment belongs to another receipt.');
                        }
                        $details[$index][] = StatementReconciliation::payment($p);
                    }
                    unset($review[$index]['payment_ids']);
                }
            }
            if (($raw['overlaps'] ?? null) !== $pair->overlaps || $review !== $pair->review) {
                throw new RuntimeException('The tools disagree on the source records.');
            }
            foreach ($details as $index => $recorded) {
                $review[$index]['recorded_payments'] = $recorded;
            }
            $report['overlaps'] = $pair->overlaps;
            $report['review_receipts'] = $review;
            $report['ranges'] = $pair->ranges;
        }

        /** @var Reconciliation $report */
        return $report;
    }
}
