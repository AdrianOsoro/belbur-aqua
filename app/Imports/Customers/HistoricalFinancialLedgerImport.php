<?php

namespace App\Imports\Customers;

use App\Models\CustomerIdentityBinding;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportFinancialRow;
use App\Models\CustomerImportRun;
use App\Models\HistoricalFinancialAuditEvent;
use App\Models\HistoricalFinancialEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Copies reviewed source evidence into the historical subledger only. It never calls operational finance services. */
final class HistoricalFinancialLedgerImport
{
    /**
     * @return array{inserted:int,already_present:int,needs_review:int}
     */
    public function stage(CustomerImportBatch $batch, User $actor): array
    {
        $currentActor = $actor->fresh();
        if (! $currentActor instanceof User || ! $currentActor->active || $currentActor->role !== 'ADMIN') {
            throw ValidationException::withMessages(['financial' => 'An active administrator is required.']);
        }
        foreach (['historical_financial_entries', 'historical_financial_audit_events', 'customer_import_financial_rows'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException('Historical financial ledger migrations are not installed. No evidence was written.');
            }
        }
        if (! is_string($batch->financial_manifest_hash) || preg_match('/\\A[a-f0-9]{64}\\z/D', $batch->financial_manifest_hash) !== 1) {
            throw ValidationException::withMessages(['financial' => 'The saved financial preview manifest is missing or invalid.']);
        }

        return DB::transaction(function () use ($batch, $actor): array {
            $lockedActor = User::query()->whereKey($actor->getKey())->lockForUpdate()->first();
            if (! $lockedActor instanceof User || ! $lockedActor->active || $lockedActor->role !== 'ADMIN') {
                throw ValidationException::withMessages(['financial' => 'Administrator authorization changed before ledger staging.']);
            }
            $lockedBatch = CustomerImportBatch::query()->whereKey($batch->getKey())->lockForUpdate()->firstOrFail();
            $counts = ['inserted' => 0, 'already_present' => 0, 'needs_review' => 0];

            CustomerImportFinancialRow::query()->where('batch_id', $lockedBatch->getKey())->orderBy('id')->chunkById(100, function ($rows) use (&$counts, $lockedBatch, $lockedActor): void {
                foreach ($rows as $row) {
                    $sourceKey = hash('sha256', implode("\0", [$lockedBatch->source_checksum, $row->source_sheet, (string) $row->source_row]));
                    DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$sourceKey]);
                    if (HistoricalFinancialEntry::query()->where('source_key', $sourceKey)->exists()) {
                        $counts['already_present']++;

                        continue;
                    }
                    [$type, $date, $period, $amount] = $this->derive($row);
                    $values = $row->normalized_values;
                    $revision = $row->revisions()->orderByDesc('revision_number')->first();
                    if ($revision !== null) {
                        $values = $revision->proposed_values;
                    }
                    $identityRunIds = CustomerImportRun::query()->where('batch_id', $lockedBatch->getKey())->where('stage', 'IDENTITY')->select('id');
                    $authoritativeBinding = isset($values['CustomerID'])
                        ? CustomerIdentityBinding::query()->whereIn('run_id', $identityRunIds)->where('legacy_customer_id', (string) $values['CustomerID'])->first()
                        : null;
                    $entry = HistoricalFinancialEntry::query()->create([
                        'batch_id' => $lockedBatch->getKey(),
                        'customer_id' => $authoritativeBinding?->customer_id,
                        'source_financial_row_id' => $row->getKey(),
                        'legacy_customer_id' => $values['CustomerID'] ?? null,
                        'source_sheet' => $row->source_sheet,
                        'source_row' => $row->source_row,
                        'entry_type' => $type,
                        'review_status' => 'NEEDS_REVIEW',
                        'source_key' => $sourceKey,
                        'source_fingerprint' => $row->fingerprint,
                        'source_evidence' => ['values' => $row->source_values, 'types' => $row->source_types, 'preview_manifest' => $lockedBatch->financial_manifest_hash],
                        'reviewed_evidence' => ['values' => $values, 'issues' => $row->issues],
                        'effective_date' => $date,
                        'billing_period' => $period,
                        'amount' => $amount,
                        'currency' => null,
                    ]);
                    $counts['inserted']++;
                    $counts['needs_review']++;
                    $this->audit($lockedBatch, $entry, (int) $lockedActor->getKey(), 'LEDGER_EVIDENCE_STAGED', ['source_sheet' => $row->source_sheet, 'source_row' => $row->source_row, 'review_status' => 'NEEDS_REVIEW']);
                }
            });

            return $counts;
        }, attempts: 3);
    }

    /** @return array{string,?string,?string,?string} */
    private function derive(CustomerImportFinancialRow $row): array
    {
        $values = $row->normalized_values;
        $revision = $row->revisions()->orderByDesc('revision_number')->first();
        if ($revision !== null) {
            $values = $revision->proposed_values;
        }
        $date = match ($row->source_sheet) {
            'Payments_Log', 'Connection_Fee_Payments_Log' => $this->isoDate($values['PaymentDate'] ?? null),
            default => null,
        };
        $periodValue = $values['BillMonth'] ?? null;
        $period = is_string($periodValue) && preg_match('/\A[0-9]{4}-(0[1-9]|1[0-2])\z/D', $periodValue) === 1 ? $periodValue.'-01' : null;
        [$type, $amountField] = match ($row->source_sheet) {
            'Readings_Bills' => ['HISTORICAL_BILL', 'Bill'],
            'Payments_Log' => ['HISTORICAL_RECEIPT', 'AmountPaid'],
            'Connection_Fees' => ['HISTORICAL_FEE_ASSESSMENT', null],
            'Connection_Fee_Payments_Log' => ['HISTORICAL_FEE_PAYMENT', 'AmountPaid'],
            'Reconnections' => ['HISTORICAL_RECONNECTION_EVIDENCE', null],
            default => ['HISTORICAL_ADJUSTMENT_EVIDENCE', null],
        };

        return [$type, $date, $period, $amountField !== null ? $this->validAmount($values[$amountField] ?? null) : null];
    }

    private function isoDate(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D', $value) !== 1) {
            return null;
        }
        [$year, $month, $day] = array_map('intval', explode('-', $value));

        return checkdate($month, $day, $year) ? $value : null;
    }

    private function validAmount(mixed $amount): ?string
    {
        return is_string($amount) && preg_match('/\A[+-]?(?:[0-9]+(?:\.[0-9]{1,2})?|\.[0-9]{1,2})\z/D', $amount) === 1 ? $amount : null;
    }

    /** @param array<string,mixed> $metadata */
    private function audit(CustomerImportBatch $batch, HistoricalFinancialEntry $entry, int $actorId, string $event, array $metadata): void
    {
        $last = HistoricalFinancialAuditEvent::query()->where('batch_id', $batch->getKey())->orderByDesc('sequence_number')->lockForUpdate()->first();
        $sequence = $last === null ? 1 : $last->sequence_number + 1;
        $previous = $last?->event_hash;
        $recordedAt = now()->utc();
        $payload = ['batch_id' => $batch->getKey(), 'sequence_number' => $sequence, 'actor_id' => $actorId, 'event_type' => $event, 'subject_type' => 'HistoricalFinancialEntry', 'subject_key' => (string) $entry->getKey(), 'metadata' => $metadata, 'previous_hash' => $previous, 'recorded_at' => $recordedAt->toISOString()];
        HistoricalFinancialAuditEvent::query()->create($payload + ['event_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR))]);
    }
}
