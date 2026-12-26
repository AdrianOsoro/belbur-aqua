<?php

namespace App\Sms;

use App\Queries\CollectionsWorklist;
use App\Services\AccountService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The groups of customers an administrator can message at once. Always active customers only. */
final class MessageAudience
{
    public const AUDIENCES = [
        'all' => 'All active customers',
        'zone' => 'Customers in a zone',
        'owing' => 'Customers owing at least an amount',
        'due_disconnection' => 'Customers due for disconnection',
    ];

    /** Customers ticked on the Customers page; only offered when some were chosen there. */
    public const SELECTED = 'selected';

    public const MAX_SELECTED = 1000;

    public function __construct(private AccountService $accounts, private CollectionsWorklist $worklist) {}

    /**
     * Customer ids in the group, announcements opt-outs removed.
     *
     * @param  array{zone?: string|null, min_balance?: string|null, customer_ids?: list<int>}  $options
     */
    public function query(string $audience, array $options = []): Builder
    {
        $customers = DB::table('customers')->where('customers.status', 'ACTIVE')->where('customers.sms_opt_out', false)->select('customers.id');
        match ($audience) {
            'all' => null,
            'zone' => filled($options['zone'] ?? null)
                ? $customers->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('connections')
                    ->whereColumn('connections.customer_id', 'customers.id')->where('connections.status', 'ACTIVE')->where('connections.zone', $options['zone']))
                : throw ValidationException::withMessages(['zone' => 'Choose a zone.']),
            'owing' => is_numeric($options['min_balance'] ?? null) && (float) $options['min_balance'] > 0
                ? $customers->joinSub($this->accounts->balanceQuery(), 'balances', 'balances.customer_id', '=', 'customers.id')
                    ->where('balances.balance', '>=', (string) $options['min_balance'])
                : throw ValidationException::withMessages(['minBalance' => 'Enter an amount above zero.']),
            'due_disconnection' => $customers->whereIn('customers.id', DB::query()->fromSub($this->worklist->dueForDisconnection(), 'due')->select('due.id')),
            self::SELECTED => ($ids = self::selectedIds($options)) !== []
                ? $customers->whereIntegerInRaw('customers.id', $ids)
                : throw ValidationException::withMessages(['audience' => 'Choose at least one customer on the Customers page.']),
            default => throw ValidationException::withMessages(['audience' => 'Choose who to message.']),
        };

        return $customers;
    }

    /**
     * How many would receive it, how many are left out for having no usable mobile number, and how many of those
     * receiving it also get it on a second phone (one more text each).
     *
     * @param  array{zone?: string|null, min_balance?: string|null, customer_ids?: list<int>}  $options
     * @return array{recipients: int, without_phone: int, second_phones: int, shared_phone: int}
     */
    public function count(string $audience, array $options = []): array
    {
        $ids = $this->query($audience, $options);
        // The same rule as sending (PhoneNumber::kenyan): a landline or a short number was counted and then skipped.
        $customers = DB::table('customers')->whereIn('id', $ids)->get(['phone', 'alt_phone']);
        $reachable = $customers->filter(fn (object $c) => PhoneNumber::kenyan($c->phone) !== null);
        // (The same rule as Messenger::queueSecondPhone.)
        $second = $reachable->filter(fn (object $c) => ($alt = PhoneNumber::kenyan($c->alt_phone)) !== null && $alt !== PhoneNumber::kenyan($c->phone))->count();
        // Customers whose phone another customer in the group also has (SendSmsCampaign texts it once if the same).
        $shared = $reachable->count() - $reachable->map(fn (object $c) => PhoneNumber::kenyan($c->phone))->unique()->count();

        return ['recipients' => $reachable->count(), 'without_phone' => $customers->count() - $reachable->count(), 'second_phones' => $second, 'shared_phone' => $shared];
    }

    /** @param  array{zone?: string|null, min_balance?: string|null, customer_ids?: list<int>}  $options */
    public function label(string $audience, array $options = []): string
    {
        return match ($audience) {
            'zone' => 'Customers in '.($options['zone'] ?? ''),
            'owing' => 'Customers owing KES '.number_format((float) ($options['min_balance'] ?? 0), 2).' or more',
            self::SELECTED => count(self::selectedIds($options)).' chosen customers',
            default => self::AUDIENCES[$audience] ?? $audience,
        };
    }

    /**
     * @param  array{customer_ids?: mixed}  $options
     * @return list<int>
     */
    public static function selectedIds(array $options): array
    {
        $ids = is_array($options['customer_ids'] ?? null) ? $options['customer_ids'] : [];

        return array_slice(array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id) => $id > 0))), 0, self::MAX_SELECTED);
    }
}
