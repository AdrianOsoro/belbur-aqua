<?php

namespace App\Queries;

use App\Models\Connection;
use App\Models\Meter;
use App\Sms\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** Find connections by connection number, zone, customer name/number/phone and optionally meter number. */
final class ConnectionSearch
{
    /** Searches shorter than this return nothing when a term is required. */
    public const MIN_LENGTH = 2;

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
