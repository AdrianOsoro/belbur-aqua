<?php

namespace App\Services;

use App\Queries\BillCheckExport;
use App\Support\BusinessDate;
use App\Support\RustTool;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Has bill-checker (belbur-aqua-rust) work every bill out again on its own, nightly, and keeps what it found
 * in bill_check_findings, and about reversed bills in reversal_check_findings, for the data health page
 * (Integrity\BillCheckerFindings). Only reads the billing data.
 *
 * Optional: without the binary (config billing.bill_checker_binary) it does nothing and says so.
 */
final class BillCheckService
{
    public function __construct(private readonly BillCheckExport $export) {}

    public function binary(): string
    {
        return $this->tool()->binary;
    }

    public function installed(): bool
    {
        return $this->tool()->installed();
    }

    private function tool(): RustTool
    {
        return RustTool::configured('bill-checker', 'billing.bill_checker_binary');
    }

    /** @return int|null findings kept, or null when bill-checker is not installed */
    public function run(): ?int
    {
        if (! $this->installed()) {
            return null;
        }
        $report = $this->tool()->reportOnFile(fn ($stream) => $this->export->write($stream, null), 600);
        if (! is_array($report['findings'] ?? null)) {
            throw new RuntimeException('bill-checker gave a report this app cannot read.');
        }

        // (A checker older than 0.5.0 does not look at reversals.)
        return $this->keep(array_values($report['findings']), array_values((array) ($report['reversal_findings'] ?? [])));
    }

    /**
     * Replace what was found with this report's findings. Bills gone since the export are skipped.
     *
     * @param  list<mixed>  $findings
     * @param  list<mixed>  $reversalFindings
     */
    public function keep(array $findings, array $reversalFindings = []): int
    {
        return DB::transaction(function () use ($findings, $reversalFindings) {
            DB::table('bill_check_findings')->delete();
            DB::table('reversal_check_findings')->delete();
            $now = BusinessDate::instant(BusinessDate::now());
            $kept = 0;
            $text = fn (mixed $value): ?string => is_string($value) ? mb_substr($value, 0, 100) : null;
            foreach ($findings as $finding) {
                if (! is_array($finding) || ! is_int($finding['bill_id'] ?? null) || ! is_string($finding['check'] ?? null)
                    || preg_match('/\A[a-z_]{1,30}\z/', $finding['check']) !== 1) {
                    throw new RuntimeException('bill-checker gave a finding this app cannot read.');
                }
                if (! DB::table('bills')->where('id', $finding['bill_id'])->exists()) {
                    continue;
                }
                DB::table('bill_check_findings')->insert([
                    'bill_id' => $finding['bill_id'], 'check' => $finding['check'],
                    'expected' => $text($finding['expected'] ?? null), 'actual' => $text($finding['actual'] ?? null), 'found_at' => $now,
                ]);
                $kept++;
            }
            $positions = [];
            foreach ($reversalFindings as $finding) {
                if (! is_array($finding) || ! is_int($finding['reversal_id'] ?? null) || ! is_string($finding['check'] ?? null)
                    || preg_match('/\A[a-z_]{1,30}\z/', $finding['check']) !== 1 || ! is_string($finding['expected'] ?? null) || ! is_string($finding['actual'] ?? null)) {
                    throw new RuntimeException('bill-checker gave a finding this app cannot read.');
                }
                // (A reversal is never removed, so one that is not here is not one of ours: fail, do not skip.)
                $positions[$finding['reversal_id']] = ($positions[$finding['reversal_id']] ?? -1) + 1;
                DB::table('reversal_check_findings')->insert([
                    'reading_reversal_id' => $finding['reversal_id'], 'position' => $positions[$finding['reversal_id']], 'check' => $finding['check'],
                    'expected' => $text($finding['expected']), 'actual' => $text($finding['actual']), 'found_at' => $now,
                ]);
                $kept++;
            }

            return $kept;
        });
    }
}
