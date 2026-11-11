<?php

namespace App\Queries;

use App\Models\Bill;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Services\AccountService;
use App\Support\Decimal;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/** Everything a printed bill, receipt or statement shows, read in one place. */
final class BillingDocuments
{
    /** Plain-language names for account statement entries, shared by the screen and the printout. */
    public const ENTRY_LABELS = [
        'BILL' => 'Water bill',
        'PAYMENT' => 'Payment',
        'RECONNECTION_FEE' => 'Reconnection fee',
        'SERVICE_FEE' => 'New service fee',
        'OPENING_BALANCE' => 'Opening balance',
        'DEBIT_ADJUSTMENT' => 'Debit adjustment',
        'CREDIT_ADJUSTMENT' => 'Credit adjustment',
    ];

    /** A printed statement runs to this many entries per page. */
    public const STATEMENT_PAGE_SIZE = 500;

    public function __construct(private AccountService $accounts) {}

    /** @return array{bill: Bill, paid: string, outstanding: string, accountBalance: string} */
    public function bill(Bill $bill): array
    {
        $bill->load(['connection.customer', 'meterReading.meterInstallation.meter']);
        $paid = Decimal::normalize((string) $bill->paymentAllocations()->sum('amount'));
        $outstanding = Decimal::subtract((string) $bill->total_charges, $paid);

        return [
            'bill' => $bill,
            'paid' => $paid,
            'outstanding' => Decimal::compare($outstanding, '0') > 0 ? $outstanding : '0.00',
            'accountBalance' => $this->accounts->accountBalance($bill->connection->customer),
        ];
    }

    /**
     * @return array{payment: Payment, lines: array<int, array{label: string, amount: string}>, unallocated: string, accountBalance: string}
     */
    public function receipt(Payment $payment): array
    {
        $payment->load(['customer', 'connection', 'recordedBy:id,name']);
        $allocations = $payment->allocations()
            ->with(['bill:id,bill_number,billing_period', 'reconnectionRequest:id,request_number', 'accountAdjustment:id,type,reference', 'serviceFee:id'])
            ->where('amount', '>', 0)->orderBy('id')->get();

        $lines = $allocations->map(fn (PaymentAllocation $allocation): array => [
            'label' => match (true) {
                $allocation->bill !== null => 'Water bill '.$allocation->bill->bill_number.' ('.$allocation->bill->billing_period->format('M Y').')',
                $allocation->reconnectionRequest !== null => 'Reconnection fee '.$allocation->reconnectionRequest->request_number,
                $allocation->serviceFee !== null => 'New service fee SF-'.$allocation->serviceFee->id,
                default => str_replace('_', ' ', ucfirst(strtolower((string) $allocation->accountAdjustment?->type))).' '.$allocation->accountAdjustment->reference,
            },
            'amount' => Decimal::normalize((string) $allocation->amount),
        ])->values()->all();

        $allocated = array_reduce($lines, fn (string $sum, array $line): string => Decimal::add($sum, $line['amount']), '0.00');

        return [
            'payment' => $payment,
            'lines' => $lines,
            'unallocated' => Decimal::subtract((string) $payment->amount, $allocated),
            'accountBalance' => $this->accounts->accountBalance($payment->customer),
        ];
    }

    /** @return array{customer: Customer, ledger: LengthAwarePaginator<int, array{date: string, type: string, reference: string, connection: string|null, debit: string, credit: string, balance: string}>, accountBalance: string} */
    public function statement(Customer $customer): array
    {
        return [
            'customer' => $customer,
            'ledger' => $this->accounts->paginatedLedger($customer, self::STATEMENT_PAGE_SIZE, 'page'),
            'accountBalance' => $this->accounts->accountBalance($customer),
        ];
    }
}
