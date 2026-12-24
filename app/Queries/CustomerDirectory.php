<?php

namespace App\Queries;

use App\Health\Checks\Issues\EstimatedReading;
use App\Models\SmsMessage;
use App\Models\Zone;
use App\Services\AccountService;
use App\Sms\Messenger;
use App\Sms\PhoneNumber;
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

    /** Shortcut filters for customers needing attention (see flagged()). */
    public const FLAGS = ['due_disconnection', 'no_phone', 'estimated', 'broken_plan'];

    /** @return LengthAwarePaginator<int, object> */
    public function paginate(
        string $search = '',
        string $customerStatus = 'ACTIVE',
        string $connectionStatus = 'ALL',
        string $balance = 'ALL',
        string $sort = 'NAME',
        int $perPage = 50,
        string $pageName = 'customersPage',
        string $zone = '',
        string $flag = '',
    ): LengthAwarePaginator {
        [$directory, $needsBalances] = $this->filtered($search, $customerStatus, $connectionStatus, $balance, $sort, $zone, $flag);
        $page = $directory->paginate(perPage: $perPage, pageName: $pageName);
        if (! $needsBalances) {
            $this->attachBalances($page->getCollection());
        }

        return $page;
    }

    /**
     * Every customer id of a filtered, sorted list, in order (for Previous / Next on a customer's page
     * and exports). Ids only, so it stays light for a few thousand customers.
     *
     * @param  array<string, string>  $filters  search, status, connection, balance, sort, zone, flag
     * @return list<int>
     */
    public function ids(array $filters): array
    {
        [$directory] = $this->filtered(
            (string) ($filters['search'] ?? ''), (string) ($filters['status'] ?? 'ACTIVE'), (string) ($filters['connection'] ?? 'ALL'),
            (string) ($filters['balance'] ?? 'ALL'), (string) ($filters['sort'] ?? 'NAME'), (string) ($filters['zone'] ?? ''), (string) ($filters['flag'] ?? ''),
        );

        return array_values(array_map('intval', $directory->pluck('id')->all()));
    }

    /**
     * Every row of a filtered list with its balance, in chunks, for a CSV export.
     *
     * @param  array<string, string>  $filters  as for ids()
     * @param  list<int>|null  $onlyIds  limit to these customers
     * @return \Generator<int, \stdClass>
     */
    public function export(array $filters, ?array $onlyIds = null): \Generator
    {
        [$directory, $hasBalances] = $this->filtered(
            (string) ($filters['search'] ?? ''), (string) ($filters['status'] ?? 'ACTIVE'), (string) ($filters['connection'] ?? 'ALL'),
            (string) ($filters['balance'] ?? 'ALL'), (string) ($filters['sort'] ?? 'NAME'), (string) ($filters['zone'] ?? ''), (string) ($filters['flag'] ?? ''),
        );
        if ($onlyIds !== null) {
            $directory->whereIntegerInRaw('id', $onlyIds);
        }
        // A page of 500 at a time, in the list's own order (every sort ends with the id, so pages are stable): get()
        // then chunk() loaded the whole directory before the first line went out.
        for ($page = 1; ($chunk = (clone $directory)->forPage($page, 500)->get())->isNotEmpty(); $page++) {
            $rows = $hasBalances ? $chunk : $this->attachBalances($chunk->values());
            $payments = $this->lastPayments($rows->pluck('id')->map(fn ($id) => (int) $id)->all());
            foreach ($rows as $row) {
                $row->last_payment = $payments->get($row->id);
                yield $row;
            }
        }
    }

    /**
     * @return array{0: Builder, 1: bool} the ordered directory query, and whether it already carries balances
     */
    private function filtered(string $search, string $customerStatus, string $connectionStatus, string $balance, string $sort, string $zone, string $flag): array
    {
        $balance = in_array($balance, self::BALANCE_FILTERS, true) ? $balance : 'ALL';
        $sort = in_array($sort, self::SORTS, true) ? $sort : 'NAME';
        $needsBalances = $balance !== 'ALL' || in_array($sort, ['BALANCE_HIGH', 'BALANCE_LOW'], true);
        $customers = $this->rows(withBalances: $needsBalances);

        if ($customerStatus !== 'ALL' && in_array($customerStatus, self::CUSTOMER_STATUSES, true)) {
            $customers->where('customers.status', $customerStatus);
        }
        if (($search = trim($search)) !== '') {
            $this->search($customers, $search);
        }
        if ($connectionStatus !== 'ALL' && in_array($connectionStatus, self::CONNECTION_FILTERS, true)) {
            $customers->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('connections')
                ->whereColumn('connections.customer_id', 'customers.id')
                ->where('connections.status', $connectionStatus));
        }
        if (($zone = trim($zone)) !== '') {
            $customers->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('connections')
                ->whereColumn('connections.customer_id', 'customers.id')->where('connections.zone', $zone));
        }
        if (in_array($flag, self::FLAGS, true)) {
            $customers->whereIn('customers.id', $this->flagged($flag));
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
            'BALANCE_HIGH' => $directory->orderByDesc('account_balance')->orderBy('name')->orderBy('id'),
            'BALANCE_LOW' => $directory->orderBy('account_balance')->orderBy('name')->orderBy('id'),
            'NEWEST' => $directory->orderByDesc('created_at')->orderBy('name')->orderBy('id'),
            default => $directory->orderByRaw('LOWER(name) ASC')->orderBy('id'),
        };

        return [$directory, $needsBalances];
    }

    /** @return list<string> every zone a connection is in, for the zone filter */
    public function zones(): array
    {
        return Zone::names();
    }

    /**
     * How many active customers each needs-attention shortcut would show.
     *
     * @return array<string, int>
     */
    public function attention(): array
    {
        return collect(self::FLAGS)->mapWithKeys(fn (string $flag) => [$flag => DB::table('customers')
            ->where('status', 'ACTIVE')->whereIn('id', $this->flagged($flag))->count()])->all();
    }

    /**
     * Customers whose number is on file but does not work: the latest text to that same number failed for good
     * (not a mobile number, blacklisted, unknown to the network). Correcting the number takes them off at once.
     */
    public static function failedPhones(): Builder
    {
        return DB::table('sms_messages as m')->select('m.customer_id')
            ->join('customers as c', 'c.id', '=', 'm.customer_id')
            ->whereRaw('m.id = (SELECT MAX(x.id) FROM sms_messages x WHERE x.customer_id = m.customer_id AND x.phone IS NOT NULL AND x.copy_of_id IS NULL)')
            ->whereRaw("RIGHT(REGEXP_REPLACE(m.phone, '[^0-9]', '', 'g'), 9) = RIGHT(REGEXP_REPLACE(COALESCE(c.phone, ''), '[^0-9]', '', 'g'), 9)")
            ->where('m.status', SmsMessage::FAILED)
            ->whereNot(fn ($q) => Messenger::whereRetryableFailure($q, 'm.error', 'm.status'));
    }

    /** Customer ids for a needs-attention shortcut. */
    public function flagged(string $flag): Builder
    {
        return match ($flag) {
            'due_disconnection' => DB::query()->fromSub(app(CollectionsWorklist::class)->dueForDisconnection(), 'due')->select('due.id'),
            'no_phone' => DB::table('customers')->select('id')
                ->where(fn ($q) => $q->whereRaw("LENGTH(REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', '', 'g')) < 9")
                    ->orWhereIn('id', self::failedPhones())),
            'estimated' => DB::query()->fromSub(app(EstimatedReading::class)->query(), 'estimated')->select('estimated.customer_id'),
            'broken_plan' => DB::table('payment_arrangements')->select('customer_id')->where('status', 'BROKEN')->where('ended_at', '>=', now()->subDays(7)),
            default => DB::table('customers')->select('id')->whereRaw('1 = 0'),
        };
    }

    /**
     * The latest payment of each customer on a page, keyed by customer id.
     *
     * @param  array<int, int>  $customerIds
     * @return Collection<int, \stdClass>
     */
    public function lastPayments(array $customerIds): Collection
    {
        if ($customerIds === []) {
            return collect();
        }

        return DB::table('payments')->whereIntegerInRaw('customer_id', $customerIds)->whereNull('reversed_at')
            ->selectRaw('DISTINCT ON (customer_id) customer_id, amount, paid_at')
            ->orderBy('customer_id')->orderByDesc('paid_at')->orderByDesc('id')
            ->get()->keyBy('customer_id');
    }

    /**
     * Directory-wide figures for active customers (not just the current page).
     *
     * @return array{total: int, inactive: int, connected: int, disconnected: int, owing: int, credit: int, total_outstanding: string, total_credit: string}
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
            COALESCE(SUM(account_balance) FILTER (WHERE status = 'ACTIVE' AND account_balance > 0), 0) AS total_outstanding,
            COALESCE(-SUM(account_balance) FILTER (WHERE status = 'ACTIVE' AND account_balance < 0), 0) AS total_credit
        ")->first();

        return [
            'total' => (int) $stats->total,
            'inactive' => (int) $stats->inactive,
            'connected' => (int) $stats->connected,
            'disconnected' => (int) $stats->disconnected,
            'owing' => (int) $stats->owing,
            'credit' => (int) $stats->credit,
            'total_outstanding' => Decimal::normalize((string) $stats->total_outstanding),
            'total_credit' => Decimal::normalize((string) $stats->total_credit),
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
            ->selectRaw("STRING_AGG(DISTINCT NULLIF(TRIM(zone), ''), ', ') AS zones")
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
            ->selectRaw('COALESCE(connection_stats.pending_connections_count, 0) AS pending_connections_count')
            ->addSelect('connection_stats.zones');
    }

    /** Matches customer name, number (or the CUS- number it replaced), phone or meter number, or any of the customer's connection number, zone or address. */
    private function search(Builder $customers, string $search): void
    {
        $like = '%'.addcslashes($search, '%_\\').'%';
        $customers->where(fn (Builder $query) => $query
            ->where('customers.name', 'ilike', $like)
            ->orWhere('customers.customer_number', 'ilike', $like)
            ->orWhere('customers.previous_customer_number', 'ilike', $like)
            ->orWhere('customers.phone', 'ilike', $like)
            ->when(PhoneNumber::searchDigits($search), fn (Builder $query, string $digits) => $query
                ->orWhereRaw("REGEXP_REPLACE(COALESCE(customers.phone, ''), '[^0-9]', '', 'g') LIKE ?", ['%'.$digits.'%']))
            ->orWhereExists(fn (Builder $query) => $query->selectRaw('1')->from('connections')
                ->whereColumn('connections.customer_id', 'customers.id')
                ->where(fn (Builder $query) => $query
                    ->where('connections.connection_number', 'ilike', $like)
                    ->orWhere('connections.zone', 'ilike', $like)
                    ->orWhere('connections.address', 'ilike', $like)))
            // Any meter ever fitted to one of the customer's connections: staff often have only the number on the
            // meter (from the agent, a photo or a complaint), and searching it found nobody.
            ->orWhereExists(fn (Builder $query) => $query->selectRaw('1')->from('meter_installations')
                ->join('connections', 'connections.id', '=', 'meter_installations.connection_id')
                ->join('meters', 'meters.id', '=', 'meter_installations.meter_id')
                ->whereColumn('connections.customer_id', 'customers.id')
                ->where('meters.meter_number', 'ilike', $like)));
    }
}
