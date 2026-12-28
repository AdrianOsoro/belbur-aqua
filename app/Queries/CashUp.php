<?php

namespace App\Queries;

use App\Enums\BillStatus;
use App\Models\Payment;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A day's money: what was received, by method and by who recorded it, what was reversed, and how
 * much cash is waiting to be banked. Days are Nairobi calendar days; payments count on the day paid.
 */
final class CashUp
{
    /**
     * The lowest cash on hand at the end of any day from $from to now, every cash movement counted on its
     * Nairobi day (cash received, cash reversals, cash refunds, deposits). A deposit dated $from lowers every
     * later day too, so it must fit under this. Checking only some days missed a refund in between.
     */
    public function lowestCashOnHandFrom(CarbonInterface $from): string
    {
        $tz = BusinessDate::timezone();
        $day = $from->toDateString();
        $movements = DB::table('payments')->whereNull('transferred_from_payment_id')->where('method', 'CASH')
            ->selectRaw('CAST(paid_at AT TIME ZONE ? AS DATE) AS day, amount', [$tz])
            ->unionAll(DB::table('payments')->whereNotNull('reversed_at')->whereNull('transferred_to_payment_id')->where('method', 'CASH')
                ->selectRaw('CAST(reversed_at AT TIME ZONE ? AS DATE) AS day, -amount AS amount', [$tz]))
            ->unionAll(DB::table('account_adjustments')->where('category', 'REFUND')->where('refund_method', 'CASH')
                ->selectRaw('CAST(adjustment_date AS DATE) AS day, -amount AS amount'))
            ->unionAll(DB::table('cash_deposits')->selectRaw('CAST(deposited_on AS DATE) AS day, -amount AS amount'));
        $daily = DB::query()->fromSub($movements, 'm')->groupBy('day')->selectRaw('day, SUM(amount) AS amount');
        $running = DB::query()->fromSub($daily, 'd')->selectRaw('day, SUM(amount) OVER (ORDER BY day) AS balance');
        $atStart = (string) DB::query()->fromSub($daily, 'd')->where('day', '<=', $day)->sum('amount');
        $later = DB::query()->fromSub($running, 'r')->where('day', '>', $day)->min('balance');

        $lowest = Decimal::normalize($atStart);

        return $later !== null && Decimal::compare(Decimal::normalize((string) $later), $lowest) < 0 ? Decimal::normalize((string) $later) : $lowest;
    }

    /**
     * A closed day never changes afterwards: payments count on the day they were received, and a reversal
     * is taken off on the day it is made (as the customer statement does). Moving a payment to the right
     * customer is not money in or out, so neither side of a transfer counts.
     *
     * @return array{byMethod: Collection<int, \stdClass>, byRecorder: Collection<int, \stdClass>, received: string, reversed: string, total: string, count: int, reversals: Collection<int, \stdClass>, deposits: Collection<int, \stdClass>, cashReceived: string, cashBanked: string, cashOnHand: string}
     */
    public function day(CarbonInterface $day): array
    {
        $tz = BusinessDate::timezone();
        $start = CarbonImmutable::parse($day->toDateString(), $tz)->startOfDay()->utc();
        $end = $start->addDay();
        [$from, $to] = [BusinessDate::instant($start), BusinessDate::instant($end)];
        $payments = DB::table('payments')->whereNull('transferred_from_payment_id')->where('paid_at', '>=', $from)->where('paid_at', '<', $to);
        // Real reversals (not transfers) made this day.
        $reversed = DB::table('payments')->whereNotNull('reversed_at')->whereNull('transferred_to_payment_id')->where('reversed_at', '>=', $from)->where('reversed_at', '<', $to);

        $byMethod = (clone $payments)->groupBy('method')->orderBy('method')
            ->selectRaw('method, COUNT(*) AS count, SUM(amount) AS total')->get()
            ->each(fn ($row) => $row->label = Payment::methodLabel($row->method));
        $byRecorder = (clone $payments)->leftJoin('users', 'users.id', '=', 'payments.recorded_by')
            ->groupBy('users.name')->orderBy('users.name')
            ->selectRaw('users.name AS recorder, COUNT(*) AS count, SUM(payments.amount) AS total')->get();
        $reversals = DB::table('payments')->join('customers', 'customers.id', '=', 'payments.customer_id')
            ->whereNotNull('reversed_at')->where('reversed_at', '>=', $from)->where('reversed_at', '<', $to)
            ->orderBy('reversed_at')->get(['payments.payment_number', 'payments.amount', 'payments.method', 'payments.reversal_reason', 'payments.transferred_to_payment_id', 'customers.customer_number']);
        $deposits = DB::table('cash_deposits')->leftJoin('users', 'users.id', '=', 'cash_deposits.recorded_by')
            ->whereDate('deposited_on', $day->toDateString())->orderBy('cash_deposits.id')
            ->get(['cash_deposits.id', 'cash_deposits.amount', 'cash_deposits.bank_reference', 'cash_deposits.notes', 'users.name AS by']);

        // Cash on hand as at the end of the day.
        $cashReceived = Decimal::subtract(Decimal::subtract(
            (string) DB::table('payments')->whereNull('transferred_from_payment_id')->where('method', 'CASH')->where('paid_at', '<', $to)->sum('amount'),
            (string) DB::table('payments')->whereNotNull('reversed_at')->whereNull('transferred_to_payment_id')->where('method', 'CASH')->where('reversed_at', '<', $to)->sum('amount'),
        ), // Refunds paid out of the drawer leave it too.
            (string) DB::table('account_adjustments')->where('category', 'REFUND')->where('refund_method', 'CASH')->whereDate('adjustment_date', '<=', $day->toDateString())->sum('amount'));
        $cashBanked = (string) DB::table('cash_deposits')->where('deposited_on', '<=', $day->toDateString())->sum('amount');

        return [
            'byMethod' => $byMethod,
            'byRecorder' => $byRecorder,
            'received' => $received = Decimal::normalize((string) (clone $payments)->sum('amount')),
            'reversed' => $reversedTotal = Decimal::normalize((string) (clone $reversed)->sum('amount')),
            'total' => Decimal::subtract($received, $reversedTotal),
            'count' => (int) $byMethod->sum('count'),
            'reversals' => $reversals,
            'deposits' => $deposits,
            'cashReceived' => Decimal::normalize($cashReceived),
            'cashBanked' => Decimal::normalize($cashBanked),
            'cashOnHand' => Decimal::subtract($cashReceived, $cashBanked),
        ];
    }

    /**
     * One month's totals by day and kind, for the accountant: charges raised (water bills by billing
     * month day 1, fees and adjustments by their date) and money received by method, net of reversals.
     *
     * @return list<array{date: string, kind: string, amount: string}>
     */
    public function monthJournal(CarbonInterface $month): array
    {
        $from = CarbonImmutable::parse($month->toDateString())->startOfMonth();
        $to = $from->endOfMonth();
        $tz = BusinessDate::timezone();
        $rows = collect()
            // By the Nairobi day each bill was issued, as the finance report and statements: by billing month, a
            // month's journal changed when last month's bills were issued after it was sent to the accountant.
            ->concat(DB::table('bills')->where('status', '<>', BillStatus::Void->value)
                ->where('created_at', '>=', CarbonImmutable::parse($from->toDateString().' 00:00:00', $tz)->utc()->format('Y-m-d H:i:s'))
                ->where('created_at', '<', CarbonImmutable::parse($to->addDay()->toDateString().' 00:00:00', $tz)->utc()->format('Y-m-d H:i:s'))
                ->groupByRaw('1')->selectRaw("CAST((created_at AT TIME ZONE 'UTC') AT TIME ZONE ? AS DATE) AS date, 'Water billed' AS kind, SUM(total_charges) AS amount", [$tz])->get())
            ->concat(DB::table('reconnection_requests')->whereBetween('assessed_at', [$from->toDateString(), $to->toDateString()])
                ->groupBy('assessed_at')->selectRaw("assessed_at::date AS date, 'Reconnection fees' AS kind, SUM(fee_amount) AS amount")->get())
            ->concat(DB::table('service_fees')->whereBetween('assessed_at', [$from->toDateString(), $to->toDateString()])
                ->groupBy('assessed_at')->selectRaw("assessed_at::date AS date, 'New service fees' AS kind, SUM(standard_fee + piping_fee) AS amount")->get())
            ->concat(DB::table('account_adjustments')->whereBetween('adjustment_date', [$from->toDateString(), $to->toDateString()])
                // Go-live opening credits (customers' prepayments, CUTOVER-…) apart from billing corrections.
                ->groupByRaw("adjustment_date, COALESCE(category, type), COALESCE(type = 'CREDIT_ADJUSTMENT' AND reference LIKE 'CUTOVER-%', false)") // (a null reference made a second line)
                ->selectRaw("adjustment_date::date AS date, CASE WHEN COALESCE(type = 'CREDIT_ADJUSTMENT' AND reference LIKE 'CUTOVER-%', false) THEN 'Opening balances (credit)' ELSE CASE COALESCE(category, type) WHEN 'OPENING_BALANCE' THEN 'Opening balances' WHEN 'DEBIT_ADJUSTMENT' THEN 'Debit adjustments' WHEN 'CREDIT_ADJUSTMENT' THEN 'Credit adjustments' WHEN 'REFUND' THEN 'Credit refunded' WHEN 'WRITE_OFF' THEN 'Debt written off' WHEN 'EARLY_DISCOUNT' THEN 'Early payment discounts' WHEN 'EARLY_DISCOUNT_BACK' THEN 'Early payment discounts taken back' ELSE 'Other adjustments' END END AS kind, SUM(amount) AS amount")->get())
            // The local date is computed once in a subquery, so the time zone is bound a single time.
            ->concat(DB::query()->fromSub(DB::table('payments')->whereNull('transferred_from_payment_id')
                ->selectRaw('(paid_at AT TIME ZONE ?)::date AS local_date, method, amount', [$tz]), 'p')
                ->whereBetween('local_date', [$from->toDateString(), $to->toDateString()])
                ->groupBy('local_date', 'method')
                ->selectRaw("local_date AS date, CONCAT('Received: ', method) AS kind, SUM(amount) AS amount")->get())
            // A reversal is booked on the day it was made, so months already sent to the accountant stay as they were.
            ->concat(DB::query()->fromSub(DB::table('payments')->whereNotNull('reversed_at')->whereNull('transferred_to_payment_id')
                ->selectRaw('(reversed_at AT TIME ZONE ?)::date AS local_date, method, -amount AS amount', [$tz]), 'r')
                ->whereBetween('local_date', [$from->toDateString(), $to->toDateString()])
                ->groupBy('local_date', 'method')
                ->selectRaw("local_date AS date, CONCAT('Reversed: ', method) AS kind, SUM(amount) AS amount")->get())
            ->concat(DB::table('cash_deposits')->whereBetween('deposited_on', [$from->toDateString(), $to->toDateString()])
                ->groupBy('deposited_on')->selectRaw("deposited_on::date AS date, 'Cash banked' AS kind, SUM(amount) AS amount")->get());

        return array_values($rows->map(fn ($row) => [
            'date' => CarbonImmutable::parse($row->date)->toDateString(),
            'kind' => str_replace(['MPESA', 'CASH', 'BANK', 'OTHER'], ['M-Pesa', 'cash', 'bank', 'other'], (string) $row->kind),
            'amount' => Decimal::normalize((string) $row->amount),
        ])->sortBy(fn ($row) => $row['date'].$row['kind'])->all());
    }
}
