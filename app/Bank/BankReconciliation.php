<?php

namespace App\Bank;

use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A period's bank statements held against what was recorded as banked: cash deposits (Cash-up) and payments
 * recorded with the Bank method. Reads only; staff decisions are BankStatementService's.
 *
 * - **matched**: confirmed by staff, or the same amount with the slip or payment reference on the line, or (for a
 *   cash deposit) the same amount within a few days of the slip, when that line fits no other deposit;
 * - **to confirm**: the same amount and days, but several lines fit, or a bank payment whose reference is not on
 *   the line;
 * - **recorded, not on the statement**: a deposit or bank payment no line accounts for (worth a look: missing or
 *   short), with the line that comes closest, or two lines that add up to it (a split deposit, never matched
 *   automatically);
 * - **on the statement, not recorded**: money in nobody recorded (e.g. a customer who paid straight into the bank);
 * - **bank charges and interest**, and other money out, apart; money out is shown against expenses paid by bank.
 *
 * Deposits and payments do not say which account they went to, so every account's lines are matched together.
 *
 * @phpstan-type Line array{id: int, account: string, account_id: int, posted_on: string, value_date: string|null, description: string, reference: string|null, amount: string, balance: string, kind: string, deposit_id: int|null, payment_id: int|null}
 * @phpstan-type Item array{type: string, id: int, date: string, amount: string, reference: string, label: string, customer_id: int|null, customer: string|null}
 * @phpstan-type Expense array{id: int, date: string, amount: string, reference: string|null, label: string}
 */
final class BankReconciliation
{
    /** @return array<string, mixed> */
    public function period(string $from, string $to): array
    {
        $days = (int) config('bank.match_days', 3);
        $wide = max($days, (int) config('bank.near_miss_days', 10));
        $start = CarbonImmutable::parse($from)->subDays($wide)->toDateString();
        $end = CarbonImmutable::parse($to)->addDays($wide)->toDateString();
        $tz = BusinessDate::timezone();

        $lineQuery = DB::table('bank_statement_lines')->join('bank_accounts', 'bank_accounts.id', '=', 'bank_statement_lines.bank_account_id')
            ->leftJoin('payments', 'payments.id', '=', 'bank_statement_lines.payment_id')
            ->select('bank_statement_lines.*', 'bank_accounts.name AS account_name', 'payments.reversed_at AS payment_reversed_at');
        $lineRows = (clone $lineQuery)->whereBetween('posted_on', [$start, $end])->get();
        $deposits = DB::table('cash_deposits')->whereBetween('deposited_on', [$start, $end])->get();
        $payments = DB::table('payments')->join('customers', 'customers.id', '=', 'payments.customer_id')->where('payments.method', 'BANK')->whereNull('payments.reversed_at')
            ->where('paid_at', '>=', BusinessDate::instant(CarbonImmutable::parse($start, $tz)))->where('paid_at', '<', BusinessDate::instant(CarbonImmutable::parse($end, $tz)->addDay()))
            ->get(['payments.*', 'customers.customer_number', 'customers.name AS customer_name']);
        // Confirmed matches whose other side falls outside the days loaded.
        $lineRows = $lineRows->concat((clone $lineQuery)->where(fn ($q) => $q->whereIn('cash_deposit_id', $deposits->pluck('id'))->orWhereIn('payment_id', $payments->pluck('id')))->get())->unique('id');
        $deposits = $deposits->concat(DB::table('cash_deposits')->whereIn('id', $lineRows->pluck('cash_deposit_id')->filter())->get())->unique('id');
        $payments = $payments->concat(DB::table('payments')->join('customers', 'customers.id', '=', 'payments.customer_id')->whereNull('payments.reversed_at')
            ->whereIn('payments.id', $lineRows->pluck('payment_id')->filter())->get(['payments.*', 'customers.customer_number', 'customers.name AS customer_name']))->unique('id');
        $expenses = DB::table('expenses')->join('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id')
            ->whereNull('cancelled_at')->where('paid_by', 'BANK')->whereBetween('spent_on', [$start, $end])
            ->get(['expenses.id', 'expenses.spent_on', 'expenses.amount', 'expenses.reference', 'expenses.payee', 'expense_categories.name AS category']);

        $lines = $lineRows->map(fn ($row): array => [
            'id' => (int) $row->id, 'account' => (string) $row->account_name, 'account_id' => (int) $row->bank_account_id,
            'posted_on' => substr((string) $row->posted_on, 0, 10), 'value_date' => $row->value_date !== null ? substr((string) $row->value_date, 0, 10) : null,
            'description' => (string) $row->description, 'reference' => $row->reference !== null ? (string) $row->reference : null, 'amount' => Decimal::normalize((string) $row->amount), 'balance' => Decimal::normalize((string) $row->balance),
            'kind' => (string) $row->kind, 'deposit_id' => $row->cash_deposit_id !== null ? (int) $row->cash_deposit_id : null,
            // A payment matched, then reversed, no longer stands for the line.
            'payment_id' => $row->payment_id !== null && $row->payment_reversed_at === null ? (int) $row->payment_id : null,
            'import_id' => (int) $row->import_id, 'position' => (int) $row->position,
        ])->sortBy(fn (array $l): string => $l['posted_on'].sprintf('%010d%010d', $l['import_id'], $l['position']))->values()->all();
        $lines = array_values($lines);
        $items = array_merge(
            $deposits->map(fn ($row): array => ['type' => 'deposit', 'id' => (int) $row->id, 'date' => substr((string) $row->deposited_on, 0, 10), 'amount' => Decimal::normalize((string) $row->amount),
                'reference' => (string) $row->bank_reference, 'label' => 'Cash deposit '.$row->bank_reference, 'customer_id' => null, 'customer' => null])->values()->all(),
            $payments->map(fn ($row): array => ['type' => 'payment', 'id' => (int) $row->id, 'date' => CarbonImmutable::parse((string) $row->paid_at)->setTimezone($tz)->toDateString(),
                'amount' => Decimal::normalize((string) $row->amount), 'reference' => (string) $row->transaction_reference, 'label' => 'Bank payment '.$row->payment_number,
                'customer_id' => (int) $row->customer_id, 'customer' => $row->customer_number.' '.$row->customer_name])->values()->all(),
        );
        $expenseItems = array_values($expenses->map(fn ($row): array => ['id' => (int) $row->id, 'date' => substr((string) $row->spent_on, 0, 10), 'amount' => Decimal::normalize((string) $row->amount),
            'reference' => $row->reference !== null ? (string) $row->reference : null, 'label' => $row->category.($row->payee ? ' · '.$row->payee : '')])->all());
        $coverage = self::merge(array_values(DB::table('bank_statement_imports')->orderBy('first_date')->get(['first_date', 'last_date'])
            ->map(fn ($r): array => [substr((string) $r->first_date, 0, 10), substr((string) $r->last_date, 0, 10)])->all()));

        return self::report($from, $to, $lines, $items, $expenseItems, $coverage, $days, (int) config('bank.near_miss_days', 10), (string) config('bank.near_miss_percent', 10));
    }

    /**
     * The matching itself, on plain arrays (tested directly).
     *
     * @param  list<array<string, mixed>>  $lines  oldest first
     * @param  list<Item>  $items
     * @param  list<Expense>  $expenses
     * @param  list<array{string, string}>  $coverage  the days imported statements cover
     * @return array<string, mixed>
     */
    public static function report(string $from, string $to, array $lines, array $items, array $expenses, array $coverage, int $days, int $nearDays, string $nearPercent): array
    {
        // Grouping by amount below needs one spelling per amount ("7000" and "7000.00" are the same money).
        $lines = array_map(fn (array $l): array => ['amount' => Decimal::normalize((string) $l['amount']), 'balance' => Decimal::normalize((string) $l['balance'])] + $l, $lines);
        $items = array_map(fn (array $i): array => ['amount' => Decimal::normalize($i['amount'])] + $i, $items);
        $credits = [];
        foreach ($lines as $line) {
            if ($line['kind'] === 'CREDIT') {
                $credits[$line['id']] = $line;
            }
        }
        $byKey = [];
        foreach ($items as $item) {
            $byKey[$item['type'].':'.$item['id']] = $item;
        }
        $pairs = [];      // line id => [item key, how, note]
        $taken = [];      // item key => line id

        // 1. Confirmed by staff (or recorded from the line).
        foreach ($credits as $id => $line) {
            $key = $line['deposit_id'] !== null ? 'deposit:'.$line['deposit_id'] : ($line['payment_id'] !== null ? 'payment:'.$line['payment_id'] : null);
            if ($key !== null && isset($byKey[$key]) && ! isset($taken[$key])) {
                [$pairs[$id], $taken[$key]] = [[$key, 'confirmed', null], $id];
            }
        }
        // (By reference: arrow functions would see the matches as they were when written, none.)
        $free = function () use (&$pairs, $credits): array {
            return array_filter($credits, fn (array $l): bool => ! isset($pairs[$l['id']]));
        };
        $open = function () use (&$taken, $byKey): array {
            return array_filter($byKey, fn (string $key): bool => ! isset($taken[$key]), ARRAY_FILTER_USE_KEY);
        };
        $apart = fn (string $a, string $b): int => abs(self::day($a) - self::day($b));
        $take = function (array $candidates, string $how) use (&$pairs, &$taken, $apart, $byKey, $credits): void {
            usort($candidates, fn (array $a, array $b): int => [$a[2], $a[0], $a[1]] <=> [$b[2], $b[0], $b[1]]);
            foreach ($candidates as [$lineId, $key, $distance, $note]) {
                if (! isset($pairs[$lineId]) && ! isset($taken[$key])) {
                    $gap = $apart($credits[$lineId]['posted_on'], $byKey[$key]['date']);
                    $pairs[$lineId] = [$key, $how, $note ?? ($gap > 0 ? $gap.' '.($gap === 1 ? 'day' : 'days').' apart' : null)];
                    $taken[$key] = $lineId;
                }
            }
        };

        // 2. The same amount, with the slip or payment reference on the line.
        // (Amounts are normalised to two decimals, so the same amount is the same string: grouped by it, only lines
        // of the item's amount are looked at. Comparing every pair took 6 s for 1,500 lines.)
        $byAmount = function () use ($free): array {
            $groups = [];
            foreach ($free() as $line) {
                $groups[$line['amount']][] = $line;
            }

            return $groups;
        };
        $candidates = [];
        $groups = $byAmount();
        foreach ($open() as $key => $item) {
            foreach ($groups[$item['amount']] ?? [] as $line) {
                if ($apart($line['posted_on'], $item['date']) <= $nearDays && self::referenceOn($item['reference'], $line)) {
                    $candidates[] = [$line['id'], $key, $apart($line['posted_on'], $item['date']), null];
                }
            }
        }
        $take($candidates, 'reference');

        // 3. The same amount within a few days. A cash deposit is matched when that is the only line for it and it
        // is the only deposit for that line; otherwise, and for any bank payment, it waits for staff to confirm.
        $fits = [];
        $groups = $byAmount();
        foreach ($open() as $key => $item) {
            foreach ($groups[$item['amount']] ?? [] as $line) {
                if ($apart($line['posted_on'], $item['date']) <= $days) {
                    $fits[$key][] = $line['id'];
                }
            }
        }
        $perLine = [];
        foreach ($fits as $key => $ids) {
            foreach ($ids as $id) {
                $perLine[$id][] = $key;
            }
        }
        $sure = [];
        $unsure = [];
        foreach ($fits as $key => $ids) {
            foreach ($ids as $id) {
                $only = count($ids) === 1 && count($perLine[$id]) === 1;
                $row = [$id, $key, $apart($credits[$id]['posted_on'], $byKey[$key]['date']),
                    $only ? null : (count($ids) > 1 ? count($ids).' lines have this amount within '.$days.' days' : count($perLine[$id]).' records have this amount within '.$days.' days')];
                if ($only && $byKey[$key]['type'] === 'deposit') {
                    $sure[] = $row;
                } else {
                    $unsure[] = $row;
                }
            }
        }
        $take($sure, 'amount and date');
        $suggest = [];
        foreach ($unsure as $row) {
            $suggest[] = [$row[0], $row[1], $row[2], $row[3] ?? 'The reference is not on the line'];
        }
        $take($suggest, 'suggested');

        // 4. What is left: a split deposit (two lines that add up to it) or the line that comes closest.
        $split = [];   // item key => [line id, line id]
        $splitOf = []; // line id => item key
        $near = [];    // item key => [line id, note]
        $left = $free();
        foreach ($open() as $key => $item) {
            $close = array_values(array_filter($left, fn (array $l): bool => $apart($l['posted_on'], $item['date']) <= $days && ! isset($splitOf[$l['id']])));
            // (Each line's other half looked up by amount, not every pair added up.)
            $index = [];
            foreach ($close as $n => $l) {
                $index[$l['amount']][] = $n;
            }
            foreach ($close as $i => $first) {
                foreach ($index[Decimal::subtract($item['amount'], $first['amount'])] ?? [] as $j) {
                    if ($j > $i) {
                        $split[$key] = [$first['id'], $close[$j]['id']];
                        $splitOf[$first['id']] = $splitOf[$close[$j]['id']] = $key;
                        break 2;
                    }
                }
            }
            if (isset($split[$key])) {
                continue;
            }
            $best = null;
            foreach ($left as $line) {
                $gap = $apart($line['posted_on'], $item['date']);
                if ($gap > $nearDays) {
                    continue;
                }
                $difference = Decimal::subtract($line['amount'], $item['amount']);
                $off = ltrim($difference, '-');
                if (Decimal::compare($difference, '0') === 0) { // (lines further than $nearDays were skipped above)
                    $score = [1, $gap];
                    $note = 'A line of the same amount '.$gap.' days away ('.CarbonImmutable::parse($line['posted_on'])->format('j M').')';
                } elseif ($gap <= $days && Decimal::compare(Decimal::multiply($off, '100'), Decimal::multiply($item['amount'], $nearPercent)) <= 0) {
                    $score = [0, $off, $gap];
                    $note = 'A line '.(str_starts_with($difference, '-') ? 'KES '.Decimal::format($off).' less' : 'KES '.Decimal::format($off).' more').' on '.CarbonImmutable::parse($line['posted_on'])->format('j M');
                } else {
                    continue;
                }
                if ($best === null || self::before($score, $best[2])) {
                    $best = [$line['id'], $note, $score];
                }
            }
            if ($best !== null) {
                $near[$key] = [$best[0], $best[1]];
            }
        }

        // 5. Money out against expenses paid by bank.
        $expensePairs = [];
        $expenseTaken = [];
        $outCandidates = [];
        foreach ($lines as $line) {
            if (! str_starts_with($line['amount'], '-')) {
                continue;
            }
            foreach ($expenses as $expense) {
                $gap = $apart($line['posted_on'], $expense['date']);
                if (Decimal::compare(ltrim($line['amount'], '-'), $expense['amount']) === 0 && $gap <= $days) {
                    $outCandidates[] = [$line['id'], $expense['id'], (filled($expense['reference']) && self::referenceOn((string) $expense['reference'], $line) ? 0 : 1), $gap];
                }
            }
        }
        usort($outCandidates, fn (array $a, array $b): int => [$a[2], $a[3], $a[0], $a[1]] <=> [$b[2], $b[3], $b[0], $b[1]]);
        $expenseById = array_column($expenses, null, 'id');
        foreach ($outCandidates as [$lineId, $expenseId]) {
            if (! isset($expensePairs[$lineId]) && ! isset($expenseTaken[$expenseId])) {
                [$expensePairs[$lineId], $expenseTaken[$expenseId]] = [$expenseById[$expenseId], true];
            }
        }

        // The period's own lines and records only (the days around were loaded to find matches across its edges).
        $inPeriod = fn (string $date): bool => $date >= $from && $date <= $to;
        $covered = function (string $date) use ($coverage, $days): bool {
            foreach ($coverage as [$first, $last]) {
                if ($first <= $date && self::day($last) >= self::day($date) + $days) {
                    return true;
                }
            }

            return false;
        };
        $result = ['matched' => [], 'suggested' => [], 'not_on_statement' => [], 'not_covered' => [], 'not_recorded' => [], 'interest' => [], 'charges' => [], 'other_out' => []];
        $lineById = array_column($lines, null, 'id');
        $sum = array_fill_keys(['statement_in', 'matched_in', 'suggested_in', 'not_recorded_in', 'interest_in', 'recorded', 'matched_recorded', 'suggested_recorded', 'not_on_statement', 'not_covered', 'charges', 'other_out'], '0.00');
        $add = function (string $total, string $amount) use (&$sum): void {
            $sum[$total] = Decimal::add($sum[$total], $amount);
        };
        foreach ($pairs as $lineId => [$key, $how, $note]) {
            $line = $credits[$lineId];
            $item = $byKey[$key];
            if ($inPeriod($line['posted_on']) || $inPeriod($item['date'])) {
                $result[$how === 'suggested' ? 'suggested' : 'matched'][] = ['line' => $line, 'item' => $item, 'how' => $how, 'note' => $note];
            }
            if ($inPeriod($line['posted_on'])) {
                $add($how === 'suggested' ? 'suggested_in' : 'matched_in', $line['amount']);
            }
            if ($inPeriod($item['date'])) {
                $add($how === 'suggested' ? 'suggested_recorded' : 'matched_recorded', $item['amount']);
            }
        }
        foreach ($open() as $key => $item) {
            if (! $inPeriod($item['date'])) {
                continue;
            }
            if (! $covered($item['date'])) {
                $result['not_covered'][] = $item;
                $add('not_covered', $item['amount']);

                continue;
            }
            $result['not_on_statement'][] = $item + [
                'split' => isset($split[$key]) ? array_map(fn (int $id): array => $lineById[$id], $split[$key]) : null,
                'near' => isset($near[$key]) ? ['line' => $lineById[$near[$key][0]], 'note' => $near[$key][1]] : null,
            ];
            $add('not_on_statement', $item['amount']);
        }
        foreach ($lines as $line) {
            if (! $inPeriod($line['posted_on'])) {
                continue;
            }
            if ($line['kind'] === 'CREDIT' || $line['kind'] === 'INTEREST') {
                $add('statement_in', $line['amount']);
            }
            if ($line['kind'] === 'INTEREST') {
                $result['interest'][] = $line;
                $add('interest_in', $line['amount']);
            } elseif ($line['kind'] === 'CREDIT' && ! isset($pairs[$line['id']])) {
                $result['not_recorded'][] = $line + ['split_of' => isset($splitOf[$line['id']]) ? $byKey[$splitOf[$line['id']]] : null];
                $add('not_recorded_in', $line['amount']);
            } elseif ($line['kind'] === 'CHARGE' || $line['kind'] === 'DEBIT') {
                $bucket = $line['kind'] === 'CHARGE' ? 'charges' : 'other_out';
                $result[$bucket][] = $line + ['expense' => $expensePairs[$line['id']] ?? null];
                $add($bucket, ltrim($line['amount'], '-'));
            }
        }
        foreach ($items as $item) {
            if ($inPeriod($item['date'])) {
                $add('recorded', $item['amount']);
            }
        }

        return ['from' => $from, 'to' => $to, 'accounts' => self::accounts($lines, $from, $to), 'coverage' => $coverage, 'totals' => $sum] + $result;
    }

    /**
     * Each account's period: opening and closing balance, money in and out, and where one line's balance does
     * not follow from the line before (a statement for the days between not imported, most likely).
     *
     * @param  list<array<string, mixed>>  $lines  oldest first
     * @return list<array<string, mixed>>
     */
    private static function accounts(array $lines, string $from, string $to): array
    {
        $accounts = [];
        foreach ($lines as $line) {
            if ($line['posted_on'] < $from || $line['posted_on'] > $to) {
                continue;
            }
            $id = $line['account_id'];
            $account = $accounts[$id] ?? ['name' => $line['account'], 'opening' => Decimal::subtract($line['balance'], $line['amount']), 'money_in' => '0.00', 'money_out' => '0.00', 'closing' => null, 'lines' => 0, 'gaps' => []];
            if ($account['closing'] !== null && Decimal::compare(Decimal::add($account['closing'], $line['amount']), $line['balance']) !== 0) {
                $account['gaps'][] = ['after' => $account['last_date'], 'on' => $line['posted_on'], 'expected' => Decimal::add($account['closing'], $line['amount']), 'balance' => $line['balance']];
            }
            $account[str_starts_with($line['amount'], '-') ? 'money_out' : 'money_in'] = Decimal::add($account[str_starts_with($line['amount'], '-') ? 'money_out' : 'money_in'], ltrim($line['amount'], '-'));
            $account['closing'] = $line['balance'];
            $account['last_date'] = $line['posted_on'];
            $account['lines']++;
            $accounts[$id] = $account;
        }

        return array_values(array_map(function (array $a): array {
            unset($a['last_date']);

            return $a;
        }, $accounts));
    }

    /**
     * Whether a recorded reference is on the line: as its reference, or as a word of its description ("CASH DEP
     * SLIP 004512" carries slip 4512). Short references (under 4 characters) are never matched this way.
     *
     * @param  array<string, mixed>  $line
     */
    public static function referenceOn(string $reference, array $line): bool
    {
        $key = (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($reference));
        if (strlen($key) < 4) {
            return false;
        }
        $words = preg_split('/[^A-Z0-9]+/', strtoupper((string) $line['reference'].' '.(string) $line['description']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words[] = (string) preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $line['reference']));
        $unpadded = ltrim($key, '0');
        foreach ($words as $word) {
            if ($word === $key || (strlen($word) >= 4 && $unpadded !== '' && ltrim($word, '0') === $unpadded)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Imported statements' days, joined where they meet or overlap.
     *
     * @param  list<array{string, string}>  $ranges  ordered by first day
     * @return list<array{string, string}>
     */
    public static function merge(array $ranges): array
    {
        $merged = [];
        foreach ($ranges as [$first, $last]) {
            $previous = array_pop($merged);
            if ($previous !== null && self::day($first) <= self::day($previous[1]) + 1) {
                $merged[] = [$previous[0], max($previous[1], $last)];
            } else {
                if ($previous !== null) {
                    $merged[] = $previous;
                }
                $merged[] = [$first, $last];
            }
        }

        return $merged;
    }

    /**
     * Whether one near-miss score is closer than another: an amount off (by less, then sooner) before the same
     * amount days away (sooner first).
     *
     * @param  array{0: int, 1: int|string, 2?: int}  $a
     * @param  array{0: int, 1: int|string, 2?: int}  $b
     */
    private static function before(array $a, array $b): bool
    {
        if ($a[0] !== $b[0]) {
            return $a[0] < $b[0];
        }
        if ($a[0] === 0) {
            $c = Decimal::compare((string) $a[1], (string) $b[1]);

            return $c !== 0 ? $c < 0 : ($a[2] ?? 0) < ($b[2] ?? 0);
        }

        return $a[1] < $b[1];
    }

    /** The CSV and Excel columns, in order. */
    public const EXPORT_COLUMNS = ['section', 'statement_date', 'account', 'statement_description', 'statement_reference', 'statement_amount_kes', 'recorded', 'recorded_date', 'recorded_reference', 'recorded_amount_kes', 'note'];

    public const SECTIONS = [
        'not_on_statement' => 'Recorded, not on the statement', 'not_recorded' => 'On the statement, not recorded', 'suggested' => 'To confirm',
        'matched' => 'Matched', 'charges' => 'Bank charges', 'interest' => 'Interest', 'other_out' => 'Other money out', 'not_covered' => 'Not yet on an imported statement',
    ];

    /**
     * The report as export rows (CSV and Excel alike): one row per line or record, its section first.
     *
     * @param  array<string, mixed>  $report
     * @return list<list<string|null>>
     */
    public static function rows(array $report): array
    {
        $line = fn (?array $l): array => $l === null ? [null, null, null, null, null] : [$l['posted_on'], $l['account'], $l['description'], $l['reference'], $l['amount']];
        $item = fn (?array $i): array => $i === null ? [null, null, null, null] : [$i['label'].($i['customer'] !== null ? ' ('.$i['customer'].')' : ''), $i['date'], $i['reference'], $i['amount']];
        $rows = [];
        foreach ($report['not_on_statement'] as $i) {
            $note = $i['split'] !== null ? 'Check: two lines add up to it ('.implode(' + ', array_map(fn (array $l): string => Decimal::format($l['amount']).' on '.$l['posted_on'], $i['split'])).')'
                : ($i['near'] !== null ? 'Worth a look. Closest: '.$i['near']['note'] : 'Worth a look: no line comes close');
            $rows[] = [self::SECTIONS['not_on_statement'], ...$line(null), ...$item($i), $note];
        }
        foreach ($report['not_recorded'] as $l) {
            $rows[] = [self::SECTIONS['not_recorded'], ...$line($l), ...$item(null), $l['split_of'] !== null ? 'Check: with another line, adds up to '.$l['split_of']['label'] : null];
        }
        foreach (['suggested', 'matched'] as $section) {
            foreach ($report[$section] as $pair) {
                $rows[] = [self::SECTIONS[$section], ...$line($pair['line']), ...$item($pair['item']), trim(($pair['how'] === 'suggested' ? '' : 'By '.$pair['how']).($pair['note'] !== null ? ($pair['how'] === 'suggested' ? '' : '; ').$pair['note'] : ''))];
            }
        }
        foreach (['charges', 'interest', 'other_out'] as $section) {
            foreach ($report[$section] as $l) {
                $rows[] = [self::SECTIONS[$section], ...$line($l), ...$item(null), isset($l['expense']) ? 'Recorded as expense: '.$l['expense']['label'] : ($section === 'interest' ? null : 'Not recorded as an expense paid by bank')];
            }
        }
        foreach ($report['not_covered'] as $i) {
            $rows[] = [self::SECTIONS['not_covered'], ...$line(null), ...$item($i), 'Import a statement that runs at least '.config('bank.match_days', 3).' days past this date'];
        }

        return $rows;
    }

    private static function day(string $date): int
    {
        return intdiv((int) strtotime($date.' 00:00:00 UTC'), 86400);
    }
}
