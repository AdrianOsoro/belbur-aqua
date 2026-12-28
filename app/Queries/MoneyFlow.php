<?php

namespace App\Queries;

use App\Models\Expense;
use App\Models\Payment;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Money in and money out for a Nairobi calendar month. Money in is counted as on the financial report and the
 * accountant's journal: payments received in the month less payments reversed in the month (a payment moved
 * between customers is the same money, counted once). Money out is the month's expenses still standing.
 * Months before the app count the payments the Google Sheet had (SheetHistory), named as such.
 */
final class MoneyFlow
{
    /**
     * @return array{
     *     month: CarbonImmutable,
     *     in: list<array{key: string, label: string, amount: string, share: string|null}>,
     *     out: list<array{key: string, label: string, amount: string, share: string|null}>,
     *     totalIn: string,
     *     totalOut: string,
     *     kept: string,
     *     keptShare: string|null
     * }
     */
    public function month(CarbonImmutable $month): array
    {
        $month = $month->startOfMonth();
        $from = BusinessDate::instant($month);
        $to = BusinessDate::instant($month->addMonth());

        $received = Payment::query()->whereNull('transferred_from_payment_id')->where('paid_at', '>=', $from)->where('paid_at', '<', $to)
            ->groupBy('method')->selectRaw('method, SUM(amount) AS amount')->pluck('amount', 'method');
        $reversed = Payment::query()->whereNotNull('reversed_at')->whereNull('transferred_to_payment_id')->where('reversed_at', '>=', $from)->where('reversed_at', '<', $to)
            ->groupBy('method')->selectRaw('method, SUM(amount) AS amount')->pluck('amount', 'method');
        $in = [];
        foreach ($received->keys()->merge($reversed->keys())->unique() as $method) {
            $amount = Decimal::subtract(Decimal::normalize((string) ($received[$method] ?? '0')), Decimal::normalize((string) ($reversed[$method] ?? '0')));
            if (Decimal::compare($amount, '0') !== 0) {
                $in[] = ['key' => (string) $method, 'label' => Payment::methodLabel((string) $method), 'amount' => $amount];
            }
        }
        $earlier = SheetHistory::received($month, $month->addMonth());
        if (Decimal::compare($earlier, '0') > 0) {
            $in[] = ['key' => 'sheet', 'label' => SheetHistory::LABEL, 'amount' => $earlier];
        }
        usort($in, fn (array $a, array $b): int => Decimal::compare($b['amount'], $a['amount']));

        $out = array_values(DB::table('expenses')->join('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id')
            ->whereNull('expenses.cancelled_at')
            ->where('expenses.spent_on', '>=', $month->toDateString())->where('expenses.spent_on', '<', $month->addMonth()->toDateString())
            ->groupBy('expense_categories.id', 'expense_categories.name')
            ->selectRaw('expense_categories.id, expense_categories.name, SUM(expenses.amount) AS amount')
            ->orderByDesc('amount')->orderBy('expense_categories.name')->get()
            ->map(fn ($row): array => ['key' => 'category-'.$row->id, 'label' => (string) $row->name, 'amount' => Decimal::normalize((string) $row->amount)])
            ->all());

        $sum = fn (array $rows): string => array_reduce($rows, fn (string $total, array $row): string => Decimal::add($total, $row['amount']), '0.00');
        $totalIn = $sum($in);
        $totalOut = $sum($out);
        $kept = Decimal::subtract($totalIn, $totalOut);

        return ['month' => $month, 'in' => self::withShares($in, $totalIn), 'out' => self::withShares($out, $totalOut), 'totalIn' => $totalIn, 'totalOut' => $totalOut,
            'kept' => $kept, 'keptShare' => Decimal::compare($kept, '0') >= 0 ? self::share($kept, $totalIn) : null];
    }

    /**
     * @param  list<array{key: string, label: string, amount: string}>  $rows
     * @return list<array{key: string, label: string, amount: string, share: string|null}>
     */
    private static function withShares(array $rows, string $total): array
    {
        $shared = [];
        foreach ($rows as $row) {
            $shared[] = $row + ['share' => self::share($row['amount'], $total)];
        }

        return $shared;
    }

    /** A part of a total as a whole percentage ("38%"), or null when the total is zero. */
    public static function share(string $part, string $total): ?string
    {
        if (Decimal::compare($total, '0') <= 0) {
            return null;
        }

        return Decimal::format(bcdiv(bcmul(Decimal::normalize($part), '100', 4), Decimal::normalize($total), 4), 0).'%';
    }

    /**
     * Money in and out for the $months months ending with $last, oldest first.
     *
     * @return list<array{month: CarbonImmutable, in: string, out: string}>
     */
    public function history(CarbonImmutable $last, int $months = 6): array
    {
        $last = $last->startOfMonth();
        $first = $last->subMonths($months - 1);
        $tz = BusinessDate::timezone();
        $received = DB::table('payments')->whereNull('transferred_from_payment_id')->where('paid_at', '>=', BusinessDate::instant($first))->where('paid_at', '<', BusinessDate::instant($last->addMonth()))
            ->selectRaw("date_trunc('month', paid_at AT TIME ZONE ?)::date AS month, amount", [$tz]);
        $reversed = DB::table('payments')->whereNotNull('reversed_at')->whereNull('transferred_to_payment_id')->where('reversed_at', '>=', BusinessDate::instant($first))->where('reversed_at', '<', BusinessDate::instant($last->addMonth()))
            ->selectRaw("date_trunc('month', reversed_at AT TIME ZONE ?)::date AS month, -amount AS amount", [$tz]);
        $earlier = DB::table('sheet_payments')->where('paid_on', '>=', $first->toDateString())->where('paid_on', '<', $last->addMonth()->toDateString())
            ->selectRaw("date_trunc('month', paid_on)::date AS month, amount");
        $in = DB::query()->fromSub($received->unionAll($reversed)->unionAll($earlier), 'money')->groupBy('month')->selectRaw('month, SUM(amount) AS amount')
            ->pluck('amount', 'month')->mapWithKeys(fn ($amount, $month) => [CarbonImmutable::parse($month)->format('Y-m') => $amount]);
        $out = Expense::query()->standing()->where('spent_on', '>=', $first->toDateString())->where('spent_on', '<', $last->addMonth()->toDateString())
            ->groupByRaw("date_trunc('month', spent_on)::date")->selectRaw("date_trunc('month', spent_on)::date AS month, SUM(amount) AS amount")
            ->pluck('amount', 'month')->mapWithKeys(fn ($amount, $month) => [CarbonImmutable::parse($month)->format('Y-m') => $amount]);

        $rows = [];
        for ($slot = $first; $slot->lte($last); $slot = $slot->addMonth()) {
            $key = $slot->format('Y-m');
            $rows[] = ['month' => $slot, 'in' => Decimal::normalize((string) ($in[$key] ?? '0')), 'out' => Decimal::normalize((string) ($out[$key] ?? '0'))];
        }

        return $rows;
    }

    /**
     * What each kind of spending cost, month by month, for the $months months ending with $last: the kinds with
     * spending in that time, the most expensive over the whole time first. A month without any is "0.00".
     *
     * @return list<array{key: string, label: string, amounts: list<string>}>
     */
    public function spendingByKind(CarbonImmutable $last, int $months = 12): array
    {
        $last = $last->startOfMonth();
        $first = $last->subMonths($months - 1);
        $rows = DB::table('expenses')->join('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id')
            ->whereNull('expenses.cancelled_at')
            ->where('expenses.spent_on', '>=', $first->toDateString())->where('expenses.spent_on', '<', $last->addMonth()->toDateString())
            ->groupBy('expense_categories.id', 'expense_categories.name')->groupByRaw("date_trunc('month', expenses.spent_on)::date")
            ->selectRaw("expense_categories.id, expense_categories.name, date_trunc('month', expenses.spent_on)::date AS month, SUM(expenses.amount) AS amount")
            ->orderBy('expense_categories.name')->get();

        $kinds = [];
        $totals = [];
        foreach ($rows->groupBy('id') as $id => $spent) {
            $byMonth = $spent->mapWithKeys(fn ($row): array => [CarbonImmutable::parse($row->month)->format('Y-m') => Decimal::normalize((string) $row->amount)]);
            $amounts = [];
            for ($slot = $first; $slot->lte($last); $slot = $slot->addMonth()) {
                $amounts[] = $byMonth[$slot->format('Y-m')] ?? '0.00';
            }
            $key = 'category-'.$id;
            $kinds[] = ['key' => $key, 'label' => (string) $spent->firstOrFail()->name, 'amounts' => $amounts];
            $totals[$key] = array_reduce($amounts, fn (string $total, string $amount): string => Decimal::add($total, $amount), '0.00');
        }
        usort($kinds, fn (array $a, array $b): int => Decimal::compare($totals[$b['key']], $totals[$a['key']]));

        return $kinds;
    }
}
