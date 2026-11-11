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
        return 'Customers sharing a phone number';
    }

    public function description(): string
    {
        return 'Active customers with the same phone number. Often one person entered twice, for example by an import.';
    }

    public function guidance(): string
    {
        return 'Open both accounts. If they are the same person, move the connection to one account and deactivate the other; if not (a shared family phone), mark this as OK.';
    }

    public function query(): Builder
    {
        // Compare the last nine digits, so 0712 345 678 and +254 712 345 678 match.
        $key = "RIGHT(REGEXP_REPLACE(phone, '[^0-9]', '', 'g'), 9)";
        $shared = DB::table('customers')->where('status', 'ACTIVE')->whereRaw("LENGTH(REGEXP_REPLACE(phone, '[^0-9]', '', 'g')) >= 9")
            ->selectRaw("{$key} AS phone_key, STRING_AGG(customer_number, ', ' ORDER BY id) AS customers")
            ->groupByRaw($key)->havingRaw('COUNT(*) > 1');
        $query = DB::table('customers as customer')->where('customer.status', 'ACTIVE')
            ->joinSub($shared, 'shared', fn ($join) => $join->whereRaw("shared.phone_key = RIGHT(REGEXP_REPLACE(customer.phone, '[^0-9]', '', 'g'), 9)"));

        return $this->columns($query, 'customer.id', "CONCAT(customer.customer_number, ' / ', customer.phone)", 'NULL',
            'Another active customer has this phone number.', "'One customer per phone'", "CONCAT('Shared by ', shared.customers)");
    }
}
