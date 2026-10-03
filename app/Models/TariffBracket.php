<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TariffBracket extends Model
{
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

    public function tariffSchedule(): BelongsTo
    {
        return $this->belongsTo(TariffSchedule::class);
    }
}