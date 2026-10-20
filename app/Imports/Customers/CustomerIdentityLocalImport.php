<?php

namespace App\Imports\Customers;

use App\Models\CustomerIdentityApproval as Approval;
use App\Models\CustomerIdentityOutcome;
use App\Models\CustomerIdentityPermit as Permit;
use App\Models\CustomerIdentityReconciliation as Reconciliation;
use App\Models\CustomerImportRun;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Throwable;

final class CustomerIdentityLocalImport
{
    public const POLICY_VERSION = 'customer-identity-local-import-v1';

    private const LOCK_KEY = 'belbur:customer-identity-local-import:v1';

    public function __construct(
        private readonly CustomerIdentityExecution $execution,
        private readonly CustomerIdentityPlanVerifier $verifier,
        private readonly CustomerIdentityLocalEnvironment $environment,
        private readonly CustomerIdentityImportSnapshot $snapshots,
    ) {}

    /**
     * A read-only draft needs neither a grant nor a randomly generated approval ID.
     *
     * @param  array<array-key, mixed>  $itemIds
     */
    public function selectionHash(CustomerImportRun $plan, array $itemIds, string $purpose = 'PILOT', ?string $pilotRecId = null): string
    {
        if (! in_array($purpose, ['PILOT', 'REMAINDER'], true)
            || ($purpose === 'PILOT' && $pilotRecId !== null) || ($purpose === 'REMAINDER' && $pilotRecId === null)
            || preg_match('/\A[a-f0-9]{64}\z/', $plan->plan_hash) !== 1) {
            throw CustomerIdentityPlanVerifier::invalid();
        }

        return hash('sha256', json_encode([self::POLICY_VERSION, $plan->plan_hash, $purpose, $this->itemIds($itemIds), $pilotRecId], JSON_THROW_ON_ERROR));
    }

    /** @param array<array-key, mixed> $ids */
    public function approvePilot(CustomerImportRun $plan, User $actor, string $expectedPlanHash, string $expectedSelectionHash, array $ids, string $reason, bool $ack = false): Permit
    {
        return $this->approve($plan, $actor, $expectedPlanHash, $expectedSelectionHash, $ids, 'PILOT', null, $reason, $ack);
    }

    public function approveRemainder(CustomerImportRun $plan, User $actor, string $expectedPlanHash, string $expectedSelectionHash, string $passedPilotRecId, string $reason, bool $ack = false): Permit
    {
        // The complete saved plan, never a browser-provided remainder list, is the scope.
        return $this->approve($plan, $actor, $expectedPlanHash, $expectedSelectionHash, null, 'REMAINDER', $passedPilotRecId, $reason, $ack);
    }

    public function execute(Permit $permit, User $actor, int $limit = 25): Reconciliation
    {
        return $this->execution->executeLocal($permit, $actor, $limit);
    }

    /**
     * @internal Called by the private chunk executor's controlled local entrance.
     *
     * @param  Closure(Approval, Permit): mixed  $chunk
     */
    public function controlExecution(Permit $permit, User $actor, int $limit, Closure $chunk): Reconciliation
    {
        if ($limit < 1 || $limit > 100) {
            throw CustomerIdentityPlanVerifier::invalid();
        }

        return $this->serialized(function () use ($permit, $actor, $chunk): Reconciliation {
            [$permit, $approval] = DB::transaction(function () use ($permit, $actor): array {
                $this->administrator($actor->id);
                [$saved, $approval] = $this->evidence($permit);
                $this->assertPermit($saved, $approval);

                return [$saved, $approval];
            });
            // Detect intervening native/domain drift before another chunk can write.
            if ($this->report($permit)['status'] === 'FAILED') {
                return $this->reconcile($permit, $actor);
            }
            try {
                // Deliberately no enclosing transaction: previous item commits survive a later failure.
                $chunk($approval, $permit);
            } catch (Throwable $failure) {
                try {
                    $this->reconcile($permit, $actor);
                } catch (Throwable) {
                    // Revoked actors cannot append evidence. Never mask the original denial/failure.
                }
                throw $failure;
            }

            return $this->reconcile($permit, $actor);
        });
    }

    /** Called after the old executor's fresh actor checks, inside each item transaction. */
    public function assertPermit(Permit $permit, Approval $approval, ?int $itemId = null): void
    {
        CustomerIdentityExecutionGate::assertAvailable();
        $grant = $this->environment->assertCurrent(true);
        [$permit, $parent, $plan] = $this->evidence($permit);
        $this->administrator($permit->approved_by);
        $now = CarbonImmutable::now('UTC');
        if ($approval->id !== $parent->id || $permit->authorization_id !== $grant->id
            || $grant->source_checksum !== $plan->source_checksum
            || $permit->approved_at->greaterThan($now) || ! $permit->expires_at->greaterThan($now)
            || $parent->approved_at->greaterThan($now) || ! $parent->expires_at->greaterThan($now)
            || $permit->expires_at->greaterThan($grant->expires_at)
            || $this->failedSource($plan)
            || CustomerIdentityOutcome::query()->useWritePdo()->where('approval_id', $parent->id)->whereIn('outcome', ['CONFLICT', 'SKIPPED'])->exists()
            || ($itemId !== null && ! in_array($itemId, $permit->item_ids, true))) {
            throw CustomerIdentityPlanVerifier::invalid();
        }
        if ($permit->purpose === 'PILOT') {
            if (! hash_equals($grant->pilot_selection_hash, $permit->selection_hash)) {
                throw CustomerIdentityPlanVerifier::invalid();
            }
        } else {
            $pilot = $this->passedPilot($permit->pilot_reconciliation_id, $plan, $grant->pilot_selection_hash);
            if ($this->report($pilot)['status'] === 'FAILED') {
                throw CustomerIdentityPlanVerifier::invalid();
            }
        }
        if ($itemId !== null) {
            DB::selectOne("SELECT set_config('belbur.identity_environment', 'local', true)");
            DB::selectOne("SELECT set_config('belbur.identity_permit_id', ?, true)", [$permit->id]);
        }
    }

    /**
     * Read-only inspection: no approvals, reconciliations or customer updates are created.
     *
     * @return array{status: 'PASSED'|'FAILED'|'INCOMPLETE', report: array{counts: array<string, int>, hashes: array<string, string>}}
     */
    public function report(Permit $permit): array
    {
        $this->environment->identity();
        [$permit, $approval, $plan] = $this->evidence($permit);
        $baseline = $permit->baseline;
        $snapshot = $this->snapshots->capture($plan, $baseline);
        $counts = [
            'source_total' => $baseline['source_total'], 'selected_total' => count($permit->item_ids),
            'created' => 0, 'identical_retry' => 0, 'conflict' => 0, 'skipped' => 0, 'pending' => 0,
            'source_imported' => 0, 'source_pending' => 0, 'held' => 0, 'customer_mismatches' => 0,
            'unexpected_domain_tables' => 0, 'unexpected_existing_customers' => 0,
        ];
        $mismatches = [];
        foreach ($snapshot['targets'] as $id => $target) {
            if (! $target['matches']) {
                $mismatches[$id] = true;
            }
            if ($target['binding_id'] !== null && $target['matches']) {
                $counts['source_imported']++;
            }
        }
        $counts['source_pending'] = $counts['source_total'] - $counts['source_imported'];
        $outcomes = CustomerIdentityOutcome::query()->useWritePdo()->where('approval_id', $approval->id)->get()->keyBy('run_item_id');
        foreach ($outcomes->keys() as $id) {
            if (! in_array($id, $permit->item_ids, true)) {
                $mismatches[$id] = true;
            }
        }
        foreach ($permit->item_ids as $id) {
            $target = $snapshot['targets'][$id];
            $expectedBinding = $baseline['selected_bindings'][$id];
            $counts['held'] += (int) $target['held'];
            $outcome = $outcomes->get($id);
            if ($outcome === null) {
                $counts['pending']++;
                if ($target['binding_id'] !== $expectedBinding) {
                    $mismatches[$id] = true;
                }

                continue;
            }
            $rawOutcome = $outcome->getRawOriginal('outcome');
            if (! is_string($rawOutcome) || ! in_array($rawOutcome, ['CREATED', 'IDENTICAL_RETRY', 'CONFLICT', 'SKIPPED'], true)) {
                $mismatches[$id] = true;

                continue;
            }
            $key = strtolower($rawOutcome);
            $counts[$key]++;
            if (in_array($key, ['created', 'identical_retry'], true)) {
                $expectedOutcome = $expectedBinding === null ? 'CREATED' : 'IDENTICAL_RETRY';
                if ($outcome->run_id !== $plan->id || $outcome->outcome !== $expectedOutcome
                    || $outcome->code !== ($expectedBinding === null ? 'CREATED' : 'ALREADY_IMPORTED')
                    || $outcome->binding_id !== $target['binding_id'] || $outcome->customer_id !== $target['customer_id']
                    || $target['binding_id'] === null || ! $target['matches']
                    || ($expectedBinding !== null && $target['binding_id'] !== $expectedBinding)
                    || ($expectedBinding === null && $target['created_approval_id'] !== $approval->id)) {
                    $mismatches[$id] = true;
                }
            }
        }
        $counts['customer_mismatches'] = count($mismatches);
        foreach (CustomerIdentityImportSnapshot::DOMAIN_TABLES as $table) {
            if ($baseline['domains'][$table] !== $snapshot['domains'][$table]) {
                $counts['unexpected_domain_tables']++;
            }
        }
        if ($baseline['customers'] !== $snapshot['customers']) {
            $counts['unexpected_existing_customers'] = max(1, abs($baseline['customers']['count'] - $snapshot['customers']['count']));
        }
        $failed = $counts['conflict'] + $counts['skipped'] + $counts['customer_mismatches']
            + $counts['unexpected_domain_tables'] + $counts['unexpected_existing_customers'] > 0
            || $counts['created'] > $baseline['expected_new'] || $counts['identical_retry'] > $baseline['expected_identical']
            || $this->failedSource($plan);
        if ($counts['pending'] === 0 && ($counts['created'] !== $baseline['expected_new']
            || $counts['identical_retry'] !== $baseline['expected_identical'] || $counts['held'] !== $counts['selected_total'])) {
            $failed = true;
        }

        $counts = array_map(static function (mixed $value): int {
            if (! is_int($value) || $value < 0) {
                throw CustomerIdentityPlanVerifier::invalid();
            }

            return $value;
        }, $counts);
        $hashes = array_map(static function (mixed $value): string {
            if (! is_string($value) || preg_match('/\A[a-f0-9]{64}\z/', $value) !== 1) {
                throw CustomerIdentityPlanVerifier::invalid();
            }

            return $value;
        }, [
            'baseline' => $permit->baseline_hash, 'selection' => $permit->selection_hash, 'source' => $plan->source_checksum,
            'native_customers_before' => $baseline['customers']['hash'], 'native_customers_after' => $snapshot['customers']['hash'],
            'domains_before' => CustomerIdentityImportSnapshot::hash($baseline['domains']),
            'domains_after' => CustomerIdentityImportSnapshot::hash($snapshot['domains']),
            'source_bindings' => CustomerIdentityImportSnapshot::hash($snapshot['source_binding_ids']),
        ]);

        return [
            'status' => $failed ? 'FAILED' : ($counts['pending'] > 0 ? 'INCOMPLETE' : 'PASSED'),
            'report' => ['counts' => $counts, 'hashes' => $hashes],
        ];
    }

    public function reconcile(Permit $permit, User $actor): Reconciliation
    {
        return $this->serialized(fn (): Reconciliation => DB::transaction(function () use ($permit, $actor): Reconciliation {
            $actor = $this->administrator($actor->id);
            $inspection = $this->report($permit);

            return Reconciliation::query()->create([
                'permit_id' => $permit->id, 'actor_id' => $actor->id, 'status' => $inspection['status'],
                'report' => $inspection['report'], 'report_hash' => CustomerIdentityImportSnapshot::hash($inspection['report']),
                'recorded_at' => CarbonImmutable::now('UTC'),
            ]);
        }));
    }

    /** @param array<array-key, mixed>|null $ids */
    private function approve(CustomerImportRun $plan, User $actor, string $expectedPlanHash, string $expectedSelectionHash, ?array $ids, string $purpose, ?string $pilotRecId, string $reason, bool $ack): Permit
    {
        return $this->serialized(fn (): Permit => DB::transaction(function () use ($plan, $actor, $expectedPlanHash, $expectedSelectionHash, $ids, $purpose, $pilotRecId, $reason, $ack): Permit {
            CustomerIdentityExecutionGate::assertAvailable();
            $grant = $this->environment->assertCurrent(true);
            $actor = $this->administrator($actor->id);
            $plan = $this->verifier->verify($plan);
            $allIds = $plan->items()->orderBy('id')->pluck('id')->all();
            $ids = $this->itemIds($ids ?? $allIds);
            $selection = $this->selectionHash($plan, $ids, $purpose, $pilotRecId);
            if (! hash_equals($plan->plan_hash, $expectedPlanHash) || ! hash_equals($selection, $expectedSelectionHash)
                || $grant->source_checksum !== $plan->source_checksum || array_diff($ids, $allIds) !== [] || $this->failedSource($plan)
                || ($purpose === 'PILOT' && (count($ids) !== 5 || ! hash_equals($grant->pilot_selection_hash, $selection)))) {
                throw CustomerIdentityPlanVerifier::invalid();
            }
            if ($purpose === 'REMAINDER') {
                $pilot = $this->passedPilot($pilotRecId, $plan, $grant->pilot_selection_hash);
                if ($this->report($pilot)['status'] === 'FAILED') {
                    throw CustomerIdentityPlanVerifier::invalid();
                }
            }
            // Capture before creating even the parent approval. No target reservation or write occurs.
            $snapshot = $this->snapshots->capture($plan);
            $selectedBindings = [];
            $expectedNew = $expectedIdentical = 0;
            foreach ($plan->items()->whereIn('id', $ids)->orderBy('id')->get() as $item) {
                $target = $snapshot['targets'][$item->id];
                if (! $target['matches'] || ($target['binding_id'] === null && $item->identity_readiness !== 'READY')
                    || ($target['binding_id'] !== null && ! in_array($item->identity_readiness, ['READY', 'REVIEW_REQUIRED'], true))) {
                    throw CustomerIdentityPlanVerifier::invalid();
                }
                $selectedBindings[$item->id] = $target['binding_id'];
                $target['binding_id'] === null ? $expectedNew++ : $expectedIdentical++;
            }
            if ($purpose === 'PILOT' && ($expectedNew !== 5 || $expectedIdentical !== 0)) {
                throw CustomerIdentityPlanVerifier::invalid();
            }
            $baseline = [
                'policy_version' => self::POLICY_VERSION, 'plan_hash' => $plan->plan_hash,
                'source_checksum' => $plan->source_checksum, 'selection_hash' => $selection,
                'source_total' => count($allIds), 'expected_new' => $expectedNew, 'expected_identical' => $expectedIdentical,
                'selected_bindings' => $selectedBindings, 'source_binding_ids' => $snapshot['source_binding_ids'],
                'customer_ids' => $snapshot['customer_ids'], 'domains' => $snapshot['domains'], 'customers' => $snapshot['customers'],
            ];
            $approval = $this->execution->approve($plan, $actor, $expectedPlanHash, $reason, $ack);
            if (Permit::query()->where('approval_id', $approval->id)->exists() || $this->environment->assertCurrent(true)->id !== $grant->id) {
                throw CustomerIdentityPlanVerifier::invalid();
            }
            $now = CarbonImmutable::now('UTC');
            $expires = $approval->expires_at->min($grant->expires_at);
            if (! $expires->greaterThan($now)) {
                throw CustomerIdentityPlanVerifier::invalid();
            }

            return Permit::query()->create([
                'approval_id' => $approval->id, 'authorization_id' => $grant->id, 'purpose' => $purpose,
                'item_ids' => $ids, 'selection_hash' => $selection, 'baseline' => $baseline,
                'baseline_hash' => CustomerIdentityImportSnapshot::hash($baseline), 'pilot_reconciliation_id' => $pilotRecId,
                'approved_by' => $actor->id, 'approved_at' => $now, 'expires_at' => $expires,
            ]);
        }));
    }

    /** Reload immutable evidence; caller-owned attributes never establish scope or authority.
     * @return array{Permit, Approval, CustomerImportRun}
     */
    private function evidence(Permit $permit): array
    {
        $permit = Permit::query()->useWritePdo()->findOrFail($permit->id);
        $approval = Approval::query()->useWritePdo()->findOrFail($permit->approval_id);
        $plan = $this->verifier->verify(CustomerImportRun::query()->findOrFail($approval->run_id));
        $ids = $this->itemIds($permit->item_ids);
        $baseline = $permit->baseline;
        $allIds = $plan->items()->orderBy('id')->pluck('id')->all();
        if ($ids !== $permit->item_ids || array_diff($ids, $allIds) !== []
            || ! hash_equals($permit->selection_hash, $this->selectionHash($plan, $ids, $permit->purpose, $permit->pilot_reconciliation_id))
            || ! hash_equals($permit->baseline_hash, CustomerIdentityImportSnapshot::hash($baseline))
            || ($baseline['policy_version'] ?? null) !== self::POLICY_VERSION || ($baseline['plan_hash'] ?? null) !== $plan->plan_hash
            || ($baseline['source_checksum'] ?? null) !== $plan->source_checksum || ($baseline['selection_hash'] ?? null) !== $permit->selection_hash
            || ($baseline['source_total'] ?? null) !== count($allIds) || array_keys($baseline['selected_bindings'] ?? []) !== $ids
            || ! is_int($baseline['expected_new'] ?? null) || ! is_int($baseline['expected_identical'] ?? null)
            || $baseline['expected_new'] < 0 || $baseline['expected_identical'] < 0
            || count($ids) !== $baseline['expected_new'] + $baseline['expected_identical']
            || $baseline['expected_new'] !== count(array_filter($baseline['selected_bindings'], fn ($binding): bool => $binding === null))
            || $approval->plan_hash !== $plan->plan_hash || $approval->execution_policy_version !== CustomerIdentityExecution::POLICY_VERSION
            || ! $approval->acknowledged || $permit->approved_by !== $approval->approved_by
            || $permit->approved_at->lessThan($approval->approved_at) || $permit->expires_at->greaterThan($approval->expires_at)
            || ($permit->purpose === 'PILOT' && (count($ids) !== 5 || $baseline['expected_new'] !== 5 || $baseline['expected_identical'] !== 0))
            || ($permit->purpose === 'REMAINDER' && $ids !== $allIds)) {
            throw CustomerIdentityPlanVerifier::invalid();
        }

        return [$permit, $approval, $plan];
    }

    private function passedPilot(?string $id, CustomerImportRun $plan, string $pilotSelectionHash): Permit
    {
        $receipt = Reconciliation::query()->useWritePdo()->find($id);
        if ($receipt === null || $receipt->status !== 'PASSED'
            || ! hash_equals($receipt->report_hash, CustomerIdentityImportSnapshot::hash($receipt->report))) {
            throw CustomerIdentityPlanVerifier::invalid();
        }
        [$pilot, , $pilotPlan] = $this->evidence(Permit::query()->findOrFail($receipt->permit_id));
        $counts = $receipt->report['counts'];
        if ($pilot->purpose !== 'PILOT' || $pilotPlan->source_system !== $plan->source_system || $pilotPlan->source_checksum !== $plan->source_checksum
            || ! hash_equals($pilotSelectionHash, $pilot->selection_hash) || $this->failedSource($pilotPlan)
            || ($receipt->report['hashes']['baseline'] ?? null) !== $pilot->baseline_hash
            || ($receipt->report['hashes']['selection'] ?? null) !== $pilot->selection_hash
            || ($counts['selected_total'] ?? null) !== 5 || ($counts['created'] ?? null) !== 5 || ($counts['held'] ?? null) !== 5
            || ($counts['identical_retry'] ?? null) !== 0 || ($counts['pending'] ?? null) !== 0
            || ($counts['conflict'] ?? null) !== 0 || ($counts['skipped'] ?? null) !== 0
            || ($counts['customer_mismatches'] ?? null) !== 0 || ($counts['unexpected_domain_tables'] ?? null) !== 0
            || ($counts['unexpected_existing_customers'] ?? null) !== 0) {
            throw CustomerIdentityPlanVerifier::invalid();
        }
        // A different plan of the same bytes must still contain all five exact identities.
        foreach ($pilotPlan->items()->whereIn('id', $pilot->item_ids)->get() as $item) {
            if (! $plan->items()->where('operation_key', $item->operation_key)->where('identity_fingerprint', $item->identity_fingerprint)
                ->where('payload_hash', $item->payload_hash)->where('legacy_customer_id', $item->legacy_customer_id)->exists()) {
                throw CustomerIdentityPlanVerifier::invalid();
            }
        }

        return $pilot;
    }

    private function failedSource(CustomerImportRun $plan): bool
    {
        return Reconciliation::query()->useWritePdo()->join('customer_identity_permits as permit', 'permit.id', '=', 'customer_identity_reconciliations.permit_id')
            ->join('customer_identity_approvals as approval', 'approval.id', '=', 'permit.approval_id')
            ->join('customer_import_runs as run', 'run.id', '=', 'approval.run_id')
            ->where('run.source_system', $plan->source_system)->where('run.source_checksum', $plan->source_checksum)
            ->where('customer_identity_reconciliations.status', 'FAILED')->exists();
    }

    private function administrator(int $id): User
    {
        $actor = User::query()->useWritePdo()->whereKey($id)->sharedLock()->first();
        if ($actor === null || ! $actor->active || $actor->role !== 'ADMIN') {
            throw new AuthorizationException('An active administrator is required for local identity import.');
        }

        return $actor;
    }

    /**
     * @param  array<array-key, mixed>  $ids
     * @return list<positive-int>
     */
    private function itemIds(array $ids): array
    {
        if ($ids === [] || count($ids) > 5000) {
            throw CustomerIdentityPlanVerifier::invalid();
        }
        foreach ($ids as $id) {
            if (! is_int($id) || $id < 1) {
                throw CustomerIdentityPlanVerifier::invalid();
            }
        }
        $ids = array_values($ids);
        sort($ids, SORT_NUMERIC);
        if (count(array_unique($ids)) !== count($ids)) {
            throw CustomerIdentityPlanVerifier::invalid();
        }

        return $ids;
    }

    private function serialized(callable $operation): mixed
    {
        $this->environment->identity();
        $connection = DB::connection();
        $connection->selectOne('SELECT pg_advisory_lock(hashtextextended(?, 0))', [self::LOCK_KEY], false);
        try {
            return $operation();
        } finally {
            $connection->selectOne('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [self::LOCK_KEY], false);
        }
    }
}
