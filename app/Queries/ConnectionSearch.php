<?php

namespace App\Queries;

use App\Models\Connection;
use App\Models\Meter;
use App\Models\User;
use App\Sms\PhoneNumber;
use App\Support\Staff;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** Find connections by connection number, zone, customer name/number/phone and optionally meter number. */
final class ConnectionSearch
{
    /** Searches shorter than this return nothing when a term is required. */
    public const MIN_LENGTH = 2;

    /**
     * A connection this member of staff may open on the reading screen, or null. A meter agent opens only an
     * active one: their search lists no others, and a link or crafted request for another is refused too (a
     * link to a disconnected one used to open its form). An administrator opens any, to record a final bill.
     * With $withActiveMeter, only a connection with a meter fitted now.
     */
    public function forReading(int $connectionId, ?User $user, bool $withActiveMeter = false): ?Connection
    {
        $connection = Connection::query()
            ->when($withActiveMeter, fn (Builder $query) => $query->whereHas('meterInstallations', fn (Builder $installations) => $installations->whereNull('removed_at')))
            ->when(! Staff::permits($user, 'manage'), fn (Builder $query) => $query->where('status', 'ACTIVE'))
            ->find($connectionId);

        return $connection instanceof Connection ? $connection : null;
    }

    /**
     * @param  list<string>  $with
     * @return Collection<int, Connection>
     */
    public function find(
        string $term,
        ?string $status = null,
        int $limit = 50,
        array $with = ['customer'],
        bool $matchMeters = false,
        bool $requireTerm = false,
    ): Collection {
        $term = trim($term);
        $searching = mb_strlen($term) >= self::MIN_LENGTH;
        if (! $searching && $requireTerm) {
            return new Collection;
        }

        $query = Connection::query()->with($with)->orderBy('connection_number')->limit($limit);
        if ($status !== null) {
            $query->where('status', $status);
        }
        if ($searching) {
            $like = '%'.addcslashes($term, '%_\\').'%';
            $query->where(fn (Builder $query) => $query
                ->where('connection_number', 'ilike', $like)
                ->orWhere('zone', 'ilike', $like)
                ->orWhereHas('customer', fn (Builder $query) => $query
                    ->where('name', 'ilike', $like)
                    ->orWhere('customer_number', 'ilike', $like)
                    ->orWhere('previous_customer_number', 'ilike', $like)
                    ->orWhere('phone', 'ilike', $like)
                    ->when(PhoneNumber::searchDigits($term), fn (Builder $query, string $digits) => $query
                        ->orWhereRaw("REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', '', 'g') LIKE ?", ['%'.$digits.'%'])))
                ->when($matchMeters, fn (Builder $query) => $query
                    ->orWhereHas('meterInstallations.meter', fn (Builder $query) => $query->where('meter_number', 'ilike', $like)
                        ->orWhere('meter_number', 'ilike', '%'.addcslashes(Meter::clean($term), '%_\\').'%'))));
        }

        return $query->get();
    }
}
