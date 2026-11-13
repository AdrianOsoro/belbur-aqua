<?php

namespace App\Queries;

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Services\AccountService;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the top of a customer's page shows: where the account stands, what needs attention and
 * which actions apply to which connection. Read-only.
 */
final class CustomerSnapshot
{
    public function __construct(private AccountService $accounts) {}

    /**
     * @return array{
     *     balance: string,
     *     overdue: string,
     *     overdueSince: CarbonImmutable|null,
     *     serviceFeeOutstanding: string,
     *     connections: Collection<int, Connection>,
     *     feeConnectionId: int|null
     * }
     */
    public function for(Customer $customer): array
    {
        $summary = $this->accounts->summary($customer);

        // Water bills past their due date and still not fully paid.
        $overdue = DB::query()->fromSub(
            DB::table('bills')
                ->join('connections', 'connections.id', '=', 'bills.connection_id')
                ->leftJoin('payment_allocations', 'payment_allocations.bill_id', '=', 'bills.id')
                ->where('connections.customer_id', $customer->id)
                ->whereIn('bills.status', Bill::OPEN_STATUSES)
                ->where('bills.due_date', '<', BusinessDate::today()->toDateString())
                ->groupBy('bills.id', 'bills.total_charges', 'bills.due_date')
                ->havingRaw('bills.total_charges > COALESCE(SUM(payment_allocations.amount), 0)')
                ->selectRaw('bills.due_date, bills.total_charges - COALESCE(SUM(payment_allocations.amount), 0) AS outstanding'),
            'overdue_bills',
        )->selectRaw('COALESCE(SUM(outstanding), 0) AS amount, MIN(due_date) AS since')->first();

        $connections = $customer->connections()
            ->withExists(['meterInstallations as has_meter' => fn ($query) => $query->whereNull('removed_at')])
            ->with(['serviceFee' => fn ($query) => $query->withSum('allocations', 'amount')])
            ->orderBy('connection_number')
            ->get();

        $feeConnection = $connections->first(fn (Connection $connection) => $connection->serviceFee !== null
            && Decimal::compare(
                Decimal::add((string) $connection->serviceFee->standard_fee, (string) $connection->serviceFee->piping_fee),
                Decimal::normalize((string) ($connection->serviceFee->allocations_sum_amount ?? '0')),
            ) > 0);

        return [
            'balance' => $summary['account_balance'],
            // Capped at the water still owed overall: credit adjustments (an opening credit, a write-off) lower
            // the balance without settling bills, so the bills alone can show more than the customer owes.
            'overdue' => ($overdueAmount = Decimal::normalize((string) ($overdue->amount ?? '0'))) !== '0.00'
                && Decimal::compare($overdueAmount, $waterArrears = $this->accounts->waterArrears($customer)) > 0 ? $waterArrears : $overdueAmount,
            'overdueSince' => ($overdue->since ?? null) ? CarbonImmutable::parse($overdue->since, BusinessDate::timezone()) : null,
            'serviceFeeOutstanding' => $summary['service_fee_outstanding'],
            'connections' => $connections,
            'feeConnectionId' => $feeConnection?->id,
        ];
    }
}
