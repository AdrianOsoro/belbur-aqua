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

    public function __construct(private AccountService $accounts, private CollectionsWorklist $worklist) {}

    /**
     * Customer ids in the group, announcements opt-outs removed.
     *
     * @param  array{zone?: string|null, min_balance?: string|null}  $options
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
            default => throw ValidationException::withMessages(['audience' => 'Choose who to message.']),
        };

        return $customers;
    }

    /**
     * How many would receive it, and how many are left out for having no usable mobile number.
     *
     * @param  array{zone?: string|null, min_balance?: string|null}  $options
     * @return array{recipients: int, without_phone: int}
     */
    public function count(string $audience, array $options = []): array
    {
        $ids = $this->query($audience, $options);
        $row = DB::table('customers')->whereIn('id', $ids)
            ->selectRaw("COUNT(*) FILTER (WHERE LENGTH(REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', '', 'g')) >= 9) AS reachable, COUNT(*) AS total")->first();

        return ['recipients' => (int) $row->reachable, 'without_phone' => (int) $row->total - (int) $row->reachable];
    }

    /** @param  array{zone?: string|null, min_balance?: string|null}  $options */
    public function label(string $audience, array $options = []): string
    {
        return match ($audience) {
            'zone' => 'Customers in '.($options['zone'] ?? ''),
            'owing' => 'Customers owing KES '.number_format((float) ($options['min_balance'] ?? 0), 2).' or more',
            default => self::AUDIENCES[$audience] ?? $audience,
        };
    }
}
