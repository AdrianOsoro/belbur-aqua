<?php

namespace App\Health\Checks\Issues;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class SharedPhoneNumber extends Check
{
    public function key(): string
    {
        return 'duplicate_customer_phone';
    }

    public function label(): string
    {
        return 'Phone numbers used by several customers';
    }

    public function description(): string
    {
        return 'One line for each phone number that more than one active customer has. Two customers who look like the same person are listed under "Customers who may be the same person" instead.';
    }

    public function guidance(): string
    {
        return 'A shared family phone is fine: mark it as OK. If the number is wrong for one of them, correct it, or their texts reach someone else.';
    }

    public function query(): Builder
    {
        // Compare the last nine digits, so 0712 345 678 and +254 712 345 678 match.
        $key = "RIGHT(REGEXP_REPLACE(phone, '[^0-9]', '', 'g'), 9)";
        $shared = DB::table('customers')->where('status', 'ACTIVE')->whereRaw("LENGTH(REGEXP_REPLACE(phone, '[^0-9]', '', 'g')) >= 9")
            ->selectRaw("{$key} AS phone_key, MIN(id) AS first_id, MAX(id) AS last_id, COUNT(*) AS customers, STRING_AGG(CONCAT(name, ' (', customer_number, ')'), ', ' ORDER BY id) AS names")
            ->groupByRaw($key)->havingRaw('COUNT(*) > 1');
        $query = DB::table('customers as customer')
            ->joinSub($shared, 'shared', fn ($join) => $join->on('shared.first_id', '=', 'customer.id'))
            // A pair already listed as probably one person is one thing to decide, not two.
            ->where(fn (Builder $q) => $q->where('shared.customers', '>', 2)->orWhereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('likely_duplicate_customers as d')
                ->whereColumn('d.customer_id', 'shared.first_id')->whereColumn('d.other_customer_id', 'shared.last_id')));

        // The newest customer and how many are part of the record, so "OK" is asked again when someone else gets the number.
        return $this->columns($query, "CONCAT(shared.phone_key, ':', shared.last_id, ':', shared.customers)", 'customer.phone', 'NULL',
            'Used by more than one active customer.', "'One customer, or a phone they share'", 'shared.names');
    }
}
