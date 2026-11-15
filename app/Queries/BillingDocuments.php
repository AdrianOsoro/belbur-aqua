<?php

namespace App\Queries;

use App\Models\Bill;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Services\AccountService;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/** Everything a printed bill, receipt or statement shows, read in one place. */
final class BillingDocuments
{
    /** Plain-language names for account statement entries, shared by the screen and the printout. */
    public const ENTRY_LABELS = [
        'BILL' => 'Water bill',
        'PAYMENT' => 'Payment',
        'PAYMENT_REVERSAL' => 'Payment reversed',
        'PAYMENT_TRANSFER' => 'Payment moved to another account',
        'RECONNECTION_FEE' => 'Reconnection fee',
        'SERVICE_FEE' => 'New service fee',
        'OPENING_BALANCE' => 'Opening balance',
        'DEBIT_ADJUSTMENT' => 'Debit adjustment',
        'CREDIT_ADJUSTMENT' => 'Credit adjustment',
        'REFUND' => 'Credit refunded',
        'WRITE_OFF' => 'Debt written off',
    ];

    /** A printed statement runs to this many entries per page. */
    public const STATEMENT_PAGE_SIZE = 500;

    public function __construct(private AccountService $accounts) {}

    /**
     * What a bill still asks for, never more than the customer owes: credit on the account (an opening credit,
     * a write-off) does not settle bills, so a bill once printed "Amount due KES 762.09" above "Account balance:
     * KES 298.79 in credit".
     *
     * @return array{outstanding: string, creditCovers: string, accountBalance: string}
     */
    private static function due(string $outstanding, string $balance): array
    {
        $outstanding = Decimal::compare($outstanding, '0') > 0 ? $outstanding : '0.00';
        $owed = Decimal::compare($balance, '0') > 0 ? $balance : '0.00';
        $due = Decimal::compare($outstanding, $owed) > 0 ? $owed : $outstanding;

        return ['outstanding' => $due, 'creditCovers' => Decimal::subtract($outstanding, $due), 'accountBalance' => $balance];
    }

    /** @return array{bill: Bill, paid: string, outstanding: string, creditCovers: string, accountBalance: string} */
    public function bill(Bill $bill): array
    {
        $bill->load(['connection.customer', 'meterReading.meterInstallation.meter']);
        $paid = Decimal::normalize((string) $bill->paymentAllocations()->sum('amount'));
        $outstanding = Decimal::subtract((string) $bill->total_charges, $paid);

        return ['bill' => $bill, 'paid' => $paid] + self::due($outstanding, $this->accounts->accountBalance($bill->connection->customer));
    }

    /** Bills per printed part of a month (billing.print_part, 150). */
    public static function printPart(): int
    {
        return max(1, (int) config('billing.print_part', 150));
    }

    /** How many bills a month (optionally one zone) has, for dividing its printing into parts. */
    public function countForMonth(CarbonInterface $month, ?string $zone = null): int
    {
        return $this->monthQuery($month, $zone)->count();
    }

    /** @return Builder<Bill> */
    private function monthQuery(CarbonInterface $month, ?string $zone): Builder
    {
        return Bill::query()
            ->join('connections', 'connections.id', '=', 'bills.connection_id')
            ->whereDate('bills.billing_period', $month->copy()->startOfMonth()->toDateString())
            ->when($zone !== null, fn ($query) => $query->where('connections.zone', $zone));
    }

    /**
     * Every bill of a month (optionally one zone), ready to print, ordered for delivery by zone then
     * connection. Payments and balances are read in batches, not per bill.
     *
     * @return array<int, array{bill: Bill, paid: string, outstanding: string, accountBalance: string}>
     */
    public function billsForMonth(CarbonInterface $month, ?string $zone = null, ?int $part = null): array
    {
        $bills = $this->monthQuery($month, $zone)
            ->leftJoin('zones', 'zones.name', '=', 'connections.zone')
            ->orderByRaw('zones.sort_order NULLS LAST')->orderBy('connections.zone')->orderBy('connections.connection_number')->orderBy('bills.id')
            // One part of printPart() bills (review item 8): a whole month in one document grew without bound.
            ->when($part !== null, fn ($query) => $query->offset(($part - 1) * self::printPart())->limit(self::printPart()))
            ->select('bills.*')
            ->with(['connection.customer', 'meterReading.meterInstallation.meter'])
            ->withSum('paymentAllocations', 'amount')
            ->get();
        $balances = $this->accounts->accountBalances($bills->map(fn (Bill $bill) => $bill->connection->customer_id));

        return $bills->map(function (Bill $bill) use ($balances): array {
            $paid = Decimal::normalize((string) ($bill->payment_allocations_sum_amount ?? '0'));
            $outstanding = Decimal::subtract((string) $bill->total_charges, $paid);

            return ['bill' => $bill, 'paid' => $paid] + self::due($outstanding, (string) $balances->get($bill->connection->customer_id, '0.00'));
        })->values()->all();
    }

    /**
     * @return array{payment: Payment, lines: array<int, array{label: string, amount: string}>, unallocated: string, accountBalance: string}
     */
    public function receipt(Payment $payment): array
    {
        $payment->load(['customer', 'connection', 'recordedBy:id,name', 'transferredTo.customer:id,customer_number']);
        $allocations = $payment->allocations()
            ->with(['bill:id,bill_number,billing_period', 'reconnectionRequest:id,request_number', 'accountAdjustment:id,type,reference,category,refund_method', 'serviceFee:id'])
            ->where('amount', '>', 0)->orderBy('id')->get();

        $lines = $allocations->map(fn (PaymentAllocation $allocation): array => [
            'label' => match (true) {
                $allocation->bill !== null => 'Water bill '.$allocation->bill->bill_number.' ('.$allocation->bill->billing_period->format('M Y').')',
                $allocation->reconnectionRequest !== null => 'Reconnection fee '.$allocation->reconnectionRequest->request_number,
                $allocation->serviceFee !== null => 'New service fee SF-'.$allocation->serviceFee->id,
                // A refund paid out is "Credit refunded (cash)", not an internal "Debit adjustment Cash".
                default => $allocation->accountAdjustment?->category === 'REFUND'
                    ? 'Credit refunded ('.strtolower((string) ($allocation->accountAdjustment->refund_method ?? 'cash')).')'
                    : str_replace('_', ' ', ucfirst(strtolower((string) $allocation->accountAdjustment?->type))).' '.$allocation->accountAdjustment->reference,
            },
            'amount' => Decimal::normalize((string) $allocation->amount),
        ])->values()->all();

        $allocated = array_reduce($lines, fn (string $sum, array $line): string => Decimal::add($sum, $line['amount']), '0.00');

        return [
            'payment' => $payment,
            'lines' => $lines,
            'unallocated' => $payment->reversed_at !== null ? '0.00' : Decimal::subtract((string) $payment->amount, $allocated),
            'accountBalance' => $this->accounts->accountBalance($payment->customer),
        ];
    }

    /** @return array{customer: Customer, ledger: LengthAwarePaginator<int, array{date: string, type: string, reference: string, connection: string|null, debit: string, credit: string, balance: string, id?: int}>, accountBalance: string} */
    public function statement(Customer $customer): array
    {
        return [
            'customer' => $customer,
            'ledger' => $this->accounts->paginatedLedger($customer, self::STATEMENT_PAGE_SIZE, 'page'),
            'accountBalance' => $this->accounts->accountBalance($customer),
        ];
    }
}
