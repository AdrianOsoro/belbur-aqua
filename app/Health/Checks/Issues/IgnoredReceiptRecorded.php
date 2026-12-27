<?php

namespace App\Health\Checks\Issues;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class IgnoredReceiptRecorded extends Check
{
    public function key(): string
    {
        return 'ignored_receipt_recorded';
    }

    public function label(): string
    {
        return 'Payment under a reversed or set-aside M-Pesa receipt';
    }

    public function description(): string
    {
        return 'M-Pesa payments recorded under a receipt that M-Pesa reversed, or that was marked "not a customer payment" on the M-Pesa page. No money may have been received for them.';
    }

    public function guidance(): string
    {
        return 'Check the receipt on the M-Pesa statement. If the money was not received, open the customer\'s Payments tab and choose Reverse. If it was, mark this as OK.';
    }

    public function severity(): string
    {
        return self::URGENT;
    }

    public function query(): Builder
    {
        $query = DB::table('payments as p')->whereNull('p.reversed_at') // any method: a bank or cash entry of a reversed receipt is the same money
            ->join('customers as customer', 'customer.id', '=', 'p.customer_id')
            ->join('mpesa_transactions as t', fn ($join) => $join->whereRaw('UPPER(TRIM(p.transaction_reference)) IN (UPPER(TRIM(t.trans_id)), t.statement_code)')
                ->where(fn ($q) => $q->whereNotNull('t.mpesa_reversed_at')->orWhere(fn ($q) => $q->where('t.status', 'IGNORED')->where('p.method', 'MPESA'))));

        return $this->columns($query, 'p.id', "CONCAT(p.payment_number, ' / ', p.transaction_reference)", 'NULL',
            'The M-Pesa receipt is set aside as no money received.', "'No payment'", "COALESCE(t.note, 'Set aside')");
    }
}
