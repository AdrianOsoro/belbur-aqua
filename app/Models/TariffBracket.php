<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property numeric-string $min_consumption
 * @property numeric-string|null $max_consumption
 * @property numeric-string $rate_per_m3
 */
class TariffBracket extends Model
{
    use LogsActivity;

    protected $fillable = [
        'tariff_schedule_id',
        'min_consumption',
        'max_consumption',
        'rate_per_m3',
    ];

    protected function casts(): array
    {
        return [
            'min_consumption' => 'decimal:4',
            'max_consumption' => 'decimal:4',
            'rate_per_m3' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<TariffSchedule, $this> */
    public function tariffSchedule(): BelongsTo
    {
        return $this->belongsTo(TariffSchedule::class);
    }
}
