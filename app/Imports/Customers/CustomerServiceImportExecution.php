<?php

namespace App\Imports\Customers;

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
use App\Models\Customer;
use App\Models\CustomerIdentityBinding;
use App\Models\CustomerImportRun;
use App\Models\CustomerImportRunItem;
use App\Models\CustomerServiceImportApproval;
use App\Models\CustomerServiceImportItem;
use App\Models\CustomerServiceImportOutcome;
use App\Models\CustomerServiceImportPlan;
use App\Models\CustomerServiceImportReconciliation;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\Payment;
use App\Models\ServiceFee;
use App\Models\User;
use App\Services\CustomerConnectionLifecycleService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Controlled, append-only Stage B executor. It never touches financial records or migration holds. */
final class CustomerServiceImportExecution
{
    public const POLICY_VERSION = 'customer-service-execution-v1';

    public const APPROVAL_MINUTES = 60;

    public function __construct(
        private readonly CustomerIdentityLocalEnvironment $environment,
        private readonly CustomerConnectionLifecycleService $lifecycle,
    ) {}

    public function approve(CustomerServiceImportPlan $plan, User $actor, string $expectedHash, string $reason, bool $acknowledged): CustomerServiceImportApproval
    {
        $actor = CustomerImportPreview::assertAdministrator($actor);
        $this->assertGate($plan);
        $plan = $this->verifiedPlan($plan);
        $reason = trim($reason);
        if (! $acknowledged || $reason === '' || ! mb_check_encoding($reason, 'UTF-8') || mb_strlen($reason) > 1000
            || preg_match('/[\p{Cc}\p{Cf}]/u', $reason) === 1 || ! hash_equals($plan->plan_hash, $expectedHash)) {
            throw $this->invalid();
        }

        return DB::transaction(function () use ($plan, $actor, $expectedHash, $reason): CustomerServiceImportApproval {
            $plan = CustomerServiceImportPlan::query()->whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $this->assertGate($plan);
            $admin = User::query()->whereKey($actor->id)->sharedLock()->first();
            if ($admin === null || ! $admin->active || $admin->role !== 'ADMIN') {
                throw new AuthorizationException('An active administrator is required to approve the service import.');
            }
            $existing = CustomerServiceImportApproval::query()->where('plan_id', $plan->id)->orderByDesc('approved_at')->first();
            $now = now();
            if ($existing !== null && $existing->expires_at->isFuture()) {
                if ($existing->approved_by === $admin->id && $existing->plan_hash === $expectedHash && $existing->reason === $reason) {
                    return $existing;
                }
                throw $this->invalid();
            }

            return CustomerServiceImportApproval::query()->create([
                'id' => (string) Str::uuid(), 'plan_id' => $plan->id, 'plan_hash' => $expectedHash,
                'approved_by' => $admin->id, 'reason' => $reason, 'acknowledged' => true,
                'approved_at' => $now, 'expires_at' => $now->copy()->addMinutes(self::APPROVAL_MINUTES),
            ]);
        });
    }

    /** @return array{total:int,created:int,identical_retry:int,conflict:int,skipped:int,pending:int} */
    public function execute(CustomerServiceImportPlan $plan, CustomerServiceImportApproval $approval, User $actor, int $limit = 25): array
    {
        $actor = CustomerImportPreview::assertAdministrator($actor);
        if ($limit < 1 || $limit > 100) {
            throw $this->invalid();
        }
        $plan = $this->verifiedPlan($plan);
        $approval = CustomerServiceImportApproval::query()->findOrFail($approval->id);
        $this->assertApproval($plan, $approval);
        $this->assertGate($plan);
        $this->lockAdministrators($actor->id, $approval->approved_by);

        $items = CustomerServiceImportItem::query()->where('plan_id', $plan->id)
            ->whereNotExists(function ($query) use ($approval): void {
                $query->selectRaw('1')->from('customer_service_import_outcomes')
                    ->whereColumn('customer_service_import_outcomes.item_id', 'customer_service_import_items.id')
                    ->where('customer_service_import_outcomes.approval_id', $approval->id);
            })->orderBy('id')->limit($limit)->get();

        foreach ($items as $item) {
            try {
                $this->executeItem($plan, $approval, $item, $actor->id);
            } catch (UniqueConstraintViolationException) {
                // A native writer may win a meter/connection uniqueness race. Re-read and record a conflict.
                $this->executeItem($plan, $approval, $item, $actor->id);
            }
        }

        $this->reconcile($plan, $approval, $actor);

        return $this->summary($plan, $approval);
    }

    public function reconcile(CustomerServiceImportPlan $plan, CustomerServiceImportApproval $approval, User $actor): CustomerServiceImportReconciliation
    {
        $actor = CustomerImportPreview::assertAdministrator($actor);
        $plan = $this->verifiedPlan($plan);
        $approval = CustomerServiceImportApproval::query()->findOrFail($approval->id);
        if ($approval->plan_id !== $plan->id || $approval->plan_hash !== $plan->plan_hash) {
            throw $this->invalid();
        }
        $this->lockAdministrators($actor->id, $approval->approved_by);
        $counts = $this->summary($plan, $approval);
        $items = $plan->items()->get()->keyBy('id');
        $outcomes = CustomerServiceImportOutcome::query()->where('approval_id', $approval->id)->get();
        $serviceMismatches = $heldCustomerMismatches = $unexpectedFinancialRecords = 0;

        foreach ($outcomes as $outcome) {
            if (! in_array($outcome->status, ['CREATED', 'IDENTICAL_RETRY'], true)) {
                continue;
            }
            $item = $items->get($outcome->item_id);
            if ($item === null) {
                $serviceMismatches++;

                continue;
            }
            $data = $item->planned_payload;
            if ($data['readiness'] !== 'READY' || $data['payload'] === null || $data['customer_id'] === null) {
                $serviceMismatches++;

                continue;
            }
            $customer = Customer::query()->find($data['customer_id']);
            $connection = Connection::query()->find($outcome->connection_id);
            $meter = Meter::query()->find($outcome->meter_id);
            $installation = MeterInstallation::query()->find($outcome->installation_id);
            $payload = $data['payload'];
            if ($customer === null || ! $customer->migration_hold) {
                $heldCustomerMismatches++;
            }
            if ($connection === null || $meter === null || $installation === null
                || $connection->customer_id !== $data['customer_id']
                || $connection->connected_at !== $payload['connection_date']
                || $connection->status !== $payload['connection_status']
                || $connection->zone !== $payload['zone'] || $connection->address !== $payload['address']
                || $meter->meter_number !== $payload['meter_number'] || $meter->status !== 'INSTALLED'
                || $installation->connection_id !== $outcome->connection_id
                || $installation->meter_id !== $outcome->meter_id
                || $installation->installed_at->toDateString() !== $payload['connection_date']
                || $installation->initial_reading !== $payload['initial_reading']) {
                $serviceMismatches++;

                continue;
            }
            $expectedEvents = [];
            if ($payload['disconnection'] !== null) {
                $expectedEvents[] = ['type' => 'DISCONNECTION', 'date' => $payload['disconnection']['date'], 'reason' => $payload['disconnection']['reason']];
            }
            if ($payload['reconnection'] !== null) {
                $expectedEvents[] = ['type' => 'RECONNECTION', 'date' => $payload['reconnection']['date'], 'reason' => null];
            }
            $eventIds = $this->eventIds($outcome->status_event_ids);
            $events = ConnectionStatusEvent::query()->whereIn('id', $eventIds)->where('connection_id', $connection->id)
                ->orderBy('id')->get();
            if ($events->count() !== count($expectedEvents) || $eventIds !== $events->modelKeys()) {
                $serviceMismatches++;
            } else {
                foreach ($expectedEvents as $index => $expected) {
                    $event = $events[$index];
                    if ($event->event_type !== $expected['type'] || $event->effective_date->toDateString() !== $expected['date']
                        || $event->reason !== $expected['reason'] || $event->reconnection_fee !== null) {
                        $serviceMismatches++;
                        break;
                    }
                }
            }
            $unexpectedFinancialRecords += Bill::query()->where('connection_id', $connection->id)->count();
            $unexpectedFinancialRecords += Payment::query()->where('customer_id', $customer->id)->count();
            $unexpectedFinancialRecords += AccountAdjustment::query()->where('customer_id', $customer->id)->count();
            $unexpectedFinancialRecords += ServiceFee::query()->where('connection_id', $connection->id)->count();
            $unexpectedFinancialRecords += DB::table('reconnection_requests')->where('customer_id', $customer->id)->count();
            $unexpectedFinancialRecords += DB::table('meter_readings')->where('meter_installation_id', $installation->id)->count();
        }

        $status = $counts['pending'] > 0 ? 'INCOMPLETE'
            : ($serviceMismatches + $heldCustomerMismatches + $unexpectedFinancialRecords > 0 ? 'FAILED' : 'PASSED');
        $report = [
            'policy_version' => self::POLICY_VERSION,
            'plan_hash' => $plan->plan_hash,
            'approval_id' => $approval->id,
            'counts' => $counts,
            'service_mismatches' => $serviceMismatches,
            'held_customer_mismatches' => $heldCustomerMismatches,
            'unexpected_financial_records' => $unexpectedFinancialRecords,
        ];
        $reportHash = hash('sha256', $this->canonical($report));

        return CustomerServiceImportReconciliation::query()->create([
            'id' => (string) Str::uuid(), 'approval_id' => $approval->id, 'plan_id' => $plan->id,
            'actor_id' => $actor->id, 'status' => $status, 'report' => $report,
            'report_hash' => $reportHash, 'recorded_at' => now(),
        ]);
    }

    /** @return array{total:int,created:int,identical_retry:int,conflict:int,skipped:int,pending:int} */
    public function summary(CustomerServiceImportPlan $plan, ?CustomerServiceImportApproval $approval = null): array
    {
        $counts = ['total' => $plan->items()->count(), 'created' => 0, 'identical_retry' => 0, 'conflict' => 0, 'skipped' => 0, 'pending' => 0];
        if ($approval !== null) {
            foreach (CustomerServiceImportOutcome::query()->where('approval_id', $approval->id)
                ->selectRaw('status, count(*) AS count')->groupBy('status')->toBase()->get() as $row) {
                $key = match ($row->status) {
                    'CREATED' => 'created',
                    'IDENTICAL_RETRY' => 'identical_retry',
                    'CONFLICT' => 'conflict',
                    'SKIPPED' => 'skipped',
                    default => throw $this->invalid(),
                };
                $counts[$key] = (int) $row->count;
            }
            $counts['pending'] = $counts['total'] - $counts['created'] - $counts['identical_retry'] - $counts['conflict'] - $counts['skipped'];
        } else {
            $counts['pending'] = $counts['total'];
        }

        return $counts;
    }

    private function executeItem(CustomerServiceImportPlan $plan, CustomerServiceImportApproval $approval, CustomerServiceImportItem $item, int $actorId): void
    {
        DB::transaction(function () use ($plan, $approval, $item, $actorId): void {
            $this->assertGate($plan);
            $this->assertApproval($plan, $approval);
            $this->lockAdministrators($actorId, $approval->approved_by);
            $item = CustomerServiceImportItem::query()->where('plan_id', $plan->id)->whereKey($item->id)->lockForUpdate()->firstOrFail();
            if (CustomerServiceImportOutcome::query()->where('approval_id', $approval->id)->where('item_id', $item->id)->exists()) {
                return;
            }
            $data = $item->planned_payload;
            if ($data['readiness'] !== 'READY' || $data['payload'] === null
                || $data['customer_id'] === null || $data['binding_id'] === null) {
                $this->record($plan, $approval, $item, $actorId, 'SKIPPED', 'SERVICE_NOT_READY');

                return;
            }

            $identityPlan = CustomerImportRun::query()->findOrFail($plan->run_id);
            $identityItem = CustomerImportRunItem::query()->where('run_id', $identityPlan->id)->findOrFail($item->run_item_id);
            $identity = $identityItem->identity_payload;
            $binding = CustomerIdentityBinding::query()->whereKey($data['binding_id'])->lockForUpdate()->first();
            if ($binding === null || $binding->customer_id !== $data['customer_id']
                || $binding->source_system !== $identityPlan->source_system
                || $binding->legacy_customer_id !== $identityItem->legacy_customer_id
                || $binding->identity_fingerprint !== $identityItem->identity_fingerprint) {
                $this->record($plan, $approval, $item, $actorId, 'CONFLICT', 'IDENTITY_BINDING_CHANGED');

                return;
            }
            $customer = Customer::query()->whereKey($binding->customer_id)->lockForUpdate()->first();
            if ($customer === null || ! $customer->migration_hold
                || $customer->legacy_customer_id !== $identity['CustomerID']
                || $customer->name !== $identity['Name'] || $customer->phone !== $identity['Phone']
                || $customer->status !== $identity['customer_status'] || $customer->status !== 'ACTIVE') {
                $this->record($plan, $approval, $item, $actorId, 'CONFLICT', 'CUSTOMER_IDENTITY_OR_HOLD_CHANGED');

                return;
            }
            $priorSuccess = CustomerServiceImportOutcome::query()->where('item_id', $item->id)
                ->whereIn('status', ['CREATED', 'IDENTICAL_RETRY'])->orderByDesc('recorded_at')->first();
            if ($priorSuccess !== null) {
                if ($this->serviceMatches($customer, $data['payload'], $priorSuccess)) {
                    $this->record($plan, $approval, $item, $actorId, 'IDENTICAL_RETRY', 'ALREADY_IMPORTED',
                        $priorSuccess->connection_id, $priorSuccess->meter_id, $priorSuccess->installation_id, $this->eventIds($priorSuccess->status_event_ids));
                } else {
                    $this->record($plan, $approval, $item, $actorId, 'CONFLICT', 'SERVICE_DRIFT');
                }

                return;
            }
            if ($customer->connections()->exists()
                || DB::table('meters')->where('meter_number', $data['payload']['meter_number'])->exists()) {
                $this->record($plan, $approval, $item, $actorId, 'CONFLICT', 'SERVICE_TARGET_ALREADY_EXISTS');

                return;
            }
            $actor = User::query()->whereKey($actorId)->sharedLock()->first();
            if ($actor === null || ! $actor->active || $actor->role !== 'ADMIN') {
                throw new AuthorizationException('An active administrator is required to execute the service import.');
            }

            $payload = $data['payload'];
            DB::select("SELECT set_config('belbur.customer_service_executor', ?, true)", [self::POLICY_VERSION]);
            DB::select("SELECT set_config('belbur.customer_service_plan_id', ?, true)", [$plan->id]);
            DB::select("SELECT set_config('belbur.customer_service_item_id', ?, true)", [(string) $item->id]);
            DB::select("SELECT set_config('belbur.customer_service_approval_id', ?, true)", [$approval->id]);
            DB::select("SELECT set_config('belbur.customer_service_actor_id', ?, true)", [(string) $actorId]);
            $service = $this->lifecycle->createImportedHeldConnectionWithMeter($customer, $payload, $actor->id);
            $connection = $service['connection'];
            $meter = $service['meter'];
            $installation = $service['installation'];

            $eventIds = [];
            if ($payload['disconnection'] !== null) {
                $event = ConnectionStatusEvent::query()->create([
                    'connection_id' => $connection->id,
                    'event_type' => 'DISCONNECTION',
                    'effective_date' => $payload['disconnection']['date'],
                    'reason' => $payload['disconnection']['reason'],
                    'reconnection_fee' => null,
                    'notes' => $payload['disconnection']['notes'],
                    'created_by' => $actor->id,
                ]);
                $eventIds[] = $event->id;
            }
            if ($payload['reconnection'] !== null) {
                $event = ConnectionStatusEvent::query()->create([
                    'connection_id' => $connection->id,
                    'event_type' => 'RECONNECTION',
                    'effective_date' => $payload['reconnection']['date'],
                    'reason' => null,
                    'reconnection_fee' => null,
                    'notes' => $payload['reconnection']['notes'],
                    'created_by' => $actor->id,
                ]);
                $eventIds[] = $event->id;
            }
            $this->record($plan, $approval, $item, $actor->id, 'CREATED', 'CREATED', $connection->id, $meter->id, $installation->id, $eventIds);
            $this->clearExecutionContext();
        });
    }

    /** @param array{connection_date:string,meter_number:string,initial_reading:string,connection_status:string,zone:?string,address:?string,disconnection:?array{date:string,reason:?string,notes:?string},reconnection:?array{date:string,notes:?string}} $payload */
    private function serviceMatches(Customer $customer, array $payload, CustomerServiceImportOutcome $outcome): bool
    {
        if (! $customer->migration_hold) {
            return false;
        }
        $connection = Connection::query()->find($outcome->connection_id);
        $meter = Meter::query()->find($outcome->meter_id);
        $installation = MeterInstallation::query()->find($outcome->installation_id);
        if ($connection === null || $meter === null || $installation === null
            || $connection->customer_id !== $customer->id || $connection->connected_at !== $payload['connection_date']
            || $connection->status !== $payload['connection_status'] || $connection->zone !== $payload['zone']
            || $connection->address !== $payload['address'] || $meter->meter_number !== $payload['meter_number']
            || $meter->status !== 'INSTALLED' || $installation->connection_id !== $connection->id
            || $installation->meter_id !== $meter->id || $installation->installed_at->toDateString() !== $payload['connection_date']
            || $installation->initial_reading !== $payload['initial_reading']) {
            return false;
        }
        $expectedEvents = [];
        if ($payload['disconnection'] !== null) {
            $expectedEvents[] = ['type' => 'DISCONNECTION', 'date' => $payload['disconnection']['date'], 'reason' => $payload['disconnection']['reason'], 'notes' => $payload['disconnection']['notes']];
        }
        if ($payload['reconnection'] !== null) {
            $expectedEvents[] = ['type' => 'RECONNECTION', 'date' => $payload['reconnection']['date'], 'reason' => null, 'notes' => $payload['reconnection']['notes']];
        }
        $eventIds = $this->eventIds($outcome->status_event_ids);
        $events = ConnectionStatusEvent::query()->whereIn('id', $eventIds)->where('connection_id', $connection->id)->orderBy('id')->get();
        if ($events->count() !== count($expectedEvents) || $eventIds !== $events->modelKeys()) {
            return false;
        }
        foreach ($expectedEvents as $index => $expected) {
            $event = $events[$index];
            if ($event->event_type !== $expected['type'] || $event->effective_date->toDateString() !== $expected['date']
                || $event->reason !== $expected['reason'] || $event->notes !== $expected['notes'] || $event->reconnection_fee !== null) {
                return false;
            }
        }

        return true;
    }

    private function verifiedPlan(CustomerServiceImportPlan $plan): CustomerServiceImportPlan
    {
        $plan = CustomerServiceImportPlan::query()->findOrFail($plan->id);
        $payload = $plan->planned_payload;
        if (($payload['policy_version'] ?? null) !== CustomerServiceImportPlanning::POLICY_VERSION
            || ! is_string($payload['source_checksum'] ?? null)
            || ! is_string($payload['selection_hash'] ?? null)
            || preg_match('/\A[a-f0-9]{64}\z/', $plan->plan_hash) !== 1) {
            throw $this->invalid();
        }
        $items = $plan->items()->orderBy('id')->get();
        $canonicalItems = [];
        foreach ($items as $item) {
            $data = $item->planned_payload;
            if (! hash_equals($item->payload_hash, hash('sha256', $this->canonical([$plan->plan_hash, $data])))) {
                throw $this->invalid();
            }
            $canonicalItems[] = $data;
        }
        $canonicalPlanPayload = $payload;
        unset($canonicalPlanPayload['items']);
        if (! hash_equals($plan->plan_hash, hash('sha256', $this->canonical([$canonicalPlanPayload, $canonicalItems])))) {
            throw $this->invalid();
        }

        return $plan;
    }

    private function assertGate(CustomerServiceImportPlan $plan): void
    {
        if (config('customer-imports.service_execution_enabled') !== true) {
            throw new AuthorizationException('Stage B service import execution is disabled.');
        }
        if (app()->environment('testing')) {
            if (DB::selectOne('SELECT current_database() AS name')->name !== 'belbur_aqua_test') {
                throw new AuthorizationException('Synthetic Stage B execution is restricted to the isolated PostgreSQL test database.');
            }

            return;
        }
        if (! app()->environment('local')) {
            throw new AuthorizationException('Stage B execution is only authorized for the specifically enabled local development environment.');
        }
        $grant = $this->environment->assertCurrent(true);
        $context = $plan->planned_payload;
        if ($grant->source_checksum !== ($context['source_checksum'] ?? null)
            || $grant->pilot_selection_hash !== ($context['selection_hash'] ?? null)) {
            throw new AuthorizationException('The local service-import grant does not authorize this exact source and selection.');
        }
    }

    private function assertApproval(CustomerServiceImportPlan $plan, CustomerServiceImportApproval $approval): void
    {
        if ($approval->plan_id !== $plan->id || ! hash_equals($plan->plan_hash, $approval->plan_hash)
            || ! $approval->acknowledged || $approval->approved_at->isFuture() || ! $approval->expires_at->isFuture()) {
            throw $this->invalid();
        }
    }

    private function lockAdministrators(int $executorId, int $approverId): void
    {
        $users = User::query()->whereIn('id', array_unique([$executorId, $approverId]))->orderBy('id')->sharedLock()->get()->keyBy('id');
        foreach ([$executorId, $approverId] as $id) {
            $user = $users->get($id);
            if ($user === null || ! $user->active || $user->role !== 'ADMIN') {
                throw new AuthorizationException('An active administrator approval and executor are required.');
            }
        }
    }

    /** @param list<int> $eventIds */
    private function record(CustomerServiceImportPlan $plan, CustomerServiceImportApproval $approval, CustomerServiceImportItem $item, int $actorId, string $status, string $code, ?int $connectionId = null, ?int $meterId = null, ?int $installationId = null, array $eventIds = []): void
    {
        CustomerServiceImportOutcome::query()->create([
            'approval_id' => $approval->id,
            'plan_id' => $plan->id,
            'item_id' => $item->id,
            'status' => $status,
            'connection_id' => $connectionId,
            'meter_id' => $meterId,
            'installation_id' => $installationId,
            'status_event_ids' => $eventIds,
            'actor_id' => $actorId,
            'code' => $code,
            'recorded_at' => now(),
        ]);
    }

    private function clearExecutionContext(): void
    {
        foreach ([
            'belbur.customer_service_executor', 'belbur.customer_service_plan_id',
            'belbur.customer_service_item_id', 'belbur.customer_service_approval_id',
            'belbur.customer_service_actor_id',
        ] as $setting) {
            DB::select('SELECT set_config(?, ?, true)', [$setting, '']);
        }
    }

    /** @return list<int> */
    private function eventIds(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_map('intval', array_filter($value, static fn (mixed $id): bool => is_int($id) || (is_string($id) && ctype_digit($id)))));
    }

    private function canonical(mixed $value): string
    {
        $normalize = static function (mixed $value) use (&$normalize): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }
            foreach ($value as $key => $item) {
                $value[$key] = $normalize($item);
            }

            return $value;
        };

        return json_encode($normalize($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function invalid(): ValidationException
    {
        return ValidationException::withMessages(['service_import' => 'The service import plan or approval is stale, incomplete, or not authorized. Review and prepare a fresh plan.']);
    }
}
