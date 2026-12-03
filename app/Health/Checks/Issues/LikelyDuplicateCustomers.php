<?php

namespace App\Health\Checks\Issues;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Pairs of active customer records that are probably one person (fuzzy-match from belbur-aqua-rust, run nightly
 * before the scan by mpesa:find-likely-matches): very similar names and the same phone, the same name and address,
 * ... with the reasons. Most likely first. Read-only: staff decide. A shared phone alone is SharedPhoneNumber's.
 */
final class LikelyDuplicateCustomers extends Check
{
    public function key(): string
    {
        return 'likely_duplicate_customers';
    }

    public function label(): string
    {
        return 'Customers who may be the same person';
    }

    public function description(): string
    {
        return 'Two active customer records whose names, phone numbers and connection addresses suggest one person entered twice: for example very similar names and the same phone, or the same name at the same address. Each says why, most likely first.';
    }

    public function guidance(): string
    {
        return 'Open both accounts and compare them. If they are the same person, move the connection to one account and deactivate the other; if not (relatives, or tenants of one landlord), mark this as OK.';
    }

    public function order(Builder $findings): Builder
    {
        return $findings->orderByRaw("CASE confidence WHEN 'very likely' THEN 0 WHEN 'likely' THEN 1 ELSE 2 END")->orderBy('record_id');
    }

    public function ranked(): bool
    {
        return true;
    }

    public function query(): Builder
    {
        $query = DB::table('likely_duplicate_customers as d')
            ->join('customers as customer', 'customer.id', '=', 'd.customer_id')
            ->join('customers as other', 'other.id', '=', 'd.other_customer_id')
            ->where('customer.status', 'ACTIVE')->where('other.status', 'ACTIVE');

        return $this->columns($query, "CONCAT(d.customer_id, ':', d.other_customer_id)", "CONCAT(customer.customer_number, ' and ', other.customer_number)", 'NULL',
            'Found by fuzzy-match comparing names, phone numbers and connection addresses.',
            "CONCAT(UPPER(LEFT(d.confidence, 1)), SUBSTRING(d.confidence FROM 2), ' the same person as ', other.name, ' (', other.customer_number, ')')",
            "(SELECT STRING_AGG(reason, ' ' ORDER BY n) FROM jsonb_array_elements_text(d.reasons) WITH ORDINALITY AS r(reason, n))")
            ->addSelect(DB::raw('d.confidence AS confidence'));
    }
}
