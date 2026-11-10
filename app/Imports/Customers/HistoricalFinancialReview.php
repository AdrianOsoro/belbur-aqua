<?php

namespace App\Imports\Customers;

use App\Models\Connection;
use App\Models\CustomerIdentityBinding;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportRun;
use App\Models\HistoricalConnectionCutoverRevision;
use App\Models\HistoricalFinancialAllocationDecision;
use App\Models\HistoricalFinancialAuditEvent;
use App\Models\HistoricalFinancialDuplicateDecision;
use App\Models\HistoricalFinancialEntry;
use App\Models\HistoricalFinancialEntryReviewDecision;
use App\Models\HistoricalFinancialMigrationConfigRevision;
use App\Models\User;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Append-only administrator review operations for historical evidence; never posts to live accounting tables. */
final class HistoricalFinancialReview
{
    /** @param array<string,string|null> $mappings */
    public function saveConfiguration(CustomerImportBatch $batch, User $actor, ?string $finalMonth, ?string $firstMonth, ?string $effectiveDate, array $mappings, string $reason): HistoricalFinancialMigrationConfigRevision
    {
        $this->assertActor($actor);
        $this->assertReason($reason);
        $finalMonth = $this->monthDate($finalMonth, 'final_legacy_billing_month');
        $firstMonth = $this->monthDate($firstMonth, 'first_belbur_billing_month');
        $effectiveDate = $this->date($effectiveDate, 'cutover_effective_date');
        if (($finalMonth === null) !== ($firstMonth === null)) {
            throw ValidationException::withMessages(['billing_boundary' => 'Set both billing months or leave both unset.']);
        }
        if ($finalMonth !== null && ! Carbon::parse($finalMonth)->startOfMonth()->addMonth()->equalTo(Carbon::parse($firstMonth)->startOfMonth())) {
            throw ValidationException::withMessages(['billing_boundary' => 'The first Belbur billing month must immediately follow the final legacy billing month.']);
        }
        foreach ($mappings as $field => $mapping) {
            if (! preg_match('/\A[A-Za-z][A-Za-z0-9_]{0,79}\z/D', $field) || ($mapping !== null && mb_strlen($mapping) > 100)) {
                throw ValidationException::withMessages(['field_mappings' => 'Mapping names and values must be plain bounded text.']);
            }
        }

        return DB::transaction(function () use ($batch, $actor, $finalMonth, $firstMonth, $effectiveDate, $mappings, $reason): HistoricalFinancialMigrationConfigRevision {
            $this->lockActor($actor);
            $lockedBatch = CustomerImportBatch::query()->whereKey($batch->getKey())->lockForUpdate()->firstOrFail();
            $previous = HistoricalFinancialMigrationConfigRevision::query()->where('batch_id', $lockedBatch->getKey())->orderByDesc('revision_number')->first();
            $number = $previous === null ? 1 : $previous->revision_number + 1;
            $evidence = ['batch' => $lockedBatch->getKey(), 'revision' => $number, 'final_month' => $finalMonth, 'first_month' => $firstMonth, 'effective_date' => $effectiveDate, 'mappings' => $mappings, 'reason' => trim($reason)];
            $revision = HistoricalFinancialMigrationConfigRevision::query()->create([
                'batch_id' => $lockedBatch->getKey(), 'revision_number' => $number, 'edited_by' => $actor->getKey(), 'reason' => trim($reason),
                'final_legacy_billing_month' => $finalMonth, 'first_belbur_billing_month' => $firstMonth, 'cutover_effective_date' => $effectiveDate,
                'field_mappings' => $mappings, 'config_hash' => hash('sha256', json_encode($evidence, JSON_THROW_ON_ERROR)),
            ]);
            $this->audit($lockedBatch, $actor, 'CONFIGURATION_REVISED', 'HistoricalFinancialMigrationConfigRevision', (string) $revision->getKey(), $evidence);

            return $revision;
        }, attempts: 3);
    }

    public function saveCutover(CustomerImportBatch $batch, Connection $connection, User $actor, string $reading, string $date, bool $billingEligible, string $reason): HistoricalConnectionCutoverRevision
    {
        $this->assertActor($actor);
        $this->assertReason($reason);
        if (preg_match('/\A(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,4})?\z/D', $reading) !== 1) {
            throw ValidationException::withMessages(['opening_reading' => 'Enter a verified non-negative meter reading with up to four decimal places.']);
        }
        $date = $this->date($date, 'reading_date') ?? throw ValidationException::withMessages(['reading_date' => 'A verified reading date is required.']);

        return DB::transaction(function () use ($batch, $connection, $actor, $reading, $date, $billingEligible, $reason): HistoricalConnectionCutoverRevision {
            $this->lockActor($actor);
            $lockedBatch = CustomerImportBatch::query()->whereKey($batch->getKey())->lockForUpdate()->firstOrFail();
            $lockedConnection = Connection::query()->with('customer')->whereKey($connection->getKey())->lockForUpdate()->firstOrFail();
            $identityRuns = CustomerImportRun::query()->where('batch_id', $lockedBatch->getKey())->where('stage', 'IDENTITY')->select('id');
            $bindingExists = CustomerIdentityBinding::query()->whereIn('run_id', $identityRuns)
                ->where('customer_id', $lockedConnection->customer_id)
                ->where('legacy_customer_id', $lockedConnection->customer?->legacy_customer_id)->exists();
            if (! $bindingExists) {
                throw ValidationException::withMessages(['connection' => 'The connection is not authoritatively bound to a customer identity in this batch.']);
            }
            if ($billingEligible) {
                $config = HistoricalFinancialMigrationConfigRevision::query()->where('batch_id', $lockedBatch->getKey())->orderByDesc('revision_number')->first();
                if ($lockedConnection->customer?->migration_hold || $lockedConnection->status !== 'ACTIVE' || $lockedConnection->meterInstallations()->doesntExist()
                    || $config?->final_legacy_billing_month === null || $config->first_belbur_billing_month === null || $config->cutover_effective_date === null) {
                    throw ValidationException::withMessages(['billing_eligible' => 'Billing readiness requires an active, installed connection, released migration hold, and complete reviewed billing boundary configuration. This save does not activate billing.']);
                }
            }
            $number = ((int) HistoricalConnectionCutoverRevision::query()->where('batch_id', $lockedBatch->getKey())->where('connection_id', $lockedConnection->getKey())->max('revision_number')) + 1;
            $evidence = ['batch' => $lockedBatch->getKey(), 'connection' => $lockedConnection->getKey(), 'revision' => $number, 'opening_reading' => $reading, 'reading_date' => $date, 'billing_eligible' => $billingEligible, 'reason' => trim($reason)];
            $revision = HistoricalConnectionCutoverRevision::query()->create([
                'batch_id' => $lockedBatch->getKey(), 'connection_id' => $lockedConnection->getKey(), 'revision_number' => $number,
                'edited_by' => $actor->getKey(), 'reason' => trim($reason), 'opening_reading' => $reading, 'reading_date' => $date,
                'billing_eligible' => $billingEligible, 'cutover_hash' => hash('sha256', json_encode($evidence, JSON_THROW_ON_ERROR)),
            ]);
            $this->audit($lockedBatch, $actor, 'CONNECTION_CUTOVER_REVISED', 'Connection', (string) $lockedConnection->getKey(), $evidence);

            return $revision;
        }, attempts: 3);
    }

    public function decideEntry(HistoricalFinancialEntry $entry, User $actor, string $decision, string $reason): HistoricalFinancialEntryReviewDecision
    {
        $this->assertActor($actor);
        $this->assertReason($reason);
        if (! in_array($decision, ['READY', 'WITHHELD', 'NEEDS_REVIEW'], true)) {
            throw ValidationException::withMessages(['decision' => 'Choose a supported historical evidence review status.']);
        }

        return DB::transaction(function () use ($entry, $actor, $decision, $reason): HistoricalFinancialEntryReviewDecision {
            $this->lockActor($actor);
            $locked = HistoricalFinancialEntry::query()->whereKey($entry->getKey())->lockForUpdate()->firstOrFail();
            $lockedBatch = CustomerImportBatch::query()->whereKey($locked->batch_id)->lockForUpdate()->firstOrFail();
            $number = ((int) HistoricalFinancialEntryReviewDecision::query()->where('entry_id', $locked->getKey())->max('revision_number')) + 1;
            $payload = ['entry' => $locked->getKey(), 'revision' => $number, 'decision' => $decision, 'reason' => trim($reason)];
            $review = HistoricalFinancialEntryReviewDecision::query()->create([
                'entry_id' => $locked->getKey(), 'revision_number' => $number, 'decided_by' => $actor->getKey(),
                'decision' => $decision, 'reason' => trim($reason), 'decision_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
            ]);
            $this->audit($lockedBatch, $actor, 'ENTRY_REVIEW_DECIDED', 'HistoricalFinancialEntry', (string) $locked->getKey(), $payload);

            return $review;
        }, attempts: 3);
    }

    public function decideDuplicate(HistoricalFinancialEntry $first, HistoricalFinancialEntry $second, User $actor, string $decision, string $reason): HistoricalFinancialDuplicateDecision
    {
        $this->assertActor($actor);
        $this->assertReason($reason);
        if ($first->is($second) || ! in_array($decision, ['DISTINCT_LEGITIMATE', 'CONFIRMED_DUPLICATE', 'UNRESOLVED'], true)) {
            throw ValidationException::withMessages(['duplicate' => 'Select two different entries and a valid duplicate classification.']);
        }

        return DB::transaction(function () use ($first, $second, $actor, $decision, $reason): HistoricalFinancialDuplicateDecision {
            $this->lockActor($actor);
            $ids = [$first->getKey(), $second->getKey()];
            sort($ids, SORT_NUMERIC);
            $entries = HistoricalFinancialEntry::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($entries->count() !== 2 || $entries[0]->batch_id !== $entries[1]->batch_id) {
                throw ValidationException::withMessages(['duplicate' => 'Both records must be in the same batch.']);
            }
            $lockedBatch = CustomerImportBatch::query()->whereKey($entries[0]->batch_id)->lockForUpdate()->firstOrFail();
            $firstId = (int) $ids[0];
            $secondId = (int) $ids[1];
            $number = ((int) HistoricalFinancialDuplicateDecision::query()->where('first_entry_id', $firstId)->where('second_entry_id', $secondId)->max('revision_number')) + 1;
            $payload = ['first' => $firstId, 'second' => $secondId, 'revision' => $number, 'decision' => $decision, 'reason' => trim($reason)];
            $record = HistoricalFinancialDuplicateDecision::query()->create([
                'first_entry_id' => $firstId, 'second_entry_id' => $secondId, 'revision_number' => $number,
                'decided_by' => $actor->getKey(), 'decision' => $decision, 'reason' => trim($reason),
                'decision_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
            ]);
            $this->audit($lockedBatch, $actor, 'DUPLICATE_CLASSIFIED', 'HistoricalFinancialEntryPair', $firstId.':'.$secondId, $payload);

            return $record;
        }, attempts: 3);
    }

    /** @return array{proposed:int,ambiguous:int,no_evidence:int} */
    public function proposeEvidenceBasedAllocations(CustomerImportBatch $batch, User $actor): array
    {
        $this->assertActor($actor);
        $receipts = HistoricalFinancialEntry::query()->where('batch_id', $batch->getKey())->where('entry_type', 'HISTORICAL_RECEIPT')->get();
        $bills = HistoricalFinancialEntry::query()->where('batch_id', $batch->getKey())->where('entry_type', 'HISTORICAL_BILL')->get();
        $counts = ['proposed' => 0, 'ambiguous' => 0, 'no_evidence' => 0];
        foreach ($receipts as $receipt) {
            $receiptValues = $this->evidenceValues($receipt);
            $reference = trim((string) ($receiptValues['MpesaRef'] ?? ''));
            if ($reference === '' || $receipt->legacy_customer_id === null || $receipt->amount === null) {
                $counts['no_evidence']++;

                continue;
            }
            $matches = $bills->filter(function (HistoricalFinancialEntry $bill) use ($receipt, $reference): bool {
                if ($bill->legacy_customer_id !== $receipt->legacy_customer_id) {
                    return false;
                }
                $values = $this->evidenceValues($bill);

                return trim((string) ($values['MpesaRef'] ?? '')) === $reference;
            });
            if ($matches->count() !== 1) {
                $counts[$matches->count() > 1 ? 'ambiguous' : 'no_evidence']++;

                continue;
            }
            $target = $matches->first();
            if (! $target instanceof HistoricalFinancialEntry) {
                $counts['no_evidence']++;

                continue;
            }
            if (HistoricalFinancialAllocationDecision::query()->where('receipt_entry_id', $receipt->getKey())->where('target_entry_id', $target->getKey())->exists()) {
                continue;
            }
            $targetValues = $this->evidenceValues($target);
            $paidEvidence = $targetValues['PaidAmount'] ?? null;
            if (! is_string($paidEvidence) || preg_match('/\\A[0-9]+(?:\\.[0-9]{1,2})?\\z/D', $paidEvidence) !== 1 || Decimal::compare((string) $paidEvidence, '0.00', 2) <= 0) {
                $counts['no_evidence']++;

                continue;
            }
            $amount = Decimal::compare((string) $receipt->amount, (string) $paidEvidence, 2) <= 0 ? (string) $receipt->amount : (string) $paidEvidence;
            $this->decideAllocation($receipt, $target, $actor, 'PROPOSED', $amount, 'Proposed only from exact matching source MpesaRef plus customer ID and source PaidAmount evidence; requires administrator approval.');
            $counts['proposed']++;
        }

        return $counts;
    }

    public function decideAllocation(HistoricalFinancialEntry $receipt, ?HistoricalFinancialEntry $target, User $actor, string $decision, ?string $amount, string $reason): HistoricalFinancialAllocationDecision
    {
        $this->assertActor($actor);
        $this->assertReason($reason);
        if (! in_array($decision, ['PROPOSED', 'APPROVED', 'REJECTED', 'UNAPPLIED'], true)) {
            throw ValidationException::withMessages(['allocation' => 'Choose a valid allocation decision.']);
        }
        if (in_array($decision, ['PROPOSED', 'APPROVED'], true) && ($target === null || ! is_string($amount) || preg_match('/\A(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,2})?\z/D', $amount) !== 1 || Decimal::compare($amount, '0.00', 2) <= 0)) {
            throw ValidationException::withMessages(['allocation' => 'A positive amount and target entry are required for an allocation.']);
        }

        return DB::transaction(function () use ($receipt, $target, $actor, $decision, $amount, $reason): HistoricalFinancialAllocationDecision {
            $this->lockActor($actor);
            $lockedReceipt = HistoricalFinancialEntry::query()->whereKey($receipt->getKey())->lockForUpdate()->firstOrFail();
            if ($lockedReceipt->entry_type !== 'HISTORICAL_RECEIPT') {
                throw ValidationException::withMessages(['allocation' => 'Only a historical receipt can be allocated.']);
            }
            if ($target !== null) {
                $lockedTarget = HistoricalFinancialEntry::query()->whereKey($target->getKey())->lockForUpdate()->firstOrFail();
                if (! in_array($lockedTarget->entry_type, ['HISTORICAL_BILL', 'HISTORICAL_FEE_ASSESSMENT'], true) || $lockedTarget->batch_id !== $lockedReceipt->batch_id || (string) $lockedTarget->legacy_customer_id !== (string) $lockedReceipt->legacy_customer_id) {
                    throw ValidationException::withMessages(['allocation' => 'Allocation target must be a bill or fee for the same source customer in the same batch.']);
                }
            }
            $receiptAmount = $lockedReceipt->getAttribute('amount');
            if (in_array($decision, ['PROPOSED', 'APPROVED'], true) && (! is_string($amount) || ! is_string($receiptAmount) || Decimal::compare($amount, $receiptAmount, 2) > 0)) {
                throw ValidationException::withMessages(['allocation' => 'Allocation amount cannot exceed the receipt amount.']);
            }
            if ($decision === 'APPROVED') {
                if (! is_string($amount) || ! is_string($receiptAmount)) {
                    throw ValidationException::withMessages(['allocation' => 'Allocation amount cannot exceed the receipt amount.']);
                }
                $latestDecisions = HistoricalFinancialAllocationDecision::query()->where('receipt_entry_id', $lockedReceipt->getKey())->orderByDesc('revision_number')->get()->unique('target_entry_id');
                $approved = '0.00';
                foreach ($latestDecisions as $latestDecision) {
                    if ($latestDecision->decision === 'APPROVED') {
                        $approved = Decimal::add($approved, (string) $latestDecision->amount, 2);
                    }
                }
                $targetDecision = $latestDecisions->firstWhere('target_entry_id', $target->getKey());
                if ($targetDecision?->decision === 'APPROVED') {
                    $approved = Decimal::subtract($approved, (string) $targetDecision->amount, 2);
                }
                if (Decimal::compare(Decimal::add($approved, $amount, 2), $receiptAmount, 2) > 0) {
                    throw ValidationException::withMessages(['allocation' => 'Approved allocations cannot exceed the receipt amount.']);
                }
            }
            $lockedBatch = CustomerImportBatch::query()->whereKey($lockedReceipt->batch_id)->lockForUpdate()->firstOrFail();
            $revisionQuery = HistoricalFinancialAllocationDecision::query()->where('receipt_entry_id', $lockedReceipt->getKey());
            $target === null ? $revisionQuery->whereNull('target_entry_id') : $revisionQuery->where('target_entry_id', $target->getKey());
            $number = ((int) $revisionQuery->max('revision_number')) + 1;
            $payload = ['receipt' => $lockedReceipt->getKey(), 'target' => $target?->getKey(), 'revision' => $number, 'decision' => $decision, 'amount' => $amount, 'reason' => trim($reason)];
            $record = HistoricalFinancialAllocationDecision::query()->create([
                'receipt_entry_id' => $lockedReceipt->getKey(), 'target_entry_id' => $target?->getKey(), 'revision_number' => $number,
                'decided_by' => $actor->getKey(), 'decision' => $decision, 'amount' => $amount,
                'reason' => trim($reason), 'decision_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
            ]);
            $this->audit($lockedBatch, $actor, 'ALLOCATION_DECIDED', 'HistoricalFinancialEntry', (string) $lockedReceipt->getKey(), $payload);

            return $record;
        }, attempts: 3);
    }

    /** @return array<string,mixed> */
    private function evidenceValues(HistoricalFinancialEntry $entry): array
    {
        $evidence = $entry->getAttribute('reviewed_evidence');
        $values = is_array($evidence) ? ($evidence['values'] ?? []) : [];

        return is_array($values) ? $values : [];
    }

    private function assertActor(User $actor): void
    {
        $fresh = $actor->fresh();
        if (! $fresh instanceof User || ! $fresh->active || $fresh->role !== 'ADMIN') {
            throw ValidationException::withMessages(['authorization' => 'An active administrator is required.']);
        }
    }

    private function lockActor(User $actor): void
    {
        $locked = User::query()->whereKey($actor->getKey())->lockForUpdate()->first();
        if (! $locked instanceof User || ! $locked->active || $locked->role !== 'ADMIN') {
            throw ValidationException::withMessages(['authorization' => 'Administrator access changed before the review was saved.']);
        }
    }

    private function assertReason(string $reason): void
    {
        if (mb_strlen(trim($reason)) < 5 || mb_strlen(trim($reason)) > 1000) {
            throw ValidationException::withMessages(['reason' => 'Provide an audit reason between 5 and 1,000 characters.']);
        }
    }

    private function monthDate(?string $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (preg_match('/\A[0-9]{4}-(0[1-9]|1[0-2])\z/D', $value) !== 1) {
            throw ValidationException::withMessages([$field => 'Enter a valid YYYY-MM month.']);
        }

        return $value.'-01';
    }

    private function date(?string $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (preg_match('/\\A([0-9]{4})-([0-9]{2})-([0-9]{2})\\z/D', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw ValidationException::withMessages([$field => 'Enter a valid calendar date in YYYY-MM-DD format.']);
        }

        return $value;
    }

    /** @param array<string,mixed> $metadata */
    private function audit(CustomerImportBatch $batch, User $actor, string $type, string $subjectType, string $subjectKey, array $metadata): void
    {
        $last = HistoricalFinancialAuditEvent::query()->where('batch_id', $batch->getKey())->orderByDesc('sequence_number')->lockForUpdate()->first();
        $sequence = $last === null ? 1 : $last->sequence_number + 1;
        $at = now()->utc();
        $payload = ['batch_id' => $batch->getKey(), 'sequence_number' => $sequence, 'actor_id' => $actor->getKey(), 'event_type' => $type, 'subject_type' => $subjectType, 'subject_key' => $subjectKey, 'metadata' => $metadata, 'previous_hash' => $last?->event_hash, 'recorded_at' => $at->toISOString()];
        HistoricalFinancialAuditEvent::query()->create($payload + ['event_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR))]);
    }
}
