<?php

namespace App\Queries;

use App\Models\Connection;
use App\Models\Customer;
use App\Services\AccountService;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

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

        // Everything past its due date and not paid: water bills, and opening or debit balances
        // (AccountService::overdueChargesQuery, the same definition as the disconnection list).
        $overdue = $this->accounts->overdueChargesQuery(BusinessDate::today()->toDateString(), false, [$customer->id])->first();

        $connections = $customer->connections()
            ->withExists(['meterInstallations as has_meter' => fn ($query) => $query->whereNull('removed_at')])
            ->with(['serviceFee' => fn ($query) => $query->withSum('allocations', 'amount')])
            ->orderBy('connection_number')
            ->get();

        $feeConnection = $connections->first(fn (Connection $connection) => $connection->serviceFee !== null && ! $connection->serviceFee->isWaived()
            && Decimal::compare(
                Decimal::add((string) $connection->serviceFee->standard_fee, (string) $connection->serviceFee->piping_fee),
                Decimal::normalize((string) ($connection->serviceFee->allocations_sum_amount ?? '0')),
            ) > 0);

        return [
            'balance' => $summary['account_balance'],
            // Capped at the water still owed overall: credit adjustments (an opening credit, a write-off) lower
            // the balance without settling bills, so the bills alone can show more than the customer owes.
            'overdue' => ($overdueAmount = Decimal::normalize((string) ($overdue->overdue ?? '0'))) !== '0.00'
                && Decimal::compare($overdueAmount, $waterArrears = $this->accounts->overdueWaterArrears($customer)) > 0 ? $waterArrears : $overdueAmount,
            'overdueSince' => ($overdue->since ?? null) ? CarbonImmutable::parse($overdue->since, BusinessDate::timezone()) : null,
            'serviceFeeOutstanding' => $summary['service_fee_outstanding'],
            'connections' => $connections,
            'feeConnectionId' => $feeConnection?->id,
        ];
    }
}
