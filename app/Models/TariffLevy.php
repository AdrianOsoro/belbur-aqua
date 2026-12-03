<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A levy on a tariff (the billing engine, part 2): a percentage of each bill's water charge, as its own line.
 *
 * @property int $id
 * @property int $tariff_schedule_id
 * @property string $name
 * @property numeric-string $percent
 * @property int $position
 */
class TariffLevy extends Model
{
    protected $fillable = ['tariff_schedule_id', 'name', 'percent', 'position'];

    protected function casts(): array
    {
        return ['percent' => 'decimal:4', 'position' => 'integer'];
    }

    /** @return BelongsTo<TariffSchedule, $this> */
    public function tariff(): BelongsTo
    {
        return $this->belongsTo(TariffSchedule::class, 'tariff_schedule_id');
    }
}
