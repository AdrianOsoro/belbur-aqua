<?php

namespace App\Health\Checks\Integrity;

use App\Health\Check;
use App\Services\AccountService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Unused payment credit must already settle every charge it can pay (PaymentService::applyCustomerCredit
 * runs after every payment, bill, fee, debit adjustment and reading correction). New-service fees are
 * excluded: water credit never pays them.
 */
final class CreditNotApplied extends Check
{
    public function key(): string
    {
        return 'credit_not_applied';
    }

    public function label(): string
    {
        return 'Credit not applied to unpaid charges';
    }

    public function description(): string
    {
        return 'Customers holding unused payment credit while a bill, reconnection fee or debit adjustment of theirs is still unpaid.';
    }

    public function guidance(): string
    {
        return 'Accounts from before November 2026 can be left like this by older versions of the app. Whoever runs the server can settle them safely, oldest charge first and fully audited: php artisan payments:apply-credit (lists them), then php artisan payments:apply-credit --apply. If new accounts keep appearing, send the export to support.';
    }

    public function audience(): string
    {
        return self::INTEGRITY;
    }

    public function query(): Builder
    {
        $credit = DB::table('payments as p')
            ->select('p.customer_id')
            ->whereNull('p.reversed_at')
            ->selectRaw('SUM(p.amount - COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.payment_id = p.id), 0)) AS credit')
            ->groupBy('p.customer_id')
            ->havingRaw('SUM(p.amount - COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.payment_id = p.id), 0)) > 0');
        $unpaid = <<<'SQL'
            (SELECT COALESCE(SUM(b.total_charges - COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.bill_id = b.id), 0)), 0)
               FROM bills b JOIN connections c ON c.id = b.connection_id
              WHERE c.customer_id = customer.id AND b.status <> 'VOID'
                AND b.total_charges > COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.bill_id = b.id), 0))
          + (SELECT COALESCE(SUM(r.fee_amount - COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.reconnection_request_id = r.id), 0)), 0)
               FROM reconnection_requests r
              WHERE r.customer_id = customer.id
                AND r.fee_amount > COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.reconnection_request_id = r.id), 0))
          + (SELECT COALESCE(SUM(d.amount - COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.account_adjustment_id = d.id), 0)), 0)
               FROM account_adjustments d
              WHERE d.customer_id = customer.id AND d.type IN ('OPENING_BALANCE', 'DEBIT_ADJUSTMENT')
                AND d.amount > COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.account_adjustment_id = d.id), 0)
                AND
        SQL
            // Not an undone debit: its undo credit cancels it, and automatic credit never pays it (PaymentService).
            // Counted as unpaid, every customer with one and any spare credit was flagged for good.
            .' '.AccountService::notUndoneSql('d').')';
        $query = DB::table('customers as customer')
            ->joinSub($credit, 'credit', 'credit.customer_id', '=', 'customer.id')
            ->whereRaw("({$unpaid}) > 0");

        return $this->columns($query, 'customer.id', 'customer.customer_number', 'NULL',
            'Unused credit while charges are unpaid.', "'No unused credit, or no unpaid charges'",
            "CONCAT('Credit ', credit.credit, '; unpaid ', ({$unpaid}))");
    }
}
