<?php

namespace App\Queries;

use App\Models\Customer;
use App\Models\CutoverEvent;
use Illuminate\Database\Eloquent\Builder;

/**
 * Customers imported from the Sheet whose opening balance the go-live checklist never confirmed: the app has no
 * opening balance for them, so any balance it works out is wrong (24 Dec 2026: nine such customers after go-live,
 * among them three in credit who would have been texted that they owe).
 *
 * The same test as data health's "Go-live steps not done" (GoLiveIncomplete), so the dashboard, the texts and the
 * nightly check never disagree. Texts that quote a balance wait for it (Messenger, CustomerNotifications).
 */
final class UnconfirmedOpeningBalances
{
    /** @return Builder<Customer> */
    public static function query(): Builder
    {
        return Customer::query()->whereNotNull('legacy_customer_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('cutover_events as e')
                ->whereColumn('e.customer_id', 'customers.id')->where('e.type', CutoverEvent::OPENING_BALANCE));
    }

    public static function has(?int $customerId): bool
    {
        return $customerId !== null && self::query()->whereKey($customerId)->exists();
    }
}
