<?php

namespace App\Imports\Customers;

use App\Models\Customer;
use App\Models\CustomerIdentityBinding;
use App\Models\CustomerImportRun;
use App\Models\CustomerImportRunItem;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** Internal snapshots contain identifiers and digests only, never customer values. */
final class CustomerIdentityImportSnapshot
{
    public const DOMAIN_TABLES = [
        'connections', 'meters', 'meter_installations', 'meter_readings',
        'meter_reading_corrections', 'connection_status_events', 'bills', 'bill_revisions',
        'payments', 'payment_allocations', 'payment_allocation_operations',
        'payment_allocation_adjustments', 'account_adjustments', 'service_fees',
        'service_fee_payments', 'reconnection_requests', 'reconnection_approvals',
        'tariff_schedules', 'tariff_brackets',
    ];

    /**
     * The baseline's existing customers remain in the native digest, including a prior pilot.
     * Only later CREATED receipts authorized for this entire source cohort can be excluded.
     *
     * @param  array<string, mixed>|null  $baseline
     * @return array<string, mixed>
     */
    public function capture(CustomerImportRun $plan, ?array $baseline = null): array
    {
        app(CustomerIdentityLocalEnvironment::class)->identity();

        return DB::transaction(function () use ($plan, $baseline): array {
            $connection = DB::connection();
            $timezone = $connection->selectOne("SELECT current_setting('TimeZone') AS timezone", [], false)->timezone;
            $connection->selectOne("SELECT set_config('TimeZone', 'UTC', true)", [], false);
            try {
                $items = $plan->items()->orderBy('id')->get();
                $bindings = CustomerIdentityBinding::query()->useWritePdo()->where(function ($query) use ($plan, $items): void {
                    $query->whereIn('operation_key', $items->pluck('operation_key')->filter()->all())
                        ->orWhere(function ($query) use ($plan, $items): void {
                            $query->where('source_system', $plan->source_system)->whereIn('legacy_customer_id', $items->pluck('legacy_customer_id')->filter(fn ($value): bool => $value !== null)->all());
                        });
                })->get();
                $cohort = $this->cohortBindings($plan);
                $customers = Customer::query()->useWritePdo()->where(function ($query) use ($items, $bindings): void {
                    $query->whereIn('id', $bindings->pluck('customer_id')->all())
                        ->orWhereIn('legacy_customer_id', $items->pluck('legacy_customer_id')->filter(fn ($value): bool => $value !== null)->all())
                        ->orWhereIn('phone', $items->map(fn (CustomerImportRunItem $item) => $item->identity_payload['Phone'])->filter(fn ($value): bool => $value !== null)->all());
                })->get();
                $targets = [];
                foreach ($items as $item) {
                    $receipts = $bindings->filter(fn (CustomerIdentityBinding $binding): bool => $binding->operation_key === $item->operation_key
                        || ($binding->source_system === $plan->source_system && $binding->legacy_customer_id === $item->legacy_customer_id))->values();
                    $binding = $receipts->count() === 1 ? $receipts->first() : null;
                    $customer = $binding === null ? null : $customers->firstWhere('id', $binding->customer_id);
                    $matches = $receipts->isEmpty() || ($binding !== null && $cohort->has($binding->id)
                        && $this->bindingMatches($binding, $plan, $item) && $customer !== null
                                                && $binding->customer_number === $customer->customer_number && $this->customerMatches($customer, $item));
                    $payload = $item->identity_payload;
                    foreach ($customers as $candidate) {
                        if ($customer !== null && $candidate->id === $customer->id) {
                            continue;
                        }
                        if ($candidate->legacy_customer_id === $item->legacy_customer_id
                            || ($payload['Phone'] !== null && $candidate->phone === $payload['Phone']
                                && mb_convert_case($candidate->name, MB_CASE_FOLD, 'UTF-8') === mb_convert_case((string) $payload['Name'], MB_CASE_FOLD, 'UTF-8'))) {
                            $matches = false;
                        }
                    }
                    $targets[$item->id] = [
                        'binding_id' => $binding?->id, 'customer_id' => $customer?->id, 'created_approval_id' => $binding?->approval_id,
                        'matches' => $matches, 'held' => $customer !== null && $customer->migration_hold,
                    ];
                }
                $bindingIds = $cohort->keys()->all();
                sort($bindingIds, SORT_STRING);
                $customerIds = $connection->table('customers')->useWritePdo()->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
                $excluded = [];
                if ($baseline !== null) {
                    foreach ($cohort as $binding) {
                        if (! in_array($binding->id, $baseline['source_binding_ids'], true)
                            && ! in_array((int) $binding->customer_id, $baseline['customer_ids'], true)) {
                            $excluded[] = (int) $binding->customer_id;
                        }
                    }
                }
                $domains = [];
                foreach (self::DOMAIN_TABLES as $table) {
                    $domains[$table] = $this->digest($table);
                }

                return [
                    'domains' => $domains, 'customers' => $this->digest('customers', $excluded),
                    'customer_ids' => $customerIds, 'source_binding_ids' => $bindingIds, 'targets' => $targets,
                ];
            } finally {
                $connection->selectOne("SELECT set_config('TimeZone', ?, true)", [$timezone], false);
            }
        });
    }

    /** @param array<string, mixed> $value */
    public static function hash(array $value): string
    {
        return hash('sha256', json_encode(self::canonical($value), JSON_THROW_ON_ERROR));
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonical(...), $value);
    }

    /** @return Collection<string, CustomerIdentityBinding> */
    private function cohortBindings(CustomerImportRun $plan): Collection
    {
        // The immutable CREATED outcome proves provenance; neither browser IDs nor merely
        // matching legacy IDs can turn an existing/native customer into an exclusion.
        return CustomerIdentityBinding::query()->useWritePdo()->select('customer_identity_bindings.*')
            ->join('customer_import_run_items as source_item', function ($join) use ($plan): void {
                $join->on('source_item.operation_key', '=', 'customer_identity_bindings.operation_key')
                    ->on('source_item.identity_fingerprint', '=', 'customer_identity_bindings.identity_fingerprint')
                    ->on('source_item.payload_hash', '=', 'customer_identity_bindings.payload_hash')
                    ->on('source_item.legacy_customer_id', '=', 'customer_identity_bindings.legacy_customer_id')
                    ->where('source_item.run_id', $plan->id);
            })
            ->join('customer_import_run_items as origin_item', function ($join): void {
                $join->on('origin_item.id', '=', 'customer_identity_bindings.run_item_id')
                    ->on('origin_item.run_id', '=', 'customer_identity_bindings.run_id')
                    ->on('origin_item.operation_key', '=', 'customer_identity_bindings.operation_key')
                    ->on('origin_item.identity_fingerprint', '=', 'customer_identity_bindings.identity_fingerprint')
                    ->on('origin_item.payload_hash', '=', 'customer_identity_bindings.payload_hash')
                    ->on('origin_item.legacy_customer_id', '=', 'customer_identity_bindings.legacy_customer_id');
            })
            ->join('customer_identity_approvals as origin_approval', function ($join): void {
                $join->on('origin_approval.id', '=', 'customer_identity_bindings.approval_id')
                    ->on('origin_approval.run_id', '=', 'origin_item.run_id');
            })
            ->join('customer_import_runs as origin_run', function ($join): void {
                $join->on('origin_run.id', '=', 'origin_approval.run_id')->on('origin_run.plan_hash', '=', 'origin_approval.plan_hash');
            })
            ->join('customer_identity_permits as origin_permit', 'origin_permit.approval_id', '=', 'origin_approval.id')
            ->join('customer_identity_outcomes as creation', function ($join): void {
                $join->on('creation.binding_id', '=', 'customer_identity_bindings.id')
                    ->on('creation.customer_id', '=', 'customer_identity_bindings.customer_id')
                    ->on('creation.approval_id', '=', 'origin_approval.id')->on('creation.run_id', '=', 'origin_item.run_id')
                    ->on('creation.run_item_id', '=', 'origin_item.id')->where('creation.outcome', 'CREATED')->where('creation.code', 'CREATED');
            })
            ->where('customer_identity_bindings.source_system', $plan->source_system)
            ->where('origin_run.source_system', $plan->source_system)->where('origin_run.source_checksum', $plan->source_checksum)
            ->where('origin_run.policy_version', CustomerIdentityPlanning::POLICY_VERSION)
            ->where('origin_approval.execution_policy_version', CustomerIdentityExecution::POLICY_VERSION)
            ->where('origin_approval.acknowledged', true)->where('origin_item.identity_readiness', 'READY')
            ->whereRaw('origin_permit.item_ids @> jsonb_build_array(origin_item.id)')
            ->get()->keyBy('id');
    }

    private function bindingMatches(CustomerIdentityBinding $binding, CustomerImportRun $plan, CustomerImportRunItem $item): bool
    {
        return $binding->source_system === $plan->source_system && $binding->legacy_customer_id === $item->legacy_customer_id
            && $binding->operation_key === $item->operation_key && $binding->identity_fingerprint === $item->identity_fingerprint
            && $binding->payload_hash === $item->payload_hash;
    }

    private function customerMatches(Customer $customer, CustomerImportRunItem $item): bool
    {
        $payload = $item->identity_payload;

        return $customer->legacy_customer_id === $payload['CustomerID'] && $customer->name === $payload['Name']
            && $customer->phone === $payload['Phone'] && $customer->status === $payload['customer_status']
            && $customer->migration_hold && preg_match('/\ACUS-[A-Z0-9]{8}\z/', (string) $customer->customer_number) === 1;
    }

    /** @param list<int> $excluded
     * @return array{count:int,hash:string}
     */
    private function digest(string $table, array $excluded = []): array
    {
        $where = $excluded === [] ? '' : ' WHERE snapshot_row.id NOT IN ('.implode(',', array_fill(0, count($excluded), '?')).')';
        // JSONB supplies canonical object keys; C collation fixes row order. Only the
        // server-side digest leaves PostgreSQL, including for operational/financial rows.
        $row = DB::connection()->selectOne('SELECT count(*) AS count, encode(sha256(convert_to('
            ."COALESCE(jsonb_agg(to_jsonb(snapshot_row.*) ORDER BY to_jsonb(snapshot_row.*)::text COLLATE \"C\")::text, '[]'), 'UTF8')), 'hex') AS hash "
            .'FROM public."'.$table.'" AS snapshot_row'.$where, $excluded, false);

        return ['count' => (int) $row->count, 'hash' => $row->hash];
    }
}
