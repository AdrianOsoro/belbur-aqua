<?php

namespace App\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class DataHealthService
{
    /** @return array<string, array{label: string, description: string, severity: 'error'|'warning'}> */
    public function checks(): array
    {
        return [
            'billing_without_bill' => ['label' => 'Billing readings without bills', 'description' => 'Billing readings that have no linked bill.', 'severity' => 'error'],
            'monitoring_with_bill' => ['label' => 'Monitoring readings with bills', 'description' => 'Monitoring readings must not generate bills.', 'severity' => 'error'],
            'bill_reading_mismatch' => ['label' => 'Bill reading or arithmetic mismatch', 'description' => 'Bill ownership, period, readings, consumption, rate or charges disagree with the linked reading or original tariff. The stored standing fee is preserved.', 'severity' => 'error'],
            'billing_baseline_mismatch' => ['label' => 'Billing baseline mismatch', 'description' => 'The previous reading differs from the preceding billing-period reading on the same installation, or its initial reading. Monitoring is excluded.', 'severity' => 'error'],
            'bill_overallocated' => ['label' => 'Overallocated bills', 'description' => 'Payment allocations exceed bill charges.', 'severity' => 'error'],
            'payment_overallocated' => ['label' => 'Overallocated payments', 'description' => 'Charge allocations exceed the payment amount.', 'severity' => 'error'],
            'reconnection_overallocated' => ['label' => 'Overallocated reconnection fees', 'description' => 'Payment allocations exceed reconnection fees.', 'severity' => 'error'],
            'adjustment_overallocated' => ['label' => 'Invalid adjustment allocations', 'description' => 'Allocations exceed debit adjustments, or target an accounting credit.', 'severity' => 'error'],
            'allocation_customer_mismatch' => ['label' => 'Allocation customer mismatch', 'description' => 'The payment customer differs from the customer owning the allocated charge.', 'severity' => 'error'],
            'bill_status_mismatch' => ['label' => 'Bill status mismatch', 'description' => 'Bill status disagrees with total charges and current allocations: zero-total or fully allocated bills are PAID, unallocated bills UNPAID, and others PARTIALLY_PAID.', 'severity' => 'error'],
            'active_installation_conflict' => ['label' => 'Conflicting active installations', 'description' => 'An unremoved installation shares its connection or meter with another unremoved installation. Each installation is reported once.', 'severity' => 'error'],
            'active_connection_without_meter' => ['label' => 'Active connections without meters', 'description' => 'Active connections without an unremoved installation. This can be valid before installation and needs review, not automatic repair.', 'severity' => 'warning'],
        ];
    }

    /** @return array<string, int> */
    public function summary(): array
    {
        $counts = [];
        foreach (array_keys($this->checks()) as $check) {
            $counts[$check] = DB::query()->fromSub($this->query($check), 'findings')->count();
        }

        return $counts;
    }

    /** @return LengthAwarePaginator<int, \stdClass> */
    public function findings(string $check, int $perPage = 25): LengthAwarePaginator
    {
        return $this->query($check)->orderBy('record_id')->paginate(max(1, min(100, $perPage)));
    }

    private function query(string $check): Builder
    {
        if (! array_key_exists($check, $this->checks())) {
            throw new InvalidArgumentException('Unknown data health check: '.$check);
        }

        if ($check === 'billing_without_bill' || $check === 'monitoring_with_bill') {
            $query = DB::table('meter_readings as r')
                ->join('meter_installations as i', 'i.id', '=', 'r.meter_installation_id')
                ->join('connections as c', 'c.id', '=', 'i.connection_id')
                ->join('customers as customer', 'customer.id', '=', 'c.customer_id')
                ->leftJoin('bills as b', 'b.meter_reading_id', '=', 'r.id');
            $missing = $check === 'billing_without_bill';
            $query->where('r.reading_purpose', $missing ? 'BILLING' : 'MONITORING');
            $missing ? $query->whereNull('b.id') : $query->whereNotNull('b.id');

            return $this->columns($query, 'r.id', "CONCAT(c.connection_number, ' / ', r.billing_period)", 'r.id',
                $missing ? 'Billing reading has no bill.' : 'Monitoring reading has a linked bill.',
                $missing ? "'Linked bill'" : "'No bill'", 'b.bill_number');
        }

        if ($check === 'payment_overallocated') {
            $query = DB::table('payments as p')
                ->join('customers as customer', 'customer.id', '=', 'p.customer_id')
                ->leftJoinSub($this->allocationTotals('payment_id'), 'allocated', 'allocated.payment_id', '=', 'p.id')
                ->whereRaw('COALESCE(allocated.amount, 0) > p.amount');

            return $this->columns($query, 'p.id', 'p.payment_number', 'NULL', 'Allocations exceed payment amount.', 'p.amount', 'allocated.amount');
        }

        if ($check === 'reconnection_overallocated' || $check === 'adjustment_overallocated') {
            $fee = $check === 'reconnection_overallocated';
            $table = $fee ? 'reconnection_requests' : 'account_adjustments';
            $key = $fee ? 'reconnection_request_id' : 'account_adjustment_id';
            $amount = $fee ? 't.fee_amount' : "CASE WHEN t.type = 'CREDIT_ADJUSTMENT' THEN 0 ELSE t.amount END";
            $reference = $fee ? 't.request_number' : "COALESCE(t.reference, CONCAT('ADJ-', t.id))";
            $query = DB::table($table.' as t')
                ->join('customers as customer', 'customer.id', '=', 't.customer_id')
                ->joinSub($this->allocationTotals($key), 'allocated', 'allocated.'.$key, '=', 't.id')
                ->whereRaw("allocated.amount > ({$amount})");

            return $this->columns($query, 't.id', $reference, 'NULL',
                'Allocations exceed eligible charge amount; accounting credits cannot receive allocations.', $amount, 'allocated.amount');
        }

        if ($check === 'allocation_customer_mismatch') {
            $owner = 'COALESCE(c.customer_id, fee.customer_id, adjustment.customer_id)';
            $query = DB::table('payment_allocations as a')
                ->join('payments as p', 'p.id', '=', 'a.payment_id')
                ->leftJoin('bills as b', 'b.id', '=', 'a.bill_id')
                ->leftJoin('connections as c', 'c.id', '=', 'b.connection_id')
                ->leftJoin('reconnection_requests as fee', 'fee.id', '=', 'a.reconnection_request_id')
                ->leftJoin('account_adjustments as adjustment', 'adjustment.id', '=', 'a.account_adjustment_id')
                ->join('customers as customer', fn ($join) => $join->whereRaw("customer.id = {$owner}"))
                ->whereRaw("p.customer_id <> {$owner}");

            return $this->columns($query, 'a.id', "CONCAT(p.payment_number, ' / ', COALESCE(b.bill_number, fee.request_number, adjustment.reference, CONCAT('ADJ-', adjustment.id)))", 'b.meter_reading_id',
                'Payment and charge belong to different customers. Customer link identifies the charge owner.', $owner, 'p.customer_id');
        }

        if ($check === 'active_connection_without_meter') {
            $query = DB::table('connections as c')
                ->join('customers as customer', 'customer.id', '=', 'c.customer_id')
                ->where('c.status', 'ACTIVE')
                ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('meter_installations as i')
                    ->whereColumn('i.connection_id', 'c.id')->whereNull('i.removed_at'));

            return $this->columns($query, 'c.id', 'c.connection_number', 'NULL', 'Active connection has no active meter installation; it may be awaiting installation.', "'Active installation'", "'No active installation'");
        }

        if ($check === 'active_installation_conflict') {
            $active = fn (string $column) => DB::table('meter_installations')->whereNull('removed_at')
                ->select($column)->selectRaw('COUNT(*) as active_count')->groupBy($column);
            $query = DB::table('meter_installations as i')
                ->join('connections as c', 'c.id', '=', 'i.connection_id')
                ->join('customers as customer', 'customer.id', '=', 'c.customer_id')
                ->join('meters as m', 'm.id', '=', 'i.meter_id')
                ->joinSub($active('connection_id'), 'connections_active', 'connections_active.connection_id', '=', 'i.connection_id')
                ->joinSub($active('meter_id'), 'meters_active', 'meters_active.meter_id', '=', 'i.meter_id')
                ->whereNull('i.removed_at')
                ->where(fn (Builder $q) => $q->where('connections_active.active_count', '>', 1)->orWhere('meters_active.active_count', '>', 1));

            return $this->columns($query, 'i.id', "CONCAT(c.connection_number, ' / ', m.meter_number)", 'NULL',
                'Multiple active installations share this connection or meter.', "'connection=1; meter=1'",
                "CONCAT('connection=', connections_active.active_count, '; meter=', meters_active.active_count)");
        }

        $query = $this->bills();
        if ($check === 'billing_baseline_mismatch') {
            // Same ordering as ReadingService: earlier billing periods, never monitoring or another installation.
            $baseline = "COALESCE((SELECT prior.reading_value FROM meter_readings prior
                WHERE prior.meter_installation_id = r.meter_installation_id
                  AND prior.reading_purpose = 'BILLING' AND prior.billing_period < r.billing_period
                ORDER BY prior.billing_period DESC, prior.id DESC LIMIT 1), i.initial_reading)";
            $query->where('r.reading_purpose', 'BILLING')->whereRaw("b.previous_reading <> {$baseline}");

            return $this->columns($query, 'b.id', 'b.bill_number', 'r.id', 'Previous reading differs from the installation billing baseline.', $baseline, 'b.previous_reading');
        }

        if ($check === 'bill_reading_mismatch') {
            // PostgreSQL numeric arithmetic and ROUND match Decimal's half-away-from-zero rounding.
            // Pick the whole-consumption bracket from the bill's original schedule, not today's tariff.
            $consumption = '(b.current_reading - b.previous_reading)';
            $rate = "(SELECT bracket.rate_per_m3 FROM tariff_brackets bracket
                WHERE bracket.tariff_schedule_id = b.tariff_schedule_id
                  AND bracket.min_consumption <= {$consumption}
                  AND (bracket.max_consumption IS NULL OR bracket.max_consumption >= {$consumption})
                ORDER BY bracket.min_consumption, bracket.id LIMIT 1)";
            $charge = "ROUND({$consumption} * {$rate}, 2)";
            $query->whereRaw("(b.current_reading <> r.reading_value
                OR b.connection_id <> i.connection_id OR b.billing_period <> r.billing_period
                OR b.consumption <> {$consumption} OR {$rate} IS NULL
                OR b.rate_per_m3 <> {$rate} OR b.consumption_charge <> {$charge}
                OR b.consumption_charge <> ROUND(b.consumption * b.rate_per_m3, 2)
                OR b.total_charges <> b.consumption_charge + b.standing_fee
                OR b.total_charges <> {$charge} + b.standing_fee)");

            return $this->columns($query, 'b.id', 'b.bill_number', 'r.id', 'Linked reading, ownership, period, consumption or original-tariff bill arithmetic differs.',
                "CONCAT('connection=', i.connection_id, '; period=', r.billing_period, '; current=', r.reading_value, '; consumption=', {$consumption}, '; rate=', {$rate}, '; charge=', {$charge}, '; total=', {$charge} + b.standing_fee)",
                "CONCAT('connection=', b.connection_id, '; period=', b.billing_period, '; current=', b.current_reading, '; consumption=', b.consumption, '; rate=', b.rate_per_m3, '; charge=', b.consumption_charge, '; total=', b.total_charges)");
        }

        $query->leftJoinSub($this->allocationTotals('bill_id'), 'allocated', 'allocated.bill_id', '=', 'b.id');
        $amount = 'COALESCE(allocated.amount, 0)';
        if ($check === 'bill_overallocated') {
            $query->whereRaw("{$amount} > b.total_charges");

            return $this->columns($query, 'b.id', 'b.bill_number', 'r.id', 'Allocations exceed bill charges.', 'b.total_charges', $amount);
        }

        $status = "CASE WHEN b.total_charges = 0 OR {$amount} >= b.total_charges THEN 'PAID'
            WHEN {$amount} = 0 THEN 'UNPAID' ELSE 'PARTIALLY_PAID' END";
        $query->whereRaw("b.status <> ({$status})");

        return $this->columns($query, 'b.id', 'b.bill_number', 'r.id', 'Stored bill status differs from charges and allocations.', $status, 'b.status');
    }

    private function bills(): Builder
    {
        return DB::table('bills as b')
            ->join('meter_readings as r', 'r.id', '=', 'b.meter_reading_id')
            ->join('meter_installations as i', 'i.id', '=', 'r.meter_installation_id')
            ->join('connections as c', 'c.id', '=', 'b.connection_id')
            ->join('customers as customer', 'customer.id', '=', 'c.customer_id');
    }

    private function allocationTotals(string $foreignKey): Builder
    {
        return DB::table('payment_allocations')->select($foreignKey)
            ->selectRaw('SUM(amount) as amount')->groupBy($foreignKey);
    }

    /**
     * @param  literal-string  $id
     * @param  literal-string  $reference
     * @param  literal-string  $reading
     * @param  literal-string  $expected
     * @param  literal-string  $actual
     */
    private function columns(Builder $query, string $id, string $reference, string $reading, string $details, string $expected, string $actual): Builder
    {
        return $query->selectRaw("{$id} as record_id, CAST({$reference} AS TEXT) as reference,
            customer.id as customer_id, customer.name as customer_name, {$reading} as reading_id,
            CAST(? AS TEXT) as details, CAST(({$expected}) AS TEXT) as expected, CAST(({$actual}) AS TEXT) as actual", [$details]);
    }
}
