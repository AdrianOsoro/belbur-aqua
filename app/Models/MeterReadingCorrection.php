<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MeterReadingCorrection extends Model
{
    protected $fillable = [
        'meter_reading_id',
        'previous_value',
        'corrected_value',
        'reason',
        'corrected_by',
    ];

    protected function casts(): array
    {
        return [
            'previous_value' => 'decimal:4',

            'corrected_value' => 'decimal:4',
        ];
    }

    public function billRevisions(): HasMany
    {
        return $this->hasMany(BillRevision::class);
    }

    public function meterReading(): BelongsTo
    {
        return $this->belongsTo(
            MeterReading::class
        );
    }

    public function correctedBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'corrected_by'
        );
    }
}
