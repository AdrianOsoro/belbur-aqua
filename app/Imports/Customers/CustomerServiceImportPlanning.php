<?php

namespace App\Imports\Customers;

use App\Imports\Customers\Readers\ReaderMemoryBudget;
use App\Models\Customer;
use App\Models\CustomerIdentityBinding;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportRow;
use App\Models\CustomerImportRun;
use App\Models\CustomerServiceImportItem;
use App\Models\CustomerServiceImportPlan;
use App\Models\Meter;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Builds a separate immutable Stage B plan; it never writes operational service records. */
final class CustomerServiceImportPlanning
{
    public const POLICY_VERSION = CustomerServiceImportReadiness::POLICY_VERSION;

    public function __construct(
        private readonly CustomerIdentityPlanVerifier $identityPlans,
        private readonly CustomerServiceImportReadiness $readiness,
    ) {}

    public function prepare(CustomerImportRun $identityPlan, User $actor): CustomerServiceImportPlan
    {
        $actor = CustomerImportPreview::assertAdministrator($actor);
        $identityPlan = $this->identityPlans->verify($identityPlan);
        $batch = CustomerImportBatch::query()->findOrFail($identityPlan->batch_id);
        if ($batch->source_checksum !== $identityPlan->source_checksum) {
            throw $this->invalid();
        }

        $identityItems = $identityPlan->items()->orderBy('source_row')->orderBy('id')->get();
        $rowIds = $identityItems->pluck('source_row_id')->all();
        $rows = CustomerImportRow::query()->where('batch_id', $batch->id)->whereIn('id', $rowIds)->get()->keyBy('id');
        if ($rows->count() !== count($rowIds)) {
            throw $this->invalid();
        }

        $meterCounts = [];
        foreach ($rows as $row) {
            $meterNumber = $row->normalized_values['MeterNo'] ?? null;
            if (is_string($meterNumber) && $meterNumber !== '') {
                $meterCounts[$meterNumber] = ($meterCounts[$meterNumber] ?? 0) + 1;
            }
        }

        $candidateIds = $identityItems->pluck('legacy_customer_id')->filter()->unique()->values()->all();
        $bindings = CustomerIdentityBinding::query()->where('source_system', CustomerIdentityReadiness::SOURCE_SYSTEM)
            ->whereIn('legacy_customer_id', $candidateIds)->get()->keyBy('legacy_customer_id');
        $customerIds = $bindings->pluck('customer_id')->unique()->values()->all();
        $customers = Customer::query()->whereIn('id', $customerIds)->get()->keyBy('id');
        $meterNumbers = array_keys($meterCounts);
        $existingMeters = Meter::query()->whereIn('meter_number', $meterNumbers)->pluck('meter_number')->flip();
        $existingConnections = DB::table('connections')->whereIn('customer_id', $customerIds)->pluck('customer_id')->flip();

        $planned = [];
        foreach ($identityItems as $identityItem) {
            $budget = new ReaderMemoryBudget;
            $budget->assertAvailable(65536);
            $row = $rows->get($identityItem->source_row_id);
            if (! $row instanceof CustomerImportRow) {
                throw $this->invalid();
            }
            $binding = $identityItem->legacy_customer_id === null ? null : $bindings->get($identityItem->legacy_customer_id);
            $customer = $binding === null ? null : $customers->get($binding->customer_id);
            $identity = $identityItem->identity_payload;
            $matchingIdentity = $identityItem->identity_readiness === 'READY'
                && $binding !== null && $customer !== null
                && $binding->identity_fingerprint === $identityItem->identity_fingerprint
                && $binding->legacy_customer_id === $identityItem->legacy_customer_id
                && $customer->legacy_customer_id === $identity['CustomerID']
                && $customer->name === $identity['Name'] && $customer->phone === $identity['Phone']
                && $customer->status === $identity['customer_status'] && $customer->migration_hold;
            $values = $row->normalized_values;
            $meter = $values['MeterNo'] ?? null;
            $assessment = $this->readiness->assess(
                $values,
                $matchingIdentity,
                is_string($meter) && ($meterCounts[$meter] ?? 0) > 1,
                is_string($meter) && $existingMeters->has($meter),
            );
            $serviceFields = [
                'ConnectionDate', 'MeterNo', 'Zone', 'Address', 'OpeningReading', 'Status',
                'DisconnectedDate', 'DisconnectedReason', 'ReconnectedDate', 'DisconnectedBy', 'DisconnectedNote',
            ];
            $sourceIssues = array_values(array_filter($row->issues, static fn (array $issue): bool => in_array($issue['field'], $serviceFields, true)
                && ! in_array($issue['code'], [
                    'UNVERIFIED_SERVICE_DATA', 'UNVERIFIED_OPENING_READING', 'FINANCIAL_DATA_EXCLUDED',
                    'STATUS_NORMALIZED', 'TEXT_TRIMMED', 'ADDRESS_POLICY_UNRESOLVED',
                ], true)));
            if ($sourceIssues !== []) {
                $assessment['issues'] = [...$assessment['issues'], ...$sourceIssues];
                if ($assessment['readiness'] === 'READY') {
                    $assessment['readiness'] = 'REVIEW_REQUIRED';
                    $assessment['payload'] = null;
                }
            }
            if ($customer !== null && $existingConnections->has($customer->id)) {
                $assessment = [
                    'readiness' => 'BLOCKED', 'payload' => null,
                    'issues' => [...$assessment['issues'], [
                        'code' => 'EXISTING_CONNECTION', 'field' => 'CustomerID',
                        'message' => 'The imported customer already has a connection. Existing service will not be adopted or changed.',
                        'severity' => 'blocked',
                    ]],
                ];
            }
            $planned[] = [
                'run_item_id' => $identityItem->id,
                'source_row_id' => $identityItem->source_row_id,
                'source_row' => $identityItem->source_row,
                'customer_id' => $customer?->id,
                'binding_id' => $binding?->id,
                'readiness' => $assessment['readiness'],
                'payload' => $assessment['payload'],
                'issues' => $assessment['issues'],
            ];
        }

        $summary = ['total' => count($planned), 'ready' => 0, 'review_required' => 0, 'blocked' => 0];
        foreach ($planned as $item) {
            $summary[strtolower($item['readiness'])]++;
        }
        $ids = array_column(array_filter($planned, static fn (array $item): bool => $item['readiness'] === 'READY'), 'run_item_id');
        sort($ids, SORT_NUMERIC);
        $selectionHash = hash('sha256', json_encode([self::POLICY_VERSION, $identityPlan->plan_hash, $ids], JSON_THROW_ON_ERROR));
        $planPayload = [
            'policy_version' => self::POLICY_VERSION,
            'source_checksum' => $identityPlan->source_checksum,
            'source_manifest_hash' => $identityPlan->source_manifest_hash,
            'identity_plan_hash' => $identityPlan->plan_hash,
            'summary' => $summary,
            'selection_hash' => $selectionHash,
        ];
        $planHash = hash('sha256', $this->canonical([$planPayload, $planned]));

        return DB::transaction(function () use ($actor, $identityPlan, $batch, $planPayload, $planHash, $planned): CustomerServiceImportPlan {
            $lockedActor = User::query()->whereKey($actor->id)->sharedLock()->first();
            if ($lockedActor === null || ! $lockedActor->active || $lockedActor->role !== 'ADMIN') {
                throw new AuthorizationException('An active administrator is required to prepare a service import plan.');
            }
            $existing = CustomerServiceImportPlan::query()->where('plan_hash', $planHash)->first();
            if ($existing !== null) {
                return $existing;
            }
            $plan = CustomerServiceImportPlan::query()->create([
                'id' => (string) Str::uuid(), 'run_id' => $identityPlan->id, 'batch_id' => $batch->id,
                'plan_hash' => $planHash, 'planned_payload' => $planPayload,
                'planned_by' => $lockedActor->id, 'planned_at' => now(),
            ]);
            foreach (array_chunk($planned, 100) as $items) {
                $now = now();
                CustomerServiceImportItem::query()->insert(array_map(fn (array $item): array => [
                    'plan_id' => $plan->id, 'run_id' => $identityPlan->id,
                    'run_item_id' => $item['run_item_id'],
                    'planned_payload' => json_encode($item, JSON_THROW_ON_ERROR),
                    'payload_hash' => hash('sha256', $this->canonical([$planHash, $item])),
                    'created_at' => $now, 'updated_at' => $now,
                ], $items));
            }

            return $plan;
        });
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
        return ValidationException::withMessages(['service_plan' => 'The source or identity plan is no longer valid. Prepare a fresh reviewable plan.']);
    }
}
