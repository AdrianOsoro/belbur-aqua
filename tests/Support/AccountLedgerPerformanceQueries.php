<?php

namespace Tests\Support;

use App\Models\Customer;
use App\Services\AccountService;
use App\Support\Decimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use RuntimeException;

/** Benchmark-only alternatives. Nothing here changes the production query policy. */
final class AccountLedgerPerformanceQueries
{
    private const ORDER = 'entry_date, sort_time, entry_order, entry_id';

    public static function production(AccountService $service, Customer $customer, int $page, int $perPage): array
    {
        LengthAwarePaginator::currentPageResolver(fn ($name) => $name === 'accountLedgerPerformancePage' ? $page : 1);
        $result = $service->paginatedLedger($customer, $perPage, 'accountLedgerPerformancePage');

        return ['total' => $result->total(), 'rows' => $result->items()];
    }

    /** Pre-change count + lifetime-window algorithm over the common UTC projection; intentionally two statements. */
    public static function legacy(AccountService $service, Customer $customer, int $page, int $perPage): array
    {
        $entries = self::entries($service, $customer);
        $total = DB::query()->fromSub(clone $entries, 'ledger_count')->count();
        $rows = DB::query()->fromSub($entries, 'ledger_entries')->select('*')
            ->selectRaw('SUM(debit - credit) OVER (ORDER BY '.self::ORDER.' ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS balance')
            ->orderBy('entry_date')->orderBy('sort_time')->orderBy('entry_order')->orderBy('entry_id')
            ->forPage($page, $perPage)->get();

        return ['total' => $total, 'rows' => self::rows($rows)];
    }

    /** Count and running-balance windows share a statement; materialization retains empty-page totals. */
    public static function windowCount(AccountService $service, Customer $customer, int $page, int $perPage): array
    {
        $entries = self::entries($service, $customer);
        $order = self::ORDER;
        $sql = "WITH entries AS ({$entries->toSql()}),
            balances AS MATERIALIZED (
                SELECT *, COUNT(*) OVER () AS total,
                    SUM(debit - credit) OVER (ORDER BY {$order} ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS balance
                FROM entries
            ),
            page AS (SELECT * FROM balances ORDER BY {$order} LIMIT ? OFFSET ?),
            totals AS (SELECT COALESCE(MAX(total), 0) AS total FROM balances)
            SELECT page.*, totals.total AS snapshot_total
            FROM totals LEFT JOIN page ON TRUE
            ORDER BY page.entry_date, page.sort_time, page.entry_order, page.entry_id";
        $rows = collect(DB::select($sql, [...$entries->getBindings(), $perPage, ($page - 1) * $perPage]));

        return ['total' => (int) $rows->first()?->snapshot_total, 'rows' => self::rows($rows)];
    }

    /** Safe opening + page: sum the exact ordered prefix, then window only the page. */
    public static function openingPage(AccountService $service, Customer $customer, int $page, int $perPage): array
    {
        $entries = self::entries($service, $customer);
        $order = self::ORDER;
        $offset = ($page - 1) * $perPage;
        // The prefix uses the same ORDER BY, including PostgreSQL NULL ordering.
        // A tuple boundary shortcut can omit NULL sort times or mishandle exact ties.
        $sql = "WITH entries AS MATERIALIZED ({$entries->toSql()}),
            page AS MATERIALIZED (SELECT * FROM entries ORDER BY {$order} LIMIT ? OFFSET ?),
            opening AS (
                SELECT COALESCE(SUM(debit - credit), 0) AS balance
                FROM (SELECT debit, credit FROM entries ORDER BY {$order} LIMIT ?) AS prefix
            ),
            totals AS (SELECT COUNT(*) AS total FROM entries)
            SELECT page.*, totals.total,
                opening.balance + SUM(page.debit - page.credit) OVER (
                    ORDER BY page.entry_date, page.sort_time, page.entry_order, page.entry_id
                    ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW
                ) AS balance
            FROM totals CROSS JOIN opening LEFT JOIN page ON TRUE
            ORDER BY page.entry_date, page.sort_time, page.entry_order, page.entry_id";
        $rows = collect(DB::select($sql, [...$entries->getBindings(), $perPage, $offset, $offset]));

        return ['total' => (int) $rows->first()?->total, 'rows' => self::rows($rows)];
    }

    private static function entries(AccountService $service, Customer $customer): Builder
    {
        // Reuse only the financial-event projection, never the balance/pagination
        // implementation under comparison. The independent test oracle uses no SQL union.
        $query = (new ReflectionMethod(AccountService::class, 'ledgerQuery'))->invoke($service, $customer);
        if (! $query instanceof Builder) {
            throw new RuntimeException('Expected the account ledger source query.');
        }

        return $query;
    }

    private static function rows(Collection $rows): array
    {
        return $rows->filter(fn ($entry) => $entry->entry_id !== null)->map(fn ($entry) => [
            'date' => $entry->entry_date, 'type' => $entry->type, 'reference' => $entry->reference,
            'connection' => $entry->connection, 'debit' => Decimal::normalize((string) $entry->debit),
            'credit' => Decimal::normalize((string) $entry->credit), 'balance' => Decimal::normalize((string) $entry->balance),
        ])->values()->all();
    }
}
