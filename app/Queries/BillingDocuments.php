<?php

namespace App\Queries;

use App\Models\Bill;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Services\AccountService;
use App\Services\WalkingRouteService;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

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
        // The billing engine, part 3: a bill paid in full in time, and the discount taken back after a reversal.
        'EARLY_DISCOUNT' => 'Early payment discount',
        'EARLY_DISCOUNT_BACK' => 'Early payment discount taken back',
    ];

    public function __construct(private AccountService $accounts) {}

    /**
     * An entry as customers read it on printed statements and receipts. The imported balance is "Balance
     * brought forward" with no reference: its CUTOVER-<old customer number> reference is the system's own,
     * and still showed the CUS- number customers no longer use.
     */
    public static function customerLabel(string $type): string
    {
        return $type === 'OPENING_BALANCE' ? 'Balance brought forward' : (self::ENTRY_LABELS[$type] ?? $type);
    }

    /** Ledger entries the system writes itself, reference included; every other type is an account adjustment. */
    private const SYSTEM_ENTRY_TYPES = ['BILL', 'PAYMENT', 'PAYMENT_REVERSAL', 'PAYMENT_TRANSFER', 'RECONNECTION_FEE', 'SERVICE_FEE'];

    /**
     * An entry as the customer's own statement link shows it (page and PDF), which anyone the link reaches can read:
     * only a fixed label, never text staff typed. An adjustment of a kind without a label here is "Account adjustment".
     */
    public static function publicLabel(string $type): string
    {
        return isset(self::ENTRY_LABELS[$type]) ? self::customerLabel($type) : 'Account adjustment';
    }

    /**
     * The reference the statement link shows: none for an account adjustment, whose reference staff type (it may
     * hold a note or a name); the system's own for everything else, as on printed statements.
     */
    public static function publicReference(string $type, ?string $reference): ?string
    {
        return in_array($type, self::SYSTEM_ENTRY_TYPES, true) ? self::customerReference($reference) : null;
    }

    /** The reference printed for customers: none for one the system made at cutover. */
    public static function customerReference(?string $reference): ?string
    {
        return $reference === null || str_starts_with($reference, 'CUTOVER-') ? null : $reference;
    }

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
     * the walk inside each zone. Payments and balances are read in batches, not per bill.
     *
     * @return array<int, array{bill: Bill, paid: string, outstanding: string, accountBalance: string}>
     */
    public function billsForMonth(CarbonInterface $month, ?string $zone = null, ?int $part = null): array
    {
        $bills = $this->monthQuery($month, $zone)
            ->leftJoin('zones', 'zones.name', '=', 'connections.zone')
            ->join('customers', 'customers.id', '=', 'connections.customer_id')
            // Delivered on the meter agent's walk (WalkingRouteService), not by the random connection number.
            ->orderByRaw('zones.sort_order NULLS LAST')->orderBy('connections.zone')
            ->tap(fn ($query) => WalkingRouteService::walkingOrder($query->getQuery()))->orderBy('bills.id')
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
     * The same bills one at a time, read printPart() at a time: a whole month held at once ran out of memory. The
     * caller keeps only what it prints.
     *
     * @return \Generator<int, array{bill: Bill, paid: string, outstanding: string, accountBalance: string}>
     */
    public function eachBillForMonth(CarbonInterface $month, ?string $zone = null): \Generator
    {
        for ($part = 1; ($bills = $this->billsForMonth($month, $zone, $part)) !== []; $part++) {
            foreach ($bills as $document) {
                yield $document;
            }
        }
    }

    /**
     * The customers billed in a month (optionally one zone), each once, in the order their bills are delivered
     * (as billsForMonth): for their statements to go out with the bills.
     *
     * @return list<int>
     */
    public function customersForMonth(CarbonInterface $month, ?string $zone = null): array
    {
        $ids = $this->monthQuery($month, $zone)
            ->leftJoin('zones', 'zones.name', '=', 'connections.zone')
            ->join('customers', 'customers.id', '=', 'connections.customer_id')
            ->orderByRaw('zones.sort_order NULLS LAST')->orderBy('connections.zone')
            ->tap(fn ($query) => WalkingRouteService::walkingOrder($query->getQuery()))->orderBy('bills.id')
            ->pluck('connections.customer_id');
        $order = [];
        foreach ($ids as $id) {
            $order[(int) $id] = true;
        }

        return array_keys($order);
    }

    /**
     * @return array{payment: Payment, lines: array<int, array{label: string, amount: string}>, unallocated: string, accountBalance: string}
     */
    public function receipt(Payment $payment): array
    {
        $payment->load(['customer', 'connection', 'recordedBy:id,name', 'transferredTo.customer:id,customer_number']);
        $allocations = $payment->allocations()
            ->with(['bill:id,bill_number,billing_period', 'reconnectionRequest:id,request_number', 'accountAdjustment:id,type,reference,category,refund_method,adjustment_date', 'serviceFee:id'])
            ->where('amount', '>', 0)->orderBy('id')->get();

        $lines = $allocations->map(fn (PaymentAllocation $allocation): array => [
            'label' => match (true) {
                $allocation->bill !== null => 'Water bill '.$allocation->bill->bill_number.' ('.$allocation->bill->billing_period->format('M Y').')',
                $allocation->reconnectionRequest !== null => 'Reconnection fee '.$allocation->reconnectionRequest->request_number,
                $allocation->serviceFee !== null => 'New service fee SF-'.$allocation->serviceFee->id,
                // A refund paid out is "Credit refunded (cash)", not an internal "Debit adjustment Cash".
                default => $allocation->accountAdjustment?->category === 'REFUND'
                    ? 'Credit refunded ('.strtolower((string) ($allocation->accountAdjustment->refund_method ?? 'cash')).')'
                    : trim(self::customerLabel((string) $allocation->accountAdjustment?->type)
                        .' ('.CarbonImmutable::parse((string) $allocation->accountAdjustment?->adjustment_date)->format('j M Y').') '
                        .self::customerReference($allocation->accountAdjustment?->reference)),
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

    /** @return array{customer: Customer, ledger: Collection<int, array{date: string, type: string, reference: string, connection: string|null, debit: string, credit: string, balance: string, id?: int}>, accountBalance: string} */
    public function statement(Customer $customer): array
    {
        return [
            'customer' => $customer,
            // The whole ledger: a printed statement that stopped at a page break looked complete.
            'ledger' => $this->accounts->fullLedger($customer),
            'accountBalance' => $this->accounts->accountBalance($customer),
        ];
    }
}
