<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property numeric-string $previous_value
 * @property numeric-string $corrected_value
 */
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

    /** @return HasMany<BillRevision, $this> */
    public function billRevisions(): HasMany
    {
        return $this->hasMany(BillRevision::class);
    }

    /** @return BelongsTo<MeterReading, $this> */
    public function meterReading(): BelongsTo
    {
        return $this->belongsTo(
            MeterReading::class
        );
    }

    /** @return BelongsTo<User, $this> */
    public function correctedBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'corrected_by'
        );
    }
}
