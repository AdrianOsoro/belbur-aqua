<?php

namespace App\Services;

use App\Enums\AdjustmentType;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\Payment;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AccountService
{
    /**
     * @param  numeric-string  $value
     * @return numeric-string
     */
    protected function nonNegative(string $value): string
    {
        return Decimal::compare($value, '0.00') < 0 ? '0.00' : $value;
    }

    /**
     * Produce the complete account summary.
     *
     * @return array{total_billed: string, total_payments_received: string, total_allocated: string, unallocated_credit: string, total_outstanding: string, service_fee_outstanding: string, account_balance: string}
     */
    public function summary(Customer $customer): array
    {
        $totals = $this->accountTotals($customer);

        return [
            'total_billed' => Decimal::normalize((string) $totals->total_billed),
            'total_payments_received' => Decimal::normalize((string) $totals->total_payments_received),
            'total_allocated' => Decimal::normalize((string) $totals->total_allocated),
            'unallocated_credit' => $this->nonNegative(Decimal::subtract((string) $totals->total_payments_received, (string) $totals->total_allocated)),
            'total_outstanding' => Decimal::normalize((string) $totals->total_outstanding),
            'service_fee_outstanding' => Decimal::normalize((string) $totals->service_fee_outstanding),
            'account_balance' => Decimal::normalize((string) $totals->account_balance),
        ];
    }

    /** @return object{total_billed: numeric-string, total_outstanding: numeric-string, total_payments_received: numeric-string, total_allocated: numeric-string, reconnection_outstanding: numeric-string, service_fee_outstanding: numeric-string, account_balance: numeric-string} */
    private function accountTotals(Customer $customer): object
    {
        // Collapse allocations to one row per bill before summing charges. Outstanding
        // is clamped per bill, not after summing the customer's over/underpayments.
        $billBalances = DB::table('bills')
            ->join('connections', 'connections.id', '=', 'bills.connection_id')
            ->leftJoin('payment_allocations', 'payment_allocations.bill_id', '=', 'bills.id')
            ->where('connections.customer_id', $customer->id)
            ->groupBy('bills.id', 'bills.total_charges')
            ->selectRaw('bills.total_charges, GREATEST(bills.total_charges - COALESCE(SUM(payment_allocations.amount), 0), 0) AS outstanding');

        $billTotals = DB::query()->fromSub($billBalances, 'bill_balances')
            ->selectRaw('COALESCE(SUM(total_charges), 0) AS total_billed, COALESCE(SUM(outstanding), 0) AS total_outstanding');
        $paymentTotals = DB::table('payments')
            ->where('customer_id', $customer->id)->whereNull('reversed_at')
            ->selectRaw('COALESCE(SUM(amount), 0) AS total_payments_received');
        $allocationTotals = DB::table('payment_allocations')
            ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->where('payments.customer_id', $customer->id)->whereNull('payments.reversed_at')
            ->selectRaw('COALESCE(SUM(payment_allocations.amount), 0) AS total_allocated');
        $feeTotals = DB::query()->fromSub($this->reconnectionBalances($customer), 'fee_balances')
            ->selectRaw('COALESCE(SUM(outstanding), 0) AS reconnection_outstanding');
        $serviceFeeTotals = DB::query()->fromSub($this->serviceFeeBalances([$customer->id]), 'service_fee_balances')
            ->selectRaw('COALESCE(SUM(CASE WHEN waived THEN 0 ELSE GREATEST(charged - paid, 0) END), 0) AS service_fee_outstanding');
        // The balance comes from balanceQuery() inside this same statement: one definition, one snapshot.
        $balanceTotals = DB::query()->fromSub($this->balanceQuery([$customer->id]), 'customer_balance')
            ->selectRaw('COALESCE(SUM(balance), 0) AS account_balance');

        // Each aggregate returns exactly one row, including for an empty account.
        // One statement gives every total the same MVCC snapshot at READ COMMITTED.
        /** @var object{total_billed: numeric-string, total_outstanding: numeric-string, total_payments_received: numeric-string, total_allocated: numeric-string, reconnection_outstanding: numeric-string, service_fee_outstanding: numeric-string, account_balance: numeric-string} $totals */
        $totals = DB::query()->fromSub($billTotals, 'bill_totals')
            ->crossJoinSub($paymentTotals, 'payment_totals')
            ->crossJoinSub($allocationTotals, 'allocation_totals')
            ->crossJoinSub($feeTotals, 'fee_totals')
            ->crossJoinSub($serviceFeeTotals, 'service_fee_totals')
            ->crossJoinSub($balanceTotals, 'balance_totals')
            ->select('bill_totals.*', 'payment_totals.*', 'allocation_totals.*', 'fee_totals.*', 'service_fee_totals.*', 'balance_totals.*')
            ->first();

        return $totals;
    }

    /**
     * New-service fees per fee, with the receipts allocated to them; outstanding is CASE WHEN waived THEN 0 ELSE GREATEST(charged - paid, 0) END.
     *
     * @param  array<int, int>|null  $customerIds
     */
    private function serviceFeeBalances(?array $customerIds = null): Builder
    {
        $paid = DB::table('payment_allocations')->selectRaw('COALESCE(SUM(amount), 0)')->whereColumn('service_fee_id', 'service_fees.id');
        $query = DB::table('service_fees')->join('connections', 'connections.id', '=', 'service_fees.connection_id')
            ->selectRaw('connections.customer_id, service_fees.standard_fee + service_fees.piping_fee AS charged')
            ->selectSub($paid, 'paid')
            // Waived (a linked credit settles it): nothing outstanding. Counted as owed, it hid that much overdue water
            // from collections, and staff were shown a fee debt that did not exist.
            ->selectRaw('EXISTS (SELECT 1 FROM account_adjustments w WHERE w.waives_service_fee_id = service_fees.id) AS waived');

        return $customerIds === null ? $query : $query->whereIntegerInRaw('connections.customer_id', $customerIds);
    }

    private function reconnectionBalances(Customer $customer): Builder
    {
        return DB::table('reconnection_requests')
            ->leftJoin('payment_allocations', 'payment_allocations.reconnection_request_id', '=', 'reconnection_requests.id')
            ->where('reconnection_requests.customer_id', $customer->id)
            ->groupBy('reconnection_requests.id', 'reconnection_requests.fee_amount')
            ->selectRaw('reconnection_requests.fee_amount, COALESCE(SUM(payment_allocations.amount), 0) AS allocated, GREATEST(reconnection_requests.fee_amount - COALESCE(SUM(payment_allocations.amount), 0), 0) AS outstanding');
    }

    /**
     * What has been charged and paid on the account, by type, in one statement. The parts reconcile:
     * charges - payments - credit adjustments = account balance.
     *
     * @return array{water_bills: string, reconnection_fees: string, service_fees: string, debit_adjustments: string, credit_adjustments: string, payments: string}
     */
    public function chargeBreakdown(Customer $customer): array
    {
        $id = $customer->id;
        $row = DB::query()->selectRaw(<<<'SQL'
            (SELECT COALESCE(SUM(b.total_charges), 0) FROM bills b JOIN connections c ON c.id = b.connection_id WHERE c.customer_id = ?) AS water_bills,
            (SELECT COALESCE(SUM(fee_amount), 0) FROM reconnection_requests WHERE customer_id = ?) AS reconnection_fees,
            (SELECT COALESCE(SUM(f.standard_fee + f.piping_fee), 0) FROM service_fees f JOIN connections c ON c.id = f.connection_id WHERE c.customer_id = ?) AS service_fees,
            (SELECT COALESCE(SUM(amount), 0) FROM account_adjustments WHERE customer_id = ? AND type IN ('OPENING_BALANCE', 'DEBIT_ADJUSTMENT')) AS debit_adjustments,
            (SELECT COALESCE(SUM(amount), 0) FROM account_adjustments WHERE customer_id = ? AND type = 'CREDIT_ADJUSTMENT') AS credit_adjustments,
            (SELECT COALESCE(SUM(amount), 0) FROM payments WHERE customer_id = ? AND reversed_at IS NULL) AS payments
            SQL, [$id, $id, $id, $id, $id, $id])->first();

        $total = fn (string $key): string => Decimal::normalize((string) $row->{$key});

        return [
            'water_bills' => $total('water_bills'),
            'reconnection_fees' => $total('reconnection_fees'),
            'service_fees' => $total('service_fees'),
            'debit_adjustments' => $total('debit_adjustments'),
            'credit_adjustments' => $total('credit_adjustments'),
            'payments' => $total('payments'),
        ];
    }

    /** @return array{charged: numeric-string, paid: numeric-string, outstanding: numeric-string} */
    public function reconnectionTotals(Customer $customer): array
    {
        /** @var object{charged: numeric-string, paid: numeric-string, outstanding: numeric-string} $totals */
        $totals = DB::query()->fromSub($this->reconnectionBalances($customer), 'fee_balances')
            ->selectRaw('COALESCE(SUM(fee_amount), 0) AS charged, COALESCE(SUM(allocated), 0) AS paid, COALESCE(SUM(outstanding), 0) AS outstanding')
            ->first();

        return [
            'charged' => Decimal::normalize((string) $totals->charged),
            'paid' => Decimal::normalize((string) $totals->paid),
            'outstanding' => Decimal::normalize((string) $totals->outstanding),
        ];
    }

    /** Net debt excluding outstanding reconnection and new-service fees (includes opening balances, adjustments and receipt credit). */
    public function waterArrears(Customer $customer): string
    {
        return $this->waterArrearsFor([$customer->id])->get($customer->id, '0.00');
    }

    /**
     * Water debt that is already due: everything owed for water (bills, opening arrears and other water
     * charges, less credit; see waterArrears()) except bills not yet due. What must be cleared before a
     * reconnection (decided 2026-11-13): a current bill that is not yet due does not block it, while
     * opening arrears from the cutover always do. Credit counts against the oldest debt first.
     */
    /** Unpaid water bills that are not yet due (due today or later). */
    public function notYetDue(Customer $customer): string
    {
        // Bills before their due date and debit adjustments in their first 15 days, the same as overdue water
        // leaves out (a debit dated today made the reconnection fee "outstanding" and blocked approval).
        return Decimal::normalize((string) (DB::query()->fromSub($this->notYetDueCharges([$customer->id]), 'n')->sum('amount')));
    }

    public function overdueWaterArrears(Customer $customer): string
    {
        return $this->overdueWaterArrearsFor([$customer->id])->get($customer->id, '0.00');
    }

    /**
     * overdueWaterArrears() for many customers at once.
     *
     * @param  iterable<int>  $customerIds
     * @return Collection<int, numeric-string>
     */
    public function overdueWaterArrearsFor(iterable $customerIds): Collection
    {
        // The same SQL as the disconnection list and the dashboard: reconnection and the Today list once had
        // their own PHP version of this figure.
        return $this->perCustomer($customerIds, fn (array $ids): Builder => $this->overdueWaterArrearsQuery($ids));
    }

    /**
     * One figure per customer from a (customer_id, arrears) query, 0.00 for customers it has no row for.
     *
     * @param  iterable<int>  $customerIds
     * @param  callable(array<int, int>): Builder  $query
     * @return Collection<int, numeric-string>
     */
    private function perCustomer(iterable $customerIds, callable $query): Collection
    {
        $ids = collect($customerIds)->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return collect();
        }
        $rows = $query($ids->all())->pluck('arrears', 'customer_id');

        return $ids->mapWithKeys(fn (int $id): array => [$id => Decimal::normalize((string) ($rows->get($id) ?? '0'))]);
    }

    /**
     * What is owed but not due yet, per charge (customer_id, amount): bills before their due date and debit
     * adjustments in their first 15 days (one dated today blocked a reconnection as if overdue).
     *
     * @param  array<int, int>|null  $customerIds
     */
    private function notYetDueCharges(?array $customerIds): Builder
    {
        $today = BusinessDate::today()->toDateString();
        $bills = DB::table('bills as b')->join('connections as c', 'c.id', '=', 'b.connection_id')
            ->when($customerIds !== null, fn ($q) => $q->whereIntegerInRaw('c.customer_id', $customerIds))
            ->whereIn('b.status', Bill::OPEN_STATUSES)->where('b.due_date', '>=', $today)
            ->selectRaw('c.customer_id, GREATEST(b.total_charges - COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.bill_id = b.id), 0), 0) AS amount');
        $adjustments = DB::table('account_adjustments as aa')
            ->when($customerIds !== null, fn ($q) => $q->whereIntegerInRaw('aa.customer_id', $customerIds))
            ->where('aa.type', AdjustmentType::DebitAdjustment->value)
            // (Not an undone debit: counted "not yet due" for 15 days, it hid that much overdue water.)
            ->whereRaw(self::notUndoneSql('aa'))
            ->whereRaw('CAST(aa.adjustment_date AS DATE) + '.self::ADJUSTMENT_DUE_DAYS.' >= ?', [$today])
            ->selectRaw('aa.customer_id, GREATEST(aa.amount - COALESCE((SELECT SUM(pa.amount) FROM payment_allocations pa WHERE pa.account_adjustment_id = aa.id), 0), 0) AS amount');

        return $bills->unionAll($adjustments);
    }

    /**
     * SQL: the adjustment aliased $alias has not been undone (AccountSettlementService::undoAdjustment).
     *
     * @param  literal-string  $alias
     * @return literal-string
     */
    public static function notUndoneSql(string $alias): string
    {
        return "NOT EXISTS (SELECT 1 FROM account_adjustments undo WHERE undo.undoes_adjustment_id = {$alias}.id)";
    }

    /** Days after it is dated that a debit adjustment falls due, like a bill (an opening balance is due already). */
    public const ADJUSTMENT_DUE_DAYS = 15;

    /**
     * What each customer owes that is past its due date: unpaid water bills by due date, plus unpaid opening
     * balances (due on their date: arrears from before go-live) and debit adjustments (due 15 days after
     * their date). customer_id, overdue (not yet capped: cap with waterArrearsQuery) and since (the oldest
     * due date). One definition for the disconnection list, the customer page and the dashboard: opening
     * arrears used to count only on aged debt and for reconnection, so a customer owing KES 1,437 since
     * go-live was never warned or listed.
     *
     * @param  string  $cutoff  a date (Y-m-d)
     * @param  bool  $onCutoff  whether something due on the cutoff day counts
     * @param  array<int, int>|null  $customerIds
     */
    public function overdueChargesQuery(string $cutoff, bool $onCutoff = true, ?array $customerIds = null): Builder
    {
        $operator = $onCutoff ? '<=' : '<';
        // Every charge already overdue is ranked (the cutoff is applied after): credit pays the oldest of them
        // all. Ranked only below the cutoff, credit paid the newest and a written-off bill still counted.
        $today = BusinessDate::today()->toDateString();
        $bills = DB::table('bills as b')->join('connections as c', 'c.id', '=', 'b.connection_id')
            ->when($customerIds !== null, fn ($q) => $q->whereIntegerInRaw('c.customer_id', $customerIds))
            ->whereIn('b.status', Bill::OPEN_STATUSES)->where('b.due_date', '<', $today)
            ->selectRaw('c.customer_id, b.due_date AS due, b.total_charges - COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.bill_id = b.id), 0) AS outstanding');
        $adjustmentDue = "CASE WHEN aa.type = 'OPENING_BALANCE' THEN CAST(aa.adjustment_date AS DATE) ELSE CAST(aa.adjustment_date AS DATE) + ".self::ADJUSTMENT_DUE_DAYS.' END';
        $adjustments = DB::table('account_adjustments as aa')
            ->when($customerIds !== null, fn ($q) => $q->whereIntegerInRaw('aa.customer_id', $customerIds))
            ->whereIn('aa.type', [AdjustmentType::OpeningBalance->value, AdjustmentType::DebitAdjustment->value])
            // Not an undone debit (its undo credit already cancels it in the cap): ranked as the newest overdue
            // charge, it took up the cap and left an older bill short, keeping the customer off the list.
            ->whereRaw(self::notUndoneSql('aa'))
            ->whereRaw("{$adjustmentDue} < ?", [$today])
            ->selectRaw("aa.customer_id, {$adjustmentDue} AS due, aa.amount - COALESCE((SELECT SUM(pa.amount) FROM payment_allocations pa WHERE pa.account_adjustment_id = aa.id), 0) AS outstanding");

        // Capped at what the customer really owes in overdue water, and dated by the charges that make up that
        // amount, newest first: credit (a write-off, an opening credit) pays the oldest. A written-off customer
        // used to be listed as "KES 7,496.90 overdue since 16 Sep" a day after their next bill fell due.
        $ranked = DB::query()->fromSub($bills->unionAll($adjustments), 'charges')->where('outstanding', '>', 0)
            ->select('customer_id', 'due', 'outstanding')
            ->selectRaw('COALESCE(SUM(outstanding) OVER (PARTITION BY customer_id ORDER BY due DESC ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING), 0) AS newer');

        // What is really still owed on each charge: the newest overdue charges up to the cap.
        $owed = DB::query()->fromSub($ranked, 'r')
            ->joinSub($this->overdueWaterArrearsQuery($customerIds), 'cap', 'cap.customer_id', '=', 'r.customer_id')
            ->select('r.customer_id', 'r.due')
            ->selectRaw('GREATEST(LEAST(r.outstanding, cap.arrears - r.newer), 0) AS owed');

        return DB::query()->fromSub($owed, 'o')->where('o.owed', '>', 0)->where('o.due', $operator, $cutoff)
            ->groupBy('o.customer_id')
            ->selectRaw('o.customer_id, SUM(o.owed) AS overdue, MIN(o.due) AS since');
    }

    /**
     * Overdue water arrears as SQL (customer_id, arrears): water arrears less bills not yet due, never below
     * zero, the same figure as overdueWaterArrearsFor(). Overdue amounts are capped at this: capped at water
     * arrears alone, a customer whose old bills were written off (or covered by an opening credit) was warned
     * and listed for disconnection the day their next bill, not yet due, was issued.
     *
     * @param  array<int, int>|null  $customerIds
     */
    public function overdueWaterArrearsQuery(?array $customerIds = null): Builder
    {
        $notYetDue = DB::query()->fromSub($this->notYetDueCharges($customerIds), 'n')->groupBy('customer_id')->selectRaw('customer_id, SUM(amount) AS amount');

        return DB::query()->fromSub($this->waterArrearsQuery($customerIds), 'water')
            ->leftJoinSub($notYetDue, 'nyd', 'nyd.customer_id', '=', 'water.customer_id')
            ->selectRaw('water.customer_id, GREATEST(water.arrears - COALESCE(nyd.amount, 0), 0) AS arrears');
    }

    /**
     * waterArrears() as SQL, for collections queries: customer_id and arrears (the account balance less
     * outstanding reconnection and new-service fees, never below zero). Credit adjustments lower the
     * balance without settling bills, so overdue amounts are capped at this.
     *
     * @param  array<int, int>|null  $customerIds
     */
    public function waterArrearsQuery(?array $customerIds = null): Builder
    {
        $reconnectionFees = DB::table('reconnection_requests as rr')
            ->when($customerIds !== null, fn ($q) => $q->whereIntegerInRaw('rr.customer_id', $customerIds))
            ->selectRaw('rr.customer_id, GREATEST(rr.fee_amount - COALESCE((SELECT SUM(pa.amount) FROM payment_allocations pa WHERE pa.reconnection_request_id = rr.id), 0), 0) AS outstanding');
        $serviceFees = DB::query()->fromSub($this->serviceFeeBalances($customerIds), 'sf')
            ->selectRaw('customer_id, CASE WHEN waived THEN 0 ELSE GREATEST(charged - paid, 0) END AS outstanding');
        $fees = DB::query()->fromSub($reconnectionFees->unionAll($serviceFees), 'fee_rows')
            ->groupBy('customer_id')->selectRaw('customer_id, SUM(outstanding) AS outstanding');

        return DB::query()->fromSub($this->balanceQuery($customerIds), 'balances')
            ->leftJoinSub($fees, 'fees', 'fees.customer_id', '=', 'balances.customer_id')
            ->selectRaw('balances.customer_id, GREATEST(balances.balance - COALESCE(fees.outstanding, 0), 0) AS arrears');
    }

    /**
     * waterArrears() for many customers at once (the reconnection list): the account balance less
     * outstanding reconnection and new-service fees, never below zero. Same definition, one query each.
     *
     * @param  iterable<int>  $customerIds
     * @return Collection<int, numeric-string>
     */
    public function waterArrearsFor(iterable $customerIds): Collection
    {
        return $this->perCustomer($customerIds, fn (array $ids): Builder => $this->waterArrearsQuery($ids));
    }

    /**
     * Current overall customer account balance.
     *
     * Positive = customer owes Belbur.
     * Negative = customer has credit.
     */
    public function accountBalance(
        Customer $customer
    ): string {
        return $this->accountBalances([$customer->id])->get($customer->id, '0.00');
    }

    /**
     * Current account balances keyed by customer ID, using one snapshot per batch.
     *
     * @param  iterable<int>  $customerIds
     * @return Collection<int, numeric-string>
     */
    public function accountBalances(iterable $customerIds): Collection
    {
        $ids = collect($customerIds)->unique()->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        $balances = $this->balanceQuery($ids->all())->pluck('balance', 'customer_id');

        return $ids->mapWithKeys(fn ($id) => [$id => Decimal::normalize((string) $balances->get($id, '0.00'))]);
    }

    /** @return LengthAwarePaginator<int, Bill> */
    public function paginatedBills(
        Customer $customer,
        int $perPage = 25,
        string $pageName = 'billsPage'
    ): LengthAwarePaginator {
        return Bill::query()
            ->whereHas(
                'connection',
                fn ($query) => $query->where(
                    'customer_id',
                    $customer->id
                )
            )
            ->with(['connection:id,connection_number', 'meterReading:id,is_estimated,estimate_basis'])
            ->withSum('paymentAllocations as allocated_amount', 'amount')
            ->orderByDesc('billing_period')
            ->orderByDesc('id')
            ->paginate(
                perPage: $perPage,
                pageName: $pageName
            );
    }

    /** @return LengthAwarePaginator<int, Payment> */
    public function paginatedPayments(
        Customer $customer,
        int $perPage = 25,
        string $pageName = 'paymentsPage'
    ): LengthAwarePaginator {
        return Payment::query()
            ->where('customer_id', $customer->id)
            ->with(['connection:id,connection_number', 'reversedBy:id,name', 'transferredTo.customer:id,customer_number,name', 'transferredFrom.customer:id,customer_number,name'])
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->paginate(
                perPage: $perPage,
                pageName: $pageName
            );
    }

    /**
     * Every ledger entry with its running balance, oldest first: the printed statement, which must never stop at
     * a page break. The same running-balance SQL as the screen, read once without LIMIT (it was a count, then one
     * page sized to that count plus 100, which scanned the ledger three times and could still stop short).
     *
     * @return Collection<int, array{date: string, type: string, reference: string, connection: string|null, debit: string, credit: string, balance: string, id?: int}>
     */
    public function fullLedger(Customer $customer): Collection
    {
        return $this->runningLedger($this->ledgerQuery($customer))->get()
            ->map(fn ($entry) => $this->ledgerRow($entry, false))->values();
    }

    /** The ledger entries with their running balance, oldest first; the window runs over the whole ledger. */
    private function runningLedger(Builder $query): Builder
    {
        return DB::query()
            ->fromSub($query, 'ledger_entries')
            ->select('*')
            ->selectRaw(
                'SUM(debit - credit) OVER (ORDER BY entry_date, sort_time, entry_order, entry_id ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS balance'
            )
            ->orderBy('entry_date')
            ->orderBy('sort_time')
            ->orderBy('entry_order')
            ->orderBy('entry_id');
    }

    /**
     * One ledger row as the statement shows it (a database row: stdClass, or the shape the paged read declares).
     *
     * @param  \stdClass|object{entry_id: int, entry_date: string, type: string, reference: string, connection: string|null, debit: numeric-string, credit: numeric-string, balance: numeric-string}  $entry
     * @return array{date: string, type: string, reference: string, connection: string|null, debit: string, credit: string, balance: string, id?: int}
     */
    private function ledgerRow(object $entry, bool $withIds): array
    {
        return ($withIds ? ['id' => (int) $entry->entry_id] : []) + [
            'date' => $entry->entry_date,
            'type' => $entry->type,
            'reference' => $entry->reference,
            'connection' => $entry->connection,
            'debit' => Decimal::normalize((string) $entry->debit),
            'credit' => Decimal::normalize((string) $entry->credit),
            'balance' => Decimal::normalize((string) $entry->balance),
        ];
    }

    /** @return LengthAwarePaginator<int, array{date: string, type: string, reference: string, connection: string|null, debit: string, credit: string, balance: string, id?: int}> */
    public function paginatedLedger(
        Customer $customer,
        int $perPage = 50,
        string $pageName = 'statementPage',
        bool $withIds = false,
    ): LengthAwarePaginator {
        $query = $this->ledgerQuery($customer);
        $page = Paginator::resolveCurrentPage($pageName);
        $totals = DB::query()->fromSub(clone $query, 'ledger_count')
            ->selectRaw('COUNT(*) AS total');

        // Keep the lifetime window before LIMIT/OFFSET: moving pagination inside
        // this window would reset later pages to zero without an opening balance.
        $ledgerPage = $this->runningLedger($query)->forPage($page, $perPage);

        // The left join retains the total even for an empty/out-of-range page.
        // Count and running balances must be read by the same SQL statement.
        $snapshot = DB::query()->fromSub($totals, 'ledger_totals')
            ->leftJoinSub($ledgerPage, 'ledger_page', fn (JoinClause $join) => $join->whereRaw('1 = 1'))
            ->select('ledger_page.*', 'ledger_totals.total')
            ->orderBy('ledger_page.entry_date')
            ->orderBy('ledger_page.sort_time')
            ->orderBy('ledger_page.entry_order')
            ->orderBy('ledger_page.entry_id')
            ->get();
        $total = (int) $snapshot->first()?->total;

        /** @var Collection<int, object{entry_id: int, entry_date: string, type: string, reference: string, connection: string|null, debit: numeric-string, credit: numeric-string, balance: numeric-string}> $ledgerRows */
        $ledgerRows = $snapshot->whereNotNull('entry_id')->values();
        $rows = $ledgerRows->map(fn ($entry) => $this->ledgerRow($entry, $withIds));

        return new Paginator(
            $rows,
            $total,
            $perPage,
            $page,
            [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => $pageName,
            ]
        );
    }

    private function ledgerQuery(Customer $customer): Builder
    {
        $bills = DB::table('bills')
            ->join(
                'connections',
                'connections.id',
                '=',
                'bills.connection_id'
            )
            ->where('connections.customer_id', $customer->id)
            // Dated the (Nairobi) day it was issued, like every other line: dated the 1st of its billing month, a
            // September bill issued on 2 October sat before September's payments and the running balance looked
            // overdue all month.
            ->selectRaw(
                "bills.id AS entry_id, COALESCE(CAST((bills.created_at AT TIME ZONE 'UTC') AT TIME ZONE ? AS DATE), bills.billing_period) AS entry_date, bills.created_at AS sort_time, 1 AS entry_order, 'BILL' AS type, bills.bill_number AS reference, connections.connection_number AS connection, bills.total_charges AS debit, CAST(0 AS DECIMAL(12, 2)) AS credit",
                [BusinessDate::timezone()],
            );

        // created_at stores UTC wall-clock timestamps without a timezone. Use
        // that same type for paid_at so UNION cannot reinterpret them using the
        // PostgreSQL session timezone, including payment dates near midnight.
        $payments = DB::table('payments')
            ->leftJoin(
                'connections',
                'connections.id',
                '=',
                'payments.connection_id'
            )
            ->where('payments.customer_id', $customer->id)
            ->selectRaw(
                // The statement date is the business (Nairobi) day, like cash-up and receipts: a payment at 01:30
                // on 1 Nov showed as 31 Oct. Ordering still uses the UTC instant.
                "payments.id AS entry_id, CAST(payments.paid_at AT TIME ZONE ? AS DATE) AS entry_date, payments.paid_at AT TIME ZONE 'UTC' AS sort_time, 2 AS entry_order, 'PAYMENT' AS type, COALESCE(payments.transaction_reference, payments.payment_number) || COALESCE(' · M-Pesa time ' || substring(payments.notes from 'M-Pesa time ([^:]+:[0-9]{2}): [A-Za-z]+ [0-9]{4} was closed'), '') AS reference, connections.connection_number AS connection, CAST(0 AS DECIMAL(12, 2)) AS debit, payments.amount AS credit",
                [BusinessDate::timezone()],
            );

        $adjustments = DB::table('account_adjustments')
            ->leftJoin(
                'connections',
                'connections.id',
                '=',
                'account_adjustments.connection_id'
            )
            ->where(
                'account_adjustments.customer_id',
                $customer->id
            )
            ->selectRaw(
                "account_adjustments.id AS entry_id, account_adjustments.adjustment_date AS entry_date, account_adjustments.created_at AS sort_time, 3 AS entry_order, COALESCE(account_adjustments.category, account_adjustments.type) AS type, COALESCE(account_adjustments.reference, CONCAT('ADJ-', account_adjustments.id)) AS reference, connections.connection_number AS connection, CASE WHEN account_adjustments.type = 'CREDIT_ADJUSTMENT' THEN CAST(0 AS DECIMAL(12, 2)) ELSE account_adjustments.amount END AS debit, CASE WHEN account_adjustments.type = 'CREDIT_ADJUSTMENT' THEN account_adjustments.amount ELSE CAST(0 AS DECIMAL(12, 2)) END AS credit"
            );

        $fees = DB::table('reconnection_requests')
            ->leftJoin('connections', 'connections.id', '=', 'reconnection_requests.connection_id')
            ->where('reconnection_requests.customer_id', $customer->id)
            ->selectRaw(
                "reconnection_requests.id AS entry_id, reconnection_requests.assessed_at AS entry_date, reconnection_requests.created_at AS sort_time, 4 AS entry_order, 'RECONNECTION_FEE' AS type, reconnection_requests.request_number AS reference, connections.connection_number AS connection, reconnection_requests.fee_amount AS debit, CAST(0 AS DECIMAL(12, 2)) AS credit"
            );

        // service_fees.created_at is timestamptz; convert to the same UTC wall time as created_at elsewhere.
        $serviceFees = DB::table('service_fees')
            ->join('connections', 'connections.id', '=', 'service_fees.connection_id')
            ->where('connections.customer_id', $customer->id)
            ->selectRaw(
                "service_fees.id AS entry_id, service_fees.assessed_at AS entry_date, service_fees.created_at AT TIME ZONE 'UTC' AS sort_time, 5 AS entry_order, 'SERVICE_FEE' AS type, CONCAT('SF-', service_fees.id) AS reference, connections.connection_number AS connection, service_fees.standard_fee + service_fees.piping_fee AS debit, CAST(0 AS DECIMAL(12, 2)) AS credit"
            );

        // A reversal is a debit on the day it was made, so earlier statements stay as they were printed.
        $reversals = DB::table('payments')
            ->leftJoin('connections', 'connections.id', '=', 'payments.connection_id')
            ->where('payments.customer_id', $customer->id)
            ->whereNotNull('payments.reversed_at')
            ->selectRaw(
                // The statement date is the business (Nairobi) day, like cash-up and receipts: a payment at 01:30
                // on 1 Nov showed as 31 Oct. Ordering still uses the UTC instant.
                "payments.id AS entry_id, CAST(payments.reversed_at AT TIME ZONE ? AS DATE) AS entry_date, payments.reversed_at AT TIME ZONE 'UTC' AS sort_time, 6 AS entry_order, CASE WHEN payments.transferred_to_payment_id IS NULL THEN 'PAYMENT_REVERSAL' ELSE 'PAYMENT_TRANSFER' END AS type, COALESCE(payments.transaction_reference, payments.payment_number) AS reference, connections.connection_number AS connection, payments.amount AS debit, CAST(0 AS DECIMAL(12, 2)) AS credit",
                [BusinessDate::timezone()],
            );

        return $bills
            ->unionAll($payments)
            ->unionAll($reversals)
            ->unionAll($adjustments)
            ->unionAll($fees)
            ->unionAll($serviceFees);
    }

    /**
     * The single definition of account balance: bills + reconnection fees + opening/debit
     * adjustments + new-service fees - payments - credit adjustments,
     * one row (customer_id, balance) per customer with any financial history.
     * Positive = customer owes Belbur.
     *
     * @param  array<int, int>|null  $customerIds  null for every customer
     */
    public function balanceQuery(?array $customerIds = null): Builder
    {
        $scope = fn (Builder $query, string $column): Builder => $customerIds === null ? $query : $query->whereIntegerInRaw($column, $customerIds);

        // UNION ALL keeps the independent financial sources from multiplying each
        // other, and SQL NUMERIC arithmetic keeps cents exact without PHP floats.
        $billed = $scope(DB::table('bills')->join('connections', 'connections.id', '=', 'bills.connection_id'), 'connections.customer_id')
            ->selectRaw('connections.customer_id, SUM(bills.total_charges) AS amount')
            ->groupBy('connections.customer_id');
        // A reversed payment shows on the statement as received and then reversed: net nothing.
        $payments = $scope(DB::table('payments'), 'customer_id')->whereNull('reversed_at')
            ->selectRaw('customer_id, -SUM(amount) AS amount')
            ->groupBy('customer_id');
        $adjustments = $scope(DB::table('account_adjustments'), 'customer_id')
            ->whereIn('type', [AdjustmentType::OpeningBalance->value, AdjustmentType::DebitAdjustment->value, AdjustmentType::CreditAdjustment->value])
            ->selectRaw("customer_id, SUM(CASE WHEN type = 'CREDIT_ADJUSTMENT' THEN -amount ELSE amount END) AS amount")
            ->groupBy('customer_id');
        $reconnections = $scope(DB::table('reconnection_requests'), 'customer_id')
            ->selectRaw('customer_id, SUM(fee_amount) AS amount')
            ->groupBy('customer_id');
        // Fee receipts are ordinary payments, already subtracted in the payments branch.
        $serviceFees = DB::query()->fromSub($this->serviceFeeBalances($customerIds), 'service_fee_balances')
            ->selectRaw('customer_id, SUM(charged) AS amount')
            ->groupBy('customer_id');

        return DB::query()
            ->fromSub($billed->unionAll($payments)->unionAll($adjustments)->unionAll($reconnections)->unionAll($serviceFees), 'account_amounts')
            ->selectRaw('customer_id, SUM(amount) AS balance')
            ->groupBy('customer_id');
    }
}
