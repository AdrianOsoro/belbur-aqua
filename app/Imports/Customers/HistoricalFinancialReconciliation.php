<?php

namespace App\Imports\Customers;

use App\Models\CustomerImportBatch;
use App\Models\CustomerImportFinancialRow;
use App\Models\CustomerImportRow;
use App\Models\HistoricalFinancialAuditEvent;
use App\Models\HistoricalFinancialEntry;
use App\Models\HistoricalFinancialMigrationConfigRevision;
use App\Models\HistoricalFinancialReconciliationReport;
use App\Models\User;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Produces a preserved evidence comparison, not an accounting balance calculation. */
final class HistoricalFinancialReconciliation
{
    public function run(CustomerImportBatch $batch, User $actor): HistoricalFinancialReconciliationReport
    {
        $fresh = $actor->fresh();
        if (! $fresh instanceof User || ! $fresh->active || $fresh->role !== 'ADMIN') {
            throw ValidationException::withMessages(['authorization' => 'An active administrator is required.']);
        }

        return DB::transaction(function () use ($batch, $actor): HistoricalFinancialReconciliationReport {
            $lockedActor = User::query()->whereKey($actor->getKey())->lockForUpdate()->first();
            if (! $lockedActor instanceof User || ! $lockedActor->active || $lockedActor->role !== 'ADMIN') {
                throw ValidationException::withMessages(['authorization' => 'Administrator access changed before reconciliation.']);
            }
            $lockedBatch = CustomerImportBatch::query()->whereKey($batch->getKey())->lockForUpdate()->firstOrFail();
            $entries = HistoricalFinancialEntry::query()->where('batch_id', $lockedBatch->getKey())->orderBy('source_row')->get();
            $masterRows = CustomerImportRow::query()->where('batch_id', $lockedBatch->getKey())->get();
            $masterById = [];
            foreach ($masterRows as $master) {
                $legacyId = (string) ($master->normalized_values['CustomerID'] ?? $master->source_values['CustomerID'] ?? '');
                if ($legacyId !== '') {
                    $masterById[$legacyId] = $master->normalized_values;
                }
            }
            $grouped = $entries->groupBy(fn (HistoricalFinancialEntry $entry) => $entry->legacy_customer_id ?? '[UNMATCHED]');
            $customers = [];
            foreach ($grouped as $legacyId => $customerEntries) {
                $billsByMonth = [];
                $paymentsByMonth = [];
                $sums = ['original_bills' => '0.00', 'Payments_Log_receipts' => '0.00', 'connection_fee_fields' => [], 'fee_payment_log' => '0.00'];
                $exceptions = [];
                foreach ($customerEntries as $entry) {
                    $values = $this->evidenceValues($entry);
                    $rowIssues = $this->evidenceIssues($entry);
                    if ($entry->entry_type === 'HISTORICAL_BILL') {
                        $amount = $this->amount($values['Bill'] ?? null);
                        if ($amount !== null) {
                            $sums['original_bills'] = Decimal::add($sums['original_bills'], $amount, 2);
                        }
                        $period = (string) ($values['BillMonth'] ?? 'UNKNOWN');
                        $paidEvidence = $this->amount($values['PaidAmount'] ?? null);
                        if ($paidEvidence !== null) {
                            $billsByMonth[$period] = Decimal::add($billsByMonth[$period] ?? '0.00', $paidEvidence, 2);
                        }
                    } elseif ($entry->entry_type === 'HISTORICAL_RECEIPT') {
                        $amount = $this->amount($values['AmountPaid'] ?? null);
                        if ($amount !== null) {
                            $sums['Payments_Log_receipts'] = Decimal::add($sums['Payments_Log_receipts'], $amount, 2);
                            $period = (string) ($values['BillMonth'] ?? 'UNKNOWN');
                            $paymentsByMonth[$period] = Decimal::add($paymentsByMonth[$period] ?? '0.00', $amount, 2);
                        }
                    } elseif ($entry->entry_type === 'HISTORICAL_FEE_ASSESSMENT') {
                        foreach (['StandardFee', 'PipingFee', 'RequiredFee', 'AmountPaid', 'PipingFeePaid', 'TotalPaid', 'Balance'] as $field) {
                            $amount = $this->amount($values[$field] ?? null);
                            if ($amount !== null) {
                                $sums['connection_fee_fields'][$field] = Decimal::add($sums['connection_fee_fields'][$field] ?? '0.00', $amount, 2);
                            }
                        }
                    } elseif ($entry->entry_type === 'HISTORICAL_FEE_PAYMENT') {
                        $amount = $this->amount($values['AmountPaid'] ?? null);
                        if ($amount !== null) {
                            $sums['fee_payment_log'] = Decimal::add($sums['fee_payment_log'], $amount, 2);
                        }
                    }
                    if ($rowIssues !== []) {
                        $exceptions[] = ['sheet' => $entry->source_sheet, 'row' => $entry->source_row, 'issues' => $rowIssues];
                    }
                }
                $monthly = [];
                foreach (array_unique([...array_keys($billsByMonth), ...array_keys($paymentsByMonth)]) as $month) {
                    $billPaid = $billsByMonth[$month] ?? null;
                    $receipts = $paymentsByMonth[$month] ?? null;
                    $monthly[$month] = ['Readings_Bills.PaidAmount' => $billPaid, 'Payments_Log.AmountPaid' => $receipts, 'difference' => $billPaid !== null && $receipts !== null ? Decimal::subtract($billPaid, $receipts, 2) : null, 'status' => $billPaid === null || $receipts === null ? 'MISSING_COMPARISON_SIDE' : (Decimal::compare($billPaid, $receipts, 2) === 0 ? 'MATCHED_TOTAL_ONLY' : 'DIFFERENCE_REQUIRES_REVIEW')];
                }
                $masterValues = $masterById[(string) $legacyId] ?? [];
                $customers[$legacyId] = [
                    'identity_match' => $legacyId === '[UNMATCHED]' ? 'UNMATCHED' : 'LEGACY_ID_ONLY',
                    'source_opening_arrears' => $masterValues['OpeningArrears'] ?? null,
                    'source_opening_reading' => $masterValues['OpeningReading'] ?? null,
                    'source_sums_not_balance' => $sums,
                    'monthly_paid_amount_comparison' => $monthly,
                    'ledger_entry_count' => $customerEntries->count(),
                    'unresolved_exception_count' => count($exceptions),
                    'exceptions' => $exceptions,
                    'accounting_status' => 'EVIDENCE_ONLY_NOT_AN_APPROVED_CLOSING_BALANCE',
                ];
            }
            $latestConfig = HistoricalFinancialMigrationConfigRevision::query()->where('batch_id', $lockedBatch->getKey())->orderByDesc('revision_number')->first();
            $reportData = [
                'generated_at' => now()->toIso8601String(),
                'source_manifest_hash' => $lockedBatch->financial_manifest_hash,
                'billing_boundary' => $latestConfig === null ? null : ['final_legacy_month' => (string) $latestConfig->final_legacy_billing_month, 'first_belbur_month' => (string) $latestConfig->first_belbur_billing_month, 'cutover_effective_date' => (string) $latestConfig->cutover_effective_date, 'config_hash' => $latestConfig->config_hash],
                'financial_rows_without_ledger_entries' => max(0, CustomerImportFinancialRow::query()->where('batch_id', $lockedBatch->getKey())->count() - $entries->count()),
                'customers' => $customers,
                'limitations' => ['No signs or accounting mappings are inferred.', 'Readings_Bills.PaidAmount is reconciliation evidence only; Payments_Log remains the receipt source.', 'Monthly matching is aggregate-only and does not establish receipt-to-bill allocations.', 'No account balance, opening adjustment, live payment, bill or fee was created.'],
            ];
            $revision = ((int) HistoricalFinancialReconciliationReport::query()->where('batch_id', $lockedBatch->getKey())->max('revision_number')) + 1;
            $hash = hash('sha256', json_encode([$lockedBatch->financial_manifest_hash, $reportData], JSON_THROW_ON_ERROR));
            $report = HistoricalFinancialReconciliationReport::query()->create([
                'batch_id' => $lockedBatch->getKey(), 'revision_number' => $revision, 'generated_by' => $lockedActor->getKey(),
                'source_manifest_hash' => (string) $lockedBatch->financial_manifest_hash, 'report' => $reportData, 'report_hash' => $hash,
            ]);
            $last = HistoricalFinancialAuditEvent::query()->where('batch_id', $lockedBatch->getKey())->orderByDesc('sequence_number')->lockForUpdate()->first();
            $sequence = $last === null ? 1 : $last->sequence_number + 1;
            $at = now()->utc();
            $payload = ['batch_id' => $lockedBatch->getKey(), 'sequence_number' => $sequence, 'actor_id' => $lockedActor->getKey(), 'event_type' => 'RECONCILIATION_REPORT_CREATED', 'subject_type' => 'HistoricalFinancialReconciliationReport', 'subject_key' => (string) $report->getKey(), 'metadata' => ['revision' => $revision, 'report_hash' => $hash, 'customer_count' => count($customers)], 'previous_hash' => $last?->event_hash, 'recorded_at' => $at->toISOString()];
            HistoricalFinancialAuditEvent::query()->create($payload + ['event_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR))]);

            return $report;
        }, attempts: 3);
    }

    /** @return array<string,mixed> */
    private function evidenceValues(HistoricalFinancialEntry $entry): array
    {
        $evidence = $entry->getAttribute('reviewed_evidence');
        $values = is_array($evidence) ? ($evidence['values'] ?? []) : [];

        return is_array($values) ? $values : [];
    }

    /** @return list<string> */
    private function evidenceIssues(HistoricalFinancialEntry $entry): array
    {
        $evidence = $entry->getAttribute('reviewed_evidence');
        $issues = is_array($evidence) ? ($evidence['issues'] ?? []) : [];

        return is_array($issues) ? array_values(array_filter($issues, 'is_string')) : [];
    }

    private function amount(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/\A[+-]?(?:[0-9]+(?:\.[0-9]{1,2})?|\.[0-9]{1,2})\z/D', $value) !== 1) {
            return null;
        }

        return Decimal::normalize($value, 2);
    }
}
