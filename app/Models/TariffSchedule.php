<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property numeric-string $standing_fee
 */
class TariffSchedule extends Model
{
    use LogsActivity;

    protected $fillable = [
        'name',
        'effective_from',
        'effective_to',
        'standing_fee',
        'due_days',
        'created_by',
        'category',
    ];

    /** Customer categories with their own tariff. A connection is billed on its category's tariff. */
    public const CATEGORIES = [
        'DOMESTIC' => 'Domestic',
        'COMMERCIAL' => 'Commercial',
        'INSTITUTION' => 'Institution (school, church, clinic)',
        'KIOSK' => 'Water kiosk',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'effective_to' => 'date',
            'standing_fee' => 'decimal:2',
            'due_days' => 'integer',
        ];
    }

    /** @return HasMany<TariffBracket, $this> */
    public function brackets(): HasMany
    {
        return $this->hasMany(TariffBracket::class);
    }
}
