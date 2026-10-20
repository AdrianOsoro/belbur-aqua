<?php

namespace App\Imports\Customers;

use App\Imports\Customers\Readers\CustomerSourceReader;
use App\Imports\Customers\Readers\ReaderLimits;
use App\Imports\Customers\Readers\ReaderMemoryBudget;
use App\Models\Customer;
use App\Models\CustomerIdentityBinding;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportEvent;
use App\Models\CustomerImportRun;
use App\Models\CustomerImportRunItem;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Read-only rehearsal or append-only planning, never execution. Target checks are advisory, not reservations.
 * A future executor must revalidate authorization, evidence and the live target under locks.
 *
 * @phpstan-import-type CustomerContext from CustomerIdentityReadiness
 * @phpstan-import-type BindingContext from CustomerIdentityReadiness
 * @phpstan-import-type IdentityRow from CustomerIdentityReadiness
 * @phpstan-import-type IdentityIssue from CustomerIdentityReadiness
 *
 * @phpstan-type SourceRow array{row_number:int,values:array<string,?string>,types:array<string,string>}
 * @phpstan-type EvidenceRow array{id:int,source_row:int,category:string,source:SourceRow}
 * @phpstan-type IdentitySummary array{total:int,ready:int,review_required:int,blocked:int,source_ready:int}
 * @phpstan-type DraftItem array{batch_id:string,source_row_id:int,source_row:int,legacy_customer_id:?string,identity_readiness:string,identity_fingerprint:string,payload_hash:string,operation_key:?string,identity_payload:array{CustomerID:?string,Name:?string,Phone:?string,customer_status:string,migration_hold:bool},issues:list<IdentityIssue>,service_category:string,execution_state:string}
 * @phpstan-type Draft array{batch:CustomerImportBatch,source_checksum:string,source_manifest_hash:string,plan_hash:string,summary:IdentitySummary,proposed_status:string,items:list<DraftItem>}
 */
class CustomerIdentityPlanning
{
    public const POLICY_VERSION = CustomerIdentityReadiness::POLICY_VERSION;

    private const CONTEXT_LIMIT = 10000;

    public function __construct(
        private readonly CustomerSourceReader $reader,
        private readonly CustomerIdentityReadiness $readiness,
    ) {}

    /**
     * Internal rehearsal only: no audit, authorization, reservations or persistence.
     * The caller owns transaction isolation; this also works in a read-only snapshot.
     * Items contain plaintext identity evidence and must remain private, never routed.
     *
     * @return Draft
     */
    public function draft(CustomerImportBatch $batch, string $proposedStatus): array
    {
        if (! in_array($proposedStatus, ['ACTIVE', 'INACTIVE'], true)) {
            throw $this->invalidPlan();
        }

        $budget = new ReaderMemoryBudget;
        [$batch, $evidence] = $this->verifiedEvidence($batch, $budget);
        $source = array_column($evidence, 'source');
        $sourceAssessment = $this->readiness->assess($source);
        [$customers, $bindings] = $this->targetContext($sourceAssessment['rows'], $budget);
        $assessment = $this->readiness->assess($source, $customers, $bindings, databaseChecked: true);

        return $this->buildDraft($batch, $evidence, $assessment, $proposedStatus, $budget);
    }

    public function prepare(CustomerImportBatch $batch, User $actor, string $proposedStatus): CustomerImportRun
    {
        $actor = CustomerImportPreview::assertAdministrator($actor);
        if (! in_array($proposedStatus, ['ACTIVE', 'INACTIVE'], true)) {
            throw $this->invalidPlan();
        }

        $budget = new ReaderMemoryBudget;
        [$batch, $evidence] = $this->verifiedEvidence($batch, $budget);
        $source = array_column($evidence, 'source');
        $sourceAssessment = $this->readiness->assess($source);

        return DB::transaction(function () use ($actor, $batch, $evidence, $source, $sourceAssessment, $proposedStatus, $budget): CustomerImportRun {
            $lockedActor = User::query()->whereKey($actor->id)->sharedLock()->first();
            if (! $lockedActor instanceof User || ! $lockedActor->active || $lockedActor->role !== 'ADMIN') {
                throw new AuthorizationException('Administrator access was revoked before planning.');
            }

            [$customers, $bindings] = $this->targetContext($sourceAssessment['rows'], $budget);
            $assessment = $this->readiness->assess($source, $customers, $bindings, databaseChecked: true);
            $draft = $this->buildDraft($batch, $evidence, $assessment, $proposedStatus, $budget);
            $run = CustomerImportRun::query()->create([
                'batch_id' => $batch->id, 'created_by' => $lockedActor->id,
                'stage' => 'IDENTITY', 'status' => 'PLANNED', 'execution_enabled' => false,
                'database_checked' => true, 'source_system' => CustomerIdentityReadiness::SOURCE_SYSTEM,
                'policy_version' => self::POLICY_VERSION, 'source_checksum' => $batch->source_checksum,
                'source_manifest_hash' => $batch->manifest_hash, 'plan_hash' => $draft['plan_hash'],
                'proposed_customer_status' => $proposedStatus, 'summary' => $draft['summary'],
            ]);
            foreach (array_chunk($draft['items'], 100) as $chunk) {
                $budget->assertAvailable(2 * 1024 * 1024);
                $attributes = [];
                foreach ($chunk as $item) {
                    $model = new CustomerImportRunItem($item + ['run_id' => $run->id]);
                    $model->setCreatedAt(now());
                    $model->setUpdatedAt(now());
                    $attributes[] = $model->getAttributes();
                }
                CustomerImportRunItem::query()->insert($attributes);
            }
            CustomerImportEvent::query()->create([
                'run_id' => $run->id, 'batch_id' => $batch->id, 'actor_id' => $lockedActor->id,
                'event_type' => 'IDENTITY_PLAN_PREPARED',
                'metadata' => [
                    'policy_version' => self::POLICY_VERSION, 'plan_hash' => $draft['plan_hash'],
                    'source_checksum' => $batch->source_checksum, 'summary' => $draft['summary'],
                    'execution_enabled' => false,
                ],
            ]);

            return $run;
        });
    }

    /**
     * @param  list<EvidenceRow>  $evidence
     * @param  array{rows:list<IdentityRow>,summary:IdentitySummary,database_checked:bool}  $assessment
     * @return Draft
     */
    private function buildDraft(CustomerImportBatch $batch, array $evidence, array $assessment, string $proposedStatus, ReaderMemoryBudget $budget): array
    {
        $items = [];
        $manifest = hash_init('sha256');
        hash_update($manifest, json_encode([
            self::POLICY_VERSION, CustomerIdentityReadiness::SOURCE_SYSTEM,
            $batch->source_checksum, $batch->manifest_hash, $proposedStatus,
        ], JSON_THROW_ON_ERROR));

        foreach ($assessment['rows'] as $index => $row) {
            $budget->assertAvailable(1024 * 1024);
            $payload = $row['identity'] + ['customer_status' => $proposedStatus, 'migration_hold' => true];
            $legacy = $row['identity']['CustomerID'];
            $legacy = $legacy !== null && mb_strlen($legacy) <= 50 ? $legacy : null;
            $item = [
                'batch_id' => $batch->id, 'source_row_id' => $evidence[$index]['id'],
                'source_row' => $row['source_row'], 'legacy_customer_id' => $legacy,
                'identity_readiness' => $row['identity_readiness'],
                'identity_fingerprint' => $row['identity_fingerprint'],
                'payload_hash' => hash('sha256', json_encode([self::POLICY_VERSION, $payload], JSON_THROW_ON_ERROR)),
                // A namespace + exact canonical ID, deliberately independent of file, row and payload.
                'operation_key' => $legacy === null ? null : hash('sha256', json_encode([CustomerIdentityReadiness::SOURCE_SYSTEM, $legacy], JSON_THROW_ON_ERROR)),
                'identity_payload' => $payload, 'issues' => $row['issues'],
                'service_category' => $evidence[$index]['category'], 'execution_state' => 'NOT_ENABLED',
            ];
            hash_update($manifest, json_encode($item, JSON_THROW_ON_ERROR));
            $items[] = $item;
        }

        return [
            'batch' => $batch, 'source_checksum' => $batch->source_checksum,
            'source_manifest_hash' => $batch->manifest_hash, 'plan_hash' => hash_final($manifest),
            'summary' => $assessment['summary'], 'proposed_status' => $proposedStatus, 'items' => $items,
        ];
    }

    /** @return array{CustomerImportBatch,list<EvidenceRow>} */
    public function verifiedEvidence(CustomerImportBatch $batch, ReaderMemoryBudget $budget): array
    {
        try {
            $batch = CustomerImportBatch::query()->find($batch->id);
            if (! $batch instanceof CustomerImportBatch || $batch->status !== 'PREVIEWED'
                || $batch->policy_version !== CustomerImportPreview::POLICY_VERSION
                || ! in_array($batch->source_type, ['csv', 'xlsx'], true)
                || $batch->error_code !== null) {
                throw $this->invalidPlan();
            }
            // Only the generated private batch path may be opened, never an arbitrary saved path.
            if ($batch->storage_path !== $batch->id.'/source.'.$batch->source_type) {
                throw $this->invalidPlan();
            }
            $path = Storage::disk('customer-imports')->path($batch->storage_path);
            if (! is_file($path) || ! hash_equals($batch->source_checksum, (string) hash_file('sha256', $path))) {
                throw $this->invalidPlan();
            }
            $source = $this->reader->read($path, $batch->source_type);
            if ($source['sheet'] !== $batch->sheet_name || $source['header_row'] !== $batch->header_row || $source['rows'] === []) {
                throw $this->invalidPlan();
            }
            $limit = (new ReaderLimits)->rows;
            $summary = ['total' => 0, 'ready' => 0, 'deferred' => 0, 'conflict' => 0, 'identical_retry' => 0];
            $manifest = hash_init('sha256');
            hash_update($manifest, $batch->policy_version.':'.$batch->source_checksum);
            $evidence = [];
            foreach ($batch->rows()->orderBy('source_row')->orderBy('id')->limit($limit + 1)->cursor() as $row) {
                $budget->assertAvailable(1024 * 1024);
                $original = $source['rows'][$summary['total']] ?? null;
                if ($original === null || ! in_array($row->category, CustomerImportPreview::CATEGORIES, true)
                    || $original['row_number'] !== $row->source_row
                    || array_replace(array_fill_keys(CustomerSourceReader::HEADERS, null), $original['values']) !== $row->source_values
                    || array_replace(array_fill_keys(CustomerSourceReader::HEADERS, 'text'), $original['types']) !== $row->source_types) {
                    throw $this->invalidPlan();
                }
                // Phase 1 normalization is a dated snapshot (for example, future-date checks).
                // Verify it, but do not reclassify it using today's service rules.
                $normalized = $row->normalized_values;
                if (! hash_equals($row->fingerprint, hash('sha256', json_encode([$batch->policy_version, $normalized], JSON_THROW_ON_ERROR)))) {
                    throw $this->invalidPlan();
                }
                hash_update($manifest, json_encode([$row->source_row, $row->fingerprint, $row->category, $this->phaseOneManifestIssues($row->issues)], JSON_THROW_ON_ERROR));
                $summary['total']++;
                $summary[strtolower($row->category)]++;
                $evidence[] = ['id' => $row->id, 'source_row' => $row->source_row, 'category' => $row->category, 'source' => $original];
            }
            if ($summary['total'] > $limit || $summary['total'] !== count($source['rows'])
                || $summary != $batch->summary || ! hash_equals($batch->manifest_hash, hash_final($manifest))) {
                throw $this->invalidPlan();
            }

            return [$batch, $evidence];
        } catch (Throwable) {
            // Never expose ciphertext, paths, customer values, parser details or query parameters.
            throw $this->invalidPlan();
        }
    }

    /**
     * Phase 1 v1 hashed insertion-ordered issue objects before storing them as JSONB.
     * JSONB reorders object keys, and IDENTICAL_PREVIEW used a different original order.
     * Reconstruct that version's serialization without changing any retained evidence.
     *
     * @param  list<array{code:string,field:string,message:string,severity:string}>  $issues
     * @return list<array{code:string,field:string,message:string,severity:string}>
     */
    private function phaseOneManifestIssues(array $issues): array
    {
        return array_map(static fn (array $issue): array => $issue['code'] === 'IDENTICAL_PREVIEW'
            ? ['code' => $issue['code'], 'field' => $issue['field'], 'severity' => $issue['severity'], 'message' => $issue['message']] + $issue
            : ['code' => $issue['code'], 'field' => $issue['field'], 'message' => $issue['message'], 'severity' => $issue['severity']] + $issue,
            $issues);
    }

    /**
     * Exact legacy IDs and actual name/phone pairs only; phone alone never adopts or merges.
     * Context is bounded even if a target contains many identical name/phone combinations.
     *
     * @param  list<IdentityRow>  $rows
     * @return array{list<CustomerContext>,list<BindingContext>}
     */
    private function targetContext(array $rows, ReaderMemoryBudget $budget): array
    {
        $ids = $pairs = $phones = [];
        foreach ($rows as $row) {
            $identity = $row['identity'];
            if ($identity['CustomerID'] !== null && mb_strlen($identity['CustomerID']) <= 50) {
                $ids['legacy:'.$identity['CustomerID']] = $identity['CustomerID'];
            }
            if ($identity['Name'] !== null && $identity['Phone'] !== null) {
                $pair = [mb_convert_case($identity['Name'], MB_CASE_FOLD, 'UTF-8'), $identity['Phone']];
                $pairs[json_encode($pair, JSON_THROW_ON_ERROR)] = true;
                $phones['phone:'.$identity['Phone']] = $identity['Phone'];
            }
        }
        $customers = $bindings = $boundIds = [];
        $columns = ['id', 'legacy_customer_id', 'name', 'phone', 'migration_hold'];
        foreach (array_chunk(array_values($ids), 500) as $chunk) {
            foreach (Customer::query()->select($columns)->whereIn('legacy_customer_id', $chunk)->limit(self::CONTEXT_LIMIT + 1)->get() as $customer) {
                $customers[$customer->id] = $this->customerContext($customer);
            }
            foreach (CustomerIdentityBinding::query()->where('source_system', CustomerIdentityReadiness::SOURCE_SYSTEM)
                ->whereIn('legacy_customer_id', $chunk)->get() as $binding) {
                $bindings[] = [
                    'source_system' => $binding->source_system, 'legacy_customer_id' => $binding->legacy_customer_id,
                    'customer_id' => $binding->customer_id, 'identity_fingerprint' => $binding->identity_fingerprint,
                ];
                $boundIds[$binding->customer_id] = $binding->customer_id;
            }
            $this->checkContextBudget($customers, $budget);
        }
        foreach (array_chunk(array_values($boundIds), 500) as $chunk) {
            foreach (Customer::query()->select($columns)->whereIn('id', $chunk)->get() as $customer) {
                $customers[$customer->id] = $this->customerContext($customer);
            }
            $this->checkContextBudget($customers, $budget);
        }
        foreach (array_chunk(array_values($phones), 500) as $chunk) {
            $budget->assertAvailable(8 * 1024 * 1024);
            // SQL lower() is not full Unicode case folding. Narrow by exact phone, then
            // retain only actual folded pairs in PHP; a shared phone alone is not a match.
            $matches = Customer::query()->select($columns)->whereIn('phone', $chunk)->limit(self::CONTEXT_LIMIT + 1)->get();
            if ($matches->count() > self::CONTEXT_LIMIT) {
                throw $this->invalidPlan();
            }
            foreach ($matches as $customer) {
                $pair = json_encode([mb_convert_case($customer->name, MB_CASE_FOLD, 'UTF-8'), $customer->phone], JSON_THROW_ON_ERROR);
                if (isset($pairs[$pair])) {
                    $customers[$customer->id] = $this->customerContext($customer);
                }
            }
            $this->checkContextBudget($customers, $budget);
        }

        return [array_values($customers), $bindings];
    }

    /** @return CustomerContext */
    private function customerContext(Customer $customer): array
    {
        return [
            'id' => $customer->id, 'legacy_customer_id' => $customer->legacy_customer_id,
            'name' => $customer->name, 'phone' => $customer->phone, 'migration_hold' => $customer->migration_hold,
        ];
    }

    /** @param array<int,CustomerContext> $customers */
    private function checkContextBudget(array $customers, ReaderMemoryBudget $budget): void
    {
        if (count($customers) > self::CONTEXT_LIMIT) {
            throw $this->invalidPlan();
        }
        $budget->assertAvailable(2 * 1024 * 1024);
    }

    private function invalidPlan(): ValidationException
    {
        return ValidationException::withMessages([
            'identity_plan' => 'This preview cannot be planned. Verify its private source, saved evidence and target conflicts, or prepare a new preview.',
        ]);
    }
}
