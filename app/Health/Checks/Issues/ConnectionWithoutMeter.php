<?php

namespace App\Health\Checks\Issues;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ConnectionWithoutMeter extends Check
{
    public function key(): string
    {
        return 'active_connection_without_meter';
    }

    public function label(): string
    {
        return 'Active connections without meters';
    }

    public function description(): string
    {
        return 'Active connections with no installed meter, so they cannot be read or billed. Valid while a meter is awaited.';
    }

    public function guidance(): string
    {
        return 'Install the meter from the customer\'s page. If the meter is on order, mark this as OK with the expected date.';
    }

    public function query(): Builder
    {
        $query = DB::table('connections as c')
            ->join('customers as customer', 'customer.id', '=', 'c.customer_id')
            ->where('c.status', 'ACTIVE')
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('meter_installations as i')
                ->whereColumn('i.connection_id', 'c.id')->whereNull('i.removed_at'));

        return $this->columns($query, 'c.id', 'c.connection_number', 'NULL', 'Active connection has no active meter installation; it may be awaiting installation.', "'Active installation'", "'No active installation'");
    }
}
