<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use App\Support\Decimal;
use Database\Factories\TariffScheduleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property numeric-string $standing_fee
 * @property string $band_mode
 * @property numeric-string|null $minimum_charge
 * @property numeric-string|null $early_discount_percent
 * @property int|null $early_discount_days
 */
class TariffSchedule extends Model
{
    /** @use HasFactory<TariffScheduleFactory> */
    use HasFactory, LogsActivity;

    protected $fillable = [
        'name',
        'effective_from',
        'effective_to',
        'standing_fee',
        'due_days',
        'created_by',
        'category',
        'band_mode',
        'minimum_charge',
        'early_discount_percent',
        'early_discount_days',
    ];

    /** How a tariff charges its bands (BillingService::calculateForTariff). */
    public const WHOLE = 'WHOLE';

    public const STEPPED = 'STEPPED';

    /** Customer categories with their own tariff. A connection is billed on its category's tariff. */
    /**
     * A band's upper limit in words. Bands join at 0.0001 m³ steps, so a limit such as 3.9999 means
     * "under 4": shown that way rather than as 3.9999 (or as 3, which would hide that 3.5 is in this band).
     */
    public static function bandLimit(string $max): string
    {
        $max = Decimal::normalize($max, 4);
        if (str_ends_with($max, '.9999')) {
            return 'under '.Decimal::quantity(Decimal::add($max, '0.0001', 4)).' m³';
        }

        return 'up to '.Decimal::quantity($max).' m³';
    }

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
            'minimum_charge' => 'decimal:2',
            'early_discount_percent' => 'decimal:4',
            'early_discount_days' => 'integer',
        ];
    }

    /** @return HasMany<TariffBracket, $this> */
    public function brackets(): HasMany
    {
        return $this->hasMany(TariffBracket::class);
    }

    /** @return HasMany<TariffLevy, $this> its levies, in the order the bill prints them */
    public function levies(): HasMany
    {
        return $this->hasMany(TariffLevy::class)->orderBy('position');
    }
}
