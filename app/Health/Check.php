<?php

namespace App\Health;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One data health check: a read-only query for the records it flags, plus what to tell the reader.
 *
 * Integrity checks guard rules the application itself keeps (a finding means a software fault);
 * issue checks find data that someone should fix or confirm (a finding is work to do).
 *
 * query() must select the columns of finding(): record_id, reference, customer_id, customer_name,
 * reading_id, details, expected and actual.
 */
abstract class Check
{
    public const INTEGRITY = 'integrity';

    public const ISSUE = 'issue';

    public const URGENT = 'urgent';

    public const REVIEW = 'review';

    abstract public function key(): string;

    abstract public function label(): string;

    /** What a finding is. */
    abstract public function description(): string;

    /** What to do about a finding. */
    abstract public function guidance(): string;

    abstract public function query(): Builder;

    public function audience(): string
    {
        return self::ISSUE;
    }

    public function severity(): string
    {
        return self::REVIEW;
    }

    /**
     * Where to fix one finding. Defaults to the reading when there is one, else the customer account.
     *
     * @return array{label: string, url: string}|null
     */
    public function link(object $finding): ?array
    {
        if (($finding->reading_id ?? null) !== null) {
            return ['label' => 'Review reading #'.$finding->reading_id, 'url' => route('admin.readings.corrections', ['search' => '#'.$finding->reading_id])];
        }
        if (($finding->customer_id ?? null) !== null) {
            return ['label' => 'Customer account', 'url' => route('admin.billing.accounts.show', ['customer' => $finding->customer_id])];
        }

        return null;
    }

    /** @return array{key: string, label: string, description: string, guidance: string, audience: string, severity: string} */
    public function metadata(): array
    {
        return [
            'key' => $this->key(), 'label' => $this->label(), 'description' => $this->description(),
            'guidance' => $this->guidance(), 'audience' => $this->audience(), 'severity' => $this->severity(),
        ];
    }

    /** The order findings are listed in (and kept in, when a check finds more than are kept). */
    public function order(Builder $findings): Builder
    {
        return $findings->orderBy('record_id');
    }

    /**
     * Whether order() ranks the findings (most important first), so a saved scan is listed in the order it was
     * saved, not newest first.
     */
    public function ranked(): bool
    {
        return false;
    }

    /**
     * Select the uniform finding columns. Every argument is a trusted SQL expression from the check itself.
     *
     * @param  literal-string  $id
     * @param  literal-string  $reference
     * @param  literal-string  $reading
     * @param  literal-string  $expected
     * @param  literal-string  $actual
     * @param  literal-string  $customerId
     * @param  literal-string  $customerName
     */
    protected function columns(Builder $query, string $id, string $reference, string $reading, string $details, string $expected, string $actual, string $customerId = 'customer.id', string $customerName = 'customer.name'): Builder
    {
        return $query->selectRaw("{$id} as record_id, CAST({$reference} AS TEXT) as reference,
            {$customerId} as customer_id, {$customerName} as customer_name, {$reading} as reading_id,
            CAST(? AS TEXT) as details, CAST(({$expected}) AS TEXT) as expected, CAST(({$actual}) AS TEXT) as actual", [$details]);
    }

    /** Sum of allocations per charge, keyed by the given payment_allocations column. */
    protected function allocationTotals(string $foreignKey): Builder
    {
        return DB::table('payment_allocations')->select($foreignKey)
            ->selectRaw('SUM(amount) as amount')->whereNotNull($foreignKey)->groupBy($foreignKey);
    }

    /** Bills with their reading, installation, connection and customer (aliases b, r, i, c, customer). */
    protected function bills(): Builder
    {
        return DB::table('bills as b')
            ->join('meter_readings as r', 'r.id', '=', 'b.meter_reading_id')
            ->join('meter_installations as i', 'i.id', '=', 'r.meter_installation_id')
            ->join('connections as c', 'c.id', '=', 'b.connection_id')
            ->join('customers as customer', 'customer.id', '=', 'c.customer_id');
    }
}
