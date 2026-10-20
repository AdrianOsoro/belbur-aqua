<?php

namespace App\Imports\Customers;

use App\Models\Customer;
use App\Models\CustomerIdentityApproval;
use App\Models\CustomerIdentityBinding;
use App\Models\CustomerIdentityOutcome;
use App\Models\CustomerIdentityPermit;
use App\Models\CustomerIdentityReconciliation;
use App\Models\CustomerImportEvent;
use App\Models\CustomerImportRun;
use App\Models\CustomerImportRunItem;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Identity-only executor. Each item is an independent atomic transaction, never an upsert.
 * Immutable plans stay disabled snapshots; approvals, bindings and outcomes are separate evidence.
 *
 * @phpstan-type Counts array{total:int,created:int,identical_retry:int,conflict:int,skipped:int,pending:int}
 */
class CustomerIdentityExecution
{
    public const POLICY_VERSION = 'customer-identity-execution-v1';

    public const APPROVAL_MINUTES = 60;

    public function __construct(private readonly CustomerIdentityPlanVerifier $verifier) {}

    public function approve(CustomerImportRun $plan, User $actor, string $expectedHash, string $reason, bool $acknowledged = false): CustomerIdentityApproval
    {
        $actor = CustomerImportPreview::assertAdministrator($actor);
        CustomerIdentityExecutionGate::assertAvailable();
        $reason = trim($reason);
        if (! $acknowledged || $reason === '' || ! mb_check_encoding($reason, 'UTF-8') || mb_strlen($reason) > 1000
            || preg_match('/[\p{Cc}\p{Cf}]/u', $reason) === 1 || preg_match('/\A[a-f0-9]{64}\z/', $expectedHash) !== 1) {
            throw CustomerIdentityPlanVerifier::invalid();
        }
        $plan = $this->verifier->verify($plan);
        if (! hash_equals($plan->plan_hash, $expectedHash)) {
            throw CustomerIdentityPlanVerifier::invalid();
        }

        return DB::transaction(function () use ($plan, $actor, $expectedHash, $reason): CustomerIdentityApproval {
            CustomerIdentityExecutionGate::assertAvailable();
            $this->lockAdministrators($actor->id, $actor->id);
            // Serialize approvals without changing the immutable plan.
            CustomerImportRun::query()->whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $existing = CustomerIdentityApproval::query()->where('run_id', $plan->id)->first();
            if ($existing !== null) {
                $this->assertApproval($existing, $plan);
                if ($existing->approved_by !== $actor->id || $existing->reason !== $reason) {
                    throw CustomerIdentityPlanVerifier::invalid();
                }

                return $existing;
            }
            $approval = CustomerIdentityApproval::query()->create([
                'run_id' => $plan->id, 'approved_by' => $actor->id, 'plan_hash' => $expectedHash,
                'execution_policy_version' => self::POLICY_VERSION, 'reason' => $reason, 'acknowledged' => true,
                'approved_at' => now(), 'expires_at' => now()->addMinutes(self::APPROVAL_MINUTES),
            ]);
            $this->event($plan, $actor->id, 'IDENTITY_PLAN_APPROVED', ['approval_id' => $approval->id]);

            return $approval;
        });
    }

    /** @return Counts */
    public function execute(CustomerIdentityApproval $approval, User $actor, int $limit = 25, ?CustomerIdentityPermit $permit = null): array
    {
        if (app()->environment('local') || $permit !== null) {
            throw new AuthorizationException('Local identity execution must use the controlled import workflow.');
        }

        return $this->executeChunk($approval, $actor, $limit);
    }

    public function executeLocal(CustomerIdentityPermit $permit, User $actor, int $limit = 25): CustomerIdentityReconciliation
    {
        if (! app()->environment('local')) {
            throw new AuthorizationException('Local identity execution requires the authorized local environment.');
        }

        // The only local entrance to the private chunk executor always performs locking,
        // baseline preflight and durable reconciliation, even when called outside Livewire.
        return app(CustomerIdentityLocalImport::class)->controlExecution(
            $permit, $actor, $limit,
            fn (CustomerIdentityApproval $approval, CustomerIdentityPermit $saved) => $this->executeChunk($approval, $actor, $limit, $saved),
        );
    }

    /** @return Counts */
    private function executeChunk(CustomerIdentityApproval $approval, User $actor, int $limit, ?CustomerIdentityPermit $permit = null): array
    {
        $actor = CustomerImportPreview::assertAdministrator($actor);
        CustomerIdentityExecutionGate::assertAvailable();
        if (app()->environment('local') && $permit === null) {
            throw new AuthorizationException('Local identity execution requires a scoped permit.');
        }
        if ($limit < 1 || $limit > 100) {
            throw CustomerIdentityPlanVerifier::invalid();
        }
        $approval = CustomerIdentityApproval::query()->findOrFail($approval->id);
        $plan = $this->verifier->verify(CustomerImportRun::query()->findOrFail($approval->run_id));
        $this->assertApproval($approval, $plan);
        // Even an already completed chunk must freshly authorize its executor and approver.
        if ($permit !== null) {
            $permit = CustomerIdentityPermit::query()->findOrFail($permit->id);
        }
        DB::transaction(function () use ($actor, $approval, $permit): void {
            $this->lockAdministrators($actor->id, $approval->approved_by);
            if ($permit !== null) {
                app(CustomerIdentityLocalImport::class)->assertPermit($permit, $approval);
            }
        });
        $itemsQuery = $plan->items();
        if ($permit !== null) {
            $itemsQuery->whereIn('customer_import_run_items.id', $permit->item_ids);
        }
        $items = $itemsQuery->whereNotExists(function ($query) use ($approval): void {
            $query->selectRaw('1')->from('customer_identity_outcomes')
                ->whereColumn('customer_identity_outcomes.run_item_id', 'customer_import_run_items.id')
                ->where('customer_identity_outcomes.approval_id', $approval->id);
        })->orderBy('id')->limit($limit)->get();

        foreach ($items as $item) {
            // A native writer need not take import advisory locks. A uniqueness race must
            // roll back the new customer before resolving the fresh conflict in a new transaction.
            try {
                $this->executeItem($plan, $approval, $item, $actor->id, $permit);
            } catch (UniqueConstraintViolationException) {
                $this->executeItem($plan, $approval, $item, $actor->id, $permit);
            }
            if ($permit !== null && CustomerIdentityOutcome::query()->where('approval_id', $approval->id)
                ->where('run_item_id', $item->id)->whereIn('outcome', ['CONFLICT', 'SKIPPED'])->exists()) {
                break;
            }
        }

        return $this->summary($plan);
    }

    /** @return Counts */
    public function summary(CustomerImportRun $plan): array
    {
        $counts = ['total' => $plan->items()->count(), 'created' => 0, 'identical_retry' => 0, 'conflict' => 0, 'skipped' => 0, 'pending' => 0];
        foreach (CustomerIdentityOutcome::query()->where('run_id', $plan->id)->selectRaw('outcome, count(*) AS count')->groupBy('outcome')->toBase()->get() as $row) {
            match ($row->outcome) {
                'CREATED' => $counts['created'] = (int) $row->count,
                'IDENTICAL_RETRY' => $counts['identical_retry'] = (int) $row->count,
                'CONFLICT' => $counts['conflict'] = (int) $row->count,
                'SKIPPED' => $counts['skipped'] = (int) $row->count,
                default => throw CustomerIdentityPlanVerifier::invalid(),
            };
        }
        $counts['pending'] = $counts['total'] - $counts['created'] - $counts['identical_retry'] - $counts['conflict'] - $counts['skipped'];

        return $counts;
    }

    private function executeItem(CustomerImportRun $plan, CustomerIdentityApproval $approval, CustomerImportRunItem $item, int $actorId, ?CustomerIdentityPermit $permit = null): void
    {
        DB::transaction(function () use ($plan, $approval, $item, $actorId, $permit): void {
            CustomerIdentityExecutionGate::assertAvailable();
            $payload = $item->identity_payload;
            // Coordinate competing import plans, including absent identities and folded pairs.
            // Native identity writers remain protected by the legacy-ID database uniqueness constraint.
            $locks = ['identity:'.$item->operation_key];
            if ($payload['Phone'] !== null) {
                $locks[] = 'pair:'.hash('sha256', json_encode([mb_convert_case((string) $payload['Name'], MB_CASE_FOLD, 'UTF-8'), $payload['Phone']], JSON_THROW_ON_ERROR));
            }
            sort($locks, SORT_STRING);
            foreach ($locks as $lock) {
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$lock]);
            }
            $this->lockAdministrators($actorId, $approval->approved_by);
            $this->assertApproval($approval, $plan);
            if (app()->environment('local') && $permit === null) {
                throw new AuthorizationException('Local identity execution requires a scoped permit.');
            }
            if ($permit !== null) {
                app(CustomerIdentityLocalImport::class)->assertPermit($permit, $approval, $item->id);
            }
            $item = CustomerImportRunItem::query()->where('run_id', $plan->id)->whereKey($item->id)->lockForUpdate()->firstOrFail();
            if (CustomerIdentityOutcome::query()->where('approval_id', $approval->id)->where('run_item_id', $item->id)->exists()) {
                return;
            }
            DB::select("SELECT set_config('belbur.identity_executor', ?, true)", [self::POLICY_VERSION]);
            if ($item->identity_readiness === 'BLOCKED' || $item->operation_key === null) {
                $this->outcome($plan, $approval, $item, $actorId, 'SKIPPED', 'IDENTITY_NOT_READY');

                return;
            }
            $bindings = CustomerIdentityBinding::query()->where(function ($query) use ($plan, $item): void {
                $query->where('operation_key', $item->operation_key)->orWhere(function ($query) use ($plan, $item): void {
                    $query->where('source_system', $plan->source_system)->where('legacy_customer_id', $item->legacy_customer_id);
                });
            })->limit(2)->get();
            if ($bindings->isNotEmpty()) {
                $binding = $bindings->first();
                if ($bindings->count() !== 1 || $binding->source_system !== $plan->source_system
                    || $binding->legacy_customer_id !== $item->legacy_customer_id || $binding->operation_key !== $item->operation_key
                    || $binding->identity_fingerprint !== $item->identity_fingerprint || $binding->payload_hash !== $item->payload_hash) {
                    $this->outcome($plan, $approval, $item, $actorId, 'CONFLICT', 'BINDING_CONFLICT');

                    return;
                }
                $customer = Customer::query()->whereKey($binding->customer_id)->lockForUpdate()->firstOrFail();
                if ($customer->legacy_customer_id !== $payload['CustomerID'] || $customer->name !== $payload['Name']
                    || $customer->phone !== $payload['Phone'] || $customer->status !== $payload['customer_status'] || ! $customer->migration_hold
                                        || ($permit !== null && $binding->customer_number !== $customer->customer_number)) {
                    $this->outcome($plan, $approval, $item, $actorId, 'CONFLICT', 'DRIFT_REVIEW');

                    return;
                }
                $this->outcome($plan, $approval, $item, $actorId, 'IDENTICAL_RETRY', 'ALREADY_IMPORTED', $binding);

                return;
            }
            if ($item->identity_readiness !== 'READY') {
                $this->outcome($plan, $approval, $item, $actorId, 'SKIPPED', 'IDENTITY_NOT_READY');

                return;
            }
            if (Customer::query()->where('legacy_customer_id', $item->legacy_customer_id)->lockForUpdate()->first() !== null) {
                $this->outcome($plan, $approval, $item, $actorId, 'CONFLICT', 'EXISTING_CUSTOMER_ID');

                return;
            }
            if ($payload['Phone'] !== null) {
                $candidates = Customer::query()->where('phone', $payload['Phone'])->limit(10001)->get(['id', 'name']);
                if ($candidates->count() > 10000 || $candidates->contains(fn (Customer $customer): bool => mb_convert_case($customer->name, MB_CASE_FOLD, 'UTF-8') === mb_convert_case((string) $payload['Name'], MB_CASE_FOLD, 'UTF-8'))) {
                    $this->outcome($plan, $approval, $item, $actorId, 'CONFLICT', 'POSSIBLE_CUSTOMER_MATCH');

                    return;
                }
            }
            // Only this domain model is written. Its creating hook generates the CUS number.
            $customer = new Customer([
                'legacy_customer_id' => $payload['CustomerID'], 'name' => $payload['Name'],
                'phone' => $payload['Phone'], 'status' => $payload['customer_status'],
            ]);
            $customer->forceFill(['migration_hold' => true])->save();
            $binding = CustomerIdentityBinding::query()->create([
                'source_system' => $plan->source_system, 'legacy_customer_id' => $item->legacy_customer_id,
                'operation_key' => $item->operation_key, 'identity_fingerprint' => $item->identity_fingerprint,
                'payload_hash' => $item->payload_hash, 'customer_id' => $customer->id,
                'customer_number' => $customer->customer_number,
                'run_item_id' => $item->id, 'run_id' => $plan->id, 'approval_id' => $approval->id,
                'created_by' => $actorId, 'applied_at' => now(),
            ]);
            $this->outcome($plan, $approval, $item, $actorId, 'CREATED', 'CREATED', $binding);
        });
    }

    private function assertApproval(CustomerIdentityApproval $approval, CustomerImportRun $plan): void
    {
        if ($approval->run_id !== $plan->id || ! hash_equals($plan->plan_hash, $approval->plan_hash)
            || $approval->execution_policy_version !== self::POLICY_VERSION || ! $approval->acknowledged
            || $approval->approved_at->isFuture() || ! $approval->expires_at->isFuture()) {
            throw CustomerIdentityPlanVerifier::invalid();
        }
    }

    private function lockAdministrators(int $actorId, int $approverId): void
    {
        $users = User::query()->whereIn('id', array_unique([$actorId, $approverId]))->orderBy('id')->sharedLock()->get()->keyBy('id');
        foreach ([$actorId, $approverId] as $id) {
            $user = $users->get($id);
            if ($user === null || ! $user->active || $user->role !== 'ADMIN') {
                throw new AuthorizationException('An active administrator approval and executor are required.');
            }
        }
    }

    private function outcome(CustomerImportRun $plan, CustomerIdentityApproval $approval, CustomerImportRunItem $item, int $actorId, string $outcome, string $code, ?CustomerIdentityBinding $binding = null): void
    {
        $result = CustomerIdentityOutcome::query()->create([
            'run_id' => $plan->id, 'run_item_id' => $item->id, 'approval_id' => $approval->id,
            'binding_id' => $binding?->id, 'customer_id' => $binding?->customer_id,
            'outcome' => $outcome, 'code' => $code, 'actor_id' => $actorId,
        ]);
        $this->event($plan, $actorId, 'IDENTITY_ITEM_'.$outcome, ['approval_id' => $approval->id, 'outcome_id' => $result->id, 'code' => $code]);
    }

    /** @param array<string,mixed> $metadata */
    private function event(CustomerImportRun $plan, int $actorId, string $type, array $metadata): void
    {
        CustomerImportEvent::query()->create([
            'run_id' => $plan->id, 'batch_id' => $plan->batch_id, 'actor_id' => $actorId,
            'event_type' => $type, 'metadata' => $metadata + ['execution_policy_version' => self::POLICY_VERSION],
        ]);
    }
}
