<?php

namespace App\Imports\Customers;

use App\Imports\Customers\Readers\ReaderMemoryBudget;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportRun;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Reconstructs the versioned plan without updating or reclassifying retained evidence. */
final class CustomerIdentityPlanVerifier
{
    public function __construct(
        private readonly CustomerIdentityPlanning $planning,
        private readonly CustomerIdentityReadiness $readiness,
    ) {}

    public function verify(CustomerImportRun $plan): CustomerImportRun
    {
        try {
            $plan = CustomerImportRun::query()->findOrFail($plan->id);
            if ($plan->stage !== 'IDENTITY' || $plan->status !== 'PLANNED' || $plan->execution_enabled
                || ! $plan->database_checked || $plan->policy_version !== CustomerIdentityPlanning::POLICY_VERSION
                || $plan->source_system !== CustomerIdentityReadiness::SOURCE_SYSTEM
                || ! in_array($plan->proposed_customer_status, ['ACTIVE', 'INACTIVE'], true)) {
                throw self::invalid();
            }
            $budget = new ReaderMemoryBudget;
            [$batch, $evidence] = $this->planning->verifiedEvidence(CustomerImportBatch::query()->findOrFail($plan->batch_id), $budget);
            if ($batch->source_checksum !== $plan->source_checksum || $batch->manifest_hash !== $plan->source_manifest_hash) {
                throw self::invalid();
            }
            $source = $this->readiness->assess(array_column($evidence, 'source'));
            $summary = ['total' => 0, 'ready' => 0, 'review_required' => 0, 'blocked' => 0, 'source_ready' => $source['summary']['source_ready']];
            $manifest = hash_init('sha256');
            hash_update($manifest, json_encode([
                $plan->policy_version, $plan->source_system, $plan->source_checksum,
                $plan->source_manifest_hash, $plan->proposed_customer_status,
            ], JSON_THROW_ON_ERROR));
            foreach ($plan->items()->orderBy('source_row')->orderBy('id')->limit(count($evidence) + 1)->cursor() as $item) {
                $budget->assertAvailable(1024 * 1024);
                $index = $summary['total'];
                $row = $source['rows'][$index] ?? null;
                if ($row === null || $item->batch_id !== $batch->id || $item->source_row_id !== $evidence[$index]['id']
                    || $item->source_row !== $row['source_row'] || $item->service_category !== $evidence[$index]['category']
                    || $item->execution_state !== 'NOT_ENABLED'
                    || ! in_array($item->identity_readiness, CustomerIdentityReadiness::STATES, true)
                    || ($row['identity_readiness'] === 'BLOCKED' && $item->identity_readiness !== 'BLOCKED')) {
                    throw self::invalid();
                }
                $payload = [
                    'CustomerID' => $row['identity']['CustomerID'], 'Name' => $row['identity']['Name'], 'Phone' => $row['identity']['Phone'],
                    'customer_status' => $plan->proposed_customer_status, 'migration_hold' => true,
                ];
                $legacy = $row['identity']['CustomerID'];
                $legacy = $legacy !== null && mb_strlen($legacy) <= 50 ? $legacy : null;
                $operationKey = $legacy === null ? null : hash('sha256', json_encode([$plan->source_system, $legacy], JSON_THROW_ON_ERROR));
                if ($item->identity_payload !== $payload || $item->legacy_customer_id !== $legacy
                    || $item->identity_fingerprint !== $row['identity_fingerprint'] || $item->operation_key !== $operationKey
                    || $item->payload_hash !== hash('sha256', json_encode([$plan->policy_version, $payload], JSON_THROW_ON_ERROR))) {
                    throw self::invalid();
                }
                $issues = array_map(static fn (array $issue): array => [
                    'code' => $issue['code'], 'field' => $issue['field'], 'message' => $issue['message'], 'severity' => $issue['severity'],
                ] + $issue, $item->issues);
                $content = [
                    'batch_id' => $batch->id, 'source_row_id' => $item->source_row_id,
                    'source_row' => $item->source_row, 'legacy_customer_id' => $legacy,
                    'identity_readiness' => $item->identity_readiness, 'identity_fingerprint' => $item->identity_fingerprint,
                    'payload_hash' => $item->payload_hash, 'operation_key' => $operationKey,
                    'identity_payload' => $payload, 'issues' => $issues,
                    'service_category' => $item->service_category, 'execution_state' => 'NOT_ENABLED',
                ];
                hash_update($manifest, json_encode($content, JSON_THROW_ON_ERROR));
                $summary['total']++;
                $summary[strtolower($item->identity_readiness)]++;
            }
            if ($summary['total'] !== count($evidence) || $summary != $plan->summary
                || ! hash_equals($plan->plan_hash, hash_final($manifest))) {
                throw self::invalid();
            }

            return $plan;
        } catch (Throwable) {
            throw self::invalid();
        }
    }

    public static function invalid(): ValidationException
    {
        return ValidationException::withMessages([
            'identity_execution' => 'The saved identity plan, source or approval is invalid or stale. Review the evidence and prepare a new plan.',
        ]);
    }
}
