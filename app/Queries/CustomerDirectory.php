<?php

namespace App\Queries;

use App\Services\AccountService;
use App\Support\Decimal;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The customer directory: one row per customer with its account balance (from
 * AccountService::balanceQuery()) and connection counts, filtered, sorted and paginated
 * entirely in PostgreSQL.
 *
 * Every customer's balance is only computed when a balance filter or sort needs it; otherwise the
 * page is chosen first and balances are read for its customers alone.
 */
final class CustomerDirectory
{
    public const CUSTOMER_STATUSES = ['ALL', 'ACTIVE', 'INACTIVE'];

    public const CONNECTION_FILTERS = ['ALL', 'ACTIVE', 'DISCONNECTED', 'PENDING'];

    public const BALANCE_FILTERS = ['ALL', 'OWING', 'HIGH_BALANCE', 'CREDIT', 'CLEAR'];

    public const SORTS = ['NAME', 'BALANCE_HIGH', 'BALANCE_LOW', 'NEWEST'];

    /** Balances within half a cent of zero count as settled. */
    private const ZERO = 0.009;

    public function __construct(private AccountService $accounts) {}

    /** @return LengthAwarePaginator<int, object> */
    public function paginate(
        string $search = '',
        string $customerStatus = 'ACTIVE',
        string $connectionStatus = 'ALL',
        string $balance = 'ALL',
        string $sort = 'NAME',
        int $perPage = 50,
        string $pageName = 'customersPage',
    ): LengthAwarePaginator {
        $needsBalances = $balance !== 'ALL' || in_array($sort, ['BALANCE_HIGH', 'BALANCE_LOW'], true);
        $customers = $this->rows(withBalances: $needsBalances);

        if ($customerStatus !== 'ALL') {
            $customers->where('customers.status', $customerStatus);
        }
        if (($search = trim($search)) !== '') {
            $this->search($customers, $search);
        }
        if ($connectionStatus !== 'ALL') {
            $customers->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('connections')
                ->whereColumn('connections.customer_id', 'customers.id')
                ->where('connections.status', $connectionStatus));
        }

        $directory = DB::query()->fromSub($customers, 'customer_directory');
        match ($balance) {
            'OWING' => $directory->where('account_balance', '>', self::ZERO),
            'HIGH_BALANCE' => $directory->where('account_balance', '>=', 10000),
            'CREDIT' => $directory->where('account_balance', '<', -self::ZERO),
            'CLEAR' => $directory->whereBetween('account_balance', [-self::ZERO, self::ZERO]),
            default => null,
        };
        match ($sort) {
            'BALANCE_HIGH' => $directory->orderByDesc('account_balance')->orderBy('name'),
            'BALANCE_LOW' => $directory->orderBy('account_balance')->orderBy('name'),
            'NEWEST' => $directory->orderByDesc('created_at')->orderBy('name'),
            default => $directory->orderByRaw('LOWER(name) ASC'),
        };

        $page = $directory->paginate(perPage: $perPage, pageName: $pageName);
        if (! $needsBalances) {
            $this->attachBalances($page->getCollection());
        }

        return $page;
    }

    /**
     * Directory-wide figures for active customers (not just the current page).
     *
     * @return array{total: int, inactive: int, connected: int, disconnected: int, owing: int, credit: int, total_outstanding: string}
     */
    public function stats(): array
    {
        $zero = self::ZERO;
        $stats = DB::query()->fromSub($this->rows(), 'customer_directory_stats')->selectRaw("
            COUNT(*) FILTER (WHERE status = 'ACTIVE') AS total,
            COUNT(*) FILTER (WHERE status = 'INACTIVE') AS inactive,
            COUNT(*) FILTER (WHERE status = 'ACTIVE' AND active_connections_count > 0) AS connected,
            COUNT(*) FILTER (WHERE status = 'ACTIVE' AND disconnected_connections_count > 0) AS disconnected,
            COUNT(*) FILTER (WHERE status = 'ACTIVE' AND account_balance > {$zero}) AS owing,
            COUNT(*) FILTER (WHERE status = 'ACTIVE' AND account_balance < -{$zero}) AS credit,
            COALESCE(SUM(account_balance) FILTER (WHERE status = 'ACTIVE' AND account_balance > 0), 0) AS total_outstanding
        ")->first();

        return [
            'total' => (int) $stats->total,
            'inactive' => (int) $stats->inactive,
            'connected' => (int) $stats->connected,
            'disconnected' => (int) $stats->disconnected,
            'owing' => (int) $stats->owing,
            'credit' => (int) $stats->credit,
            'total_outstanding' => Decimal::normalize((string) $stats->total_outstanding),
        ];
    }

    /**
     * A short customer lookup (name, number, phone, connection) with each customer's balance.
     *
     * @return Collection<int, \stdClass>
     */
    public function quickSearch(string $term, int $limit = 10): Collection
    {
        if (mb_strlen(trim($term)) < 2) {
            return collect();
        }
        $customers = $this->rows(withBalances: false);
        $this->search($customers, trim($term));

        return $this->attachBalances($customers->orderBy('customers.name')->limit($limit)->get());
    }

    /**
     * Set account_balance on rows read without it, in one batched balance query.
     *
     * @param  Collection<int, \stdClass>  $rows
     * @return Collection<int, \stdClass>
     */
    private function attachBalances(Collection $rows): Collection
    {
        $balances = $this->accounts->accountBalances($rows->pluck('id'));
        $rows->each(fn (\stdClass $row) => $row->account_balance = $balances->get($row->id, '0.00'));

        return $rows;
    }

    /** One row per customer: customer columns, connection counts and (when asked for) account_balance. */
    private function rows(bool $withBalances = true): Builder
    {
        $connectionStats = DB::table('connections')
            ->select('customer_id')
            ->selectRaw('COUNT(*) AS connections_count')
            ->selectRaw("COUNT(*) FILTER (WHERE status = 'ACTIVE') AS active_connections_count")
            ->selectRaw("COUNT(*) FILTER (WHERE status = 'DISCONNECTED') AS disconnected_connections_count")
            ->selectRaw("COUNT(*) FILTER (WHERE status = 'PENDING') AS pending_connections_count")
            ->groupBy('customer_id');

        $rows = DB::table('customers')
            ->leftJoinSub($connectionStats, 'connection_stats', 'connection_stats.customer_id', '=', 'customers.id')
            ->select('customers.*');
        if ($withBalances) {
            $rows->leftJoinSub($this->accounts->balanceQuery(), 'balances', 'balances.customer_id', '=', 'customers.id')
                ->selectRaw('COALESCE(balances.balance, 0) AS account_balance');
        }

        return $rows
            ->selectRaw('COALESCE(connection_stats.connections_count, 0) AS connections_count')
            ->selectRaw('COALESCE(connection_stats.active_connections_count, 0) AS active_connections_count')
            ->selectRaw('COALESCE(connection_stats.disconnected_connections_count, 0) AS disconnected_connections_count')
            ->selectRaw('COALESCE(connection_stats.pending_connections_count, 0) AS pending_connections_count');
    }

    /** Matches customer name, number or phone, or any of the customer's connection number, zone or address. */
    private function search(Builder $customers, string $search): void
    {
        $like = '%'.addcslashes($search, '%_\\').'%';
        $customers->where(fn (Builder $query) => $query
            ->where('customers.name', 'ilike', $like)
            ->orWhere('customers.customer_number', 'ilike', $like)
            ->orWhere('customers.phone', 'ilike', $like)
            ->orWhereExists(fn (Builder $query) => $query->selectRaw('1')->from('connections')
                ->whereColumn('connections.customer_id', 'customers.id')
                ->where(fn (Builder $query) => $query
                    ->where('connections.connection_number', 'ilike', $like)
                    ->orWhere('connections.zone', 'ilike', $like)
                    ->orWhere('connections.address', 'ilike', $like))));
    }
}
