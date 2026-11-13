<?php

namespace App\Health\Checks\Issues;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class DuplicatePaymentReference extends Check
{
    public function key(): string
    {
        return 'duplicate_payment_reference';
    }

    public function label(): string
    {
        return 'Same payment reference recorded twice';
    }

    public function description(): string
    {
        return 'Payments that share a transaction reference (such as an M-Pesa code) with another payment, other than a confirmed split between customers. Usually the same receipt entered twice.';
    }

    public function guidance(): string
    {
        return 'Open the customer\'s statement and compare the payments. If one is a duplicate, open its Payments tab and choose Reverse; if it belongs to another customer, choose Move. If both are genuine, mark this as OK.';
    }

    public function severity(): string
    {
        return self::URGENT;
    }

    public function query(): Builder
    {
        // Per payment method: a bank slip number equal to an M-Pesa code is not the same payment twice.
        $key = "CONCAT(method, ':', UPPER(TRIM(transaction_reference)))";
        // Placeholders such as "M-PESA" or "cash" are not receipt numbers, so sharing them means nothing.
        $placeholder = '^(M-?PESA|MPESA|CASH|BANK|CHEQUE|N/?A|NONE|NIL|-+|0+)$';
        $shared = DB::table('payments')->selectRaw("{$key} as reference_key, COUNT(*) as uses, STRING_AGG(payment_number, ', ' ORDER BY id) as payments")
            ->whereNotNull('transaction_reference')->whereNull('reversed_at')
            // Payments under a known M-Pesa receipt are capped at its amount: shares and the rest after a corrected
            // amount are not duplicates.
            ->whereRaw("NOT (method = 'MPESA' AND EXISTS (SELECT 1 FROM mpesa_transactions t WHERE UPPER(TRIM(t.trans_id)) = UPPER(TRIM(payments.transaction_reference))))")->whereRaw('LENGTH(UPPER(TRIM(transaction_reference))) >= 4')->whereRaw('UPPER(TRIM(transaction_reference)) !~ ?', [$placeholder])
            ->groupByRaw($key)
            // A confirmed split (later payments marked reference_shared, all for different customers) is fine.
            ->havingRaw('COUNT(*) > 1 AND (COUNT(DISTINCT customer_id) < COUNT(*) OR COUNT(*) FILTER (WHERE NOT reference_shared) > 1)');
        $query = DB::table('payments as p')->whereNull('p.reversed_at')
            ->join('customers as customer', 'customer.id', '=', 'p.customer_id')
            ->joinSub($shared, 'shared', fn ($join) => $join->whereRaw("shared.reference_key = CONCAT(p.method, ':', UPPER(TRIM(p.transaction_reference)))"));

        return $this->columns($query, 'p.id', "CONCAT(p.payment_number, ' / ', p.transaction_reference)", 'NULL',
            'Another payment has the same transaction reference.', "'One payment per reference'",
            "CONCAT('Used ', shared.uses, ' times: ', shared.payments)");
    }
}
