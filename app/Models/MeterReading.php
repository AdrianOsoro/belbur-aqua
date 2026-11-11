<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $billing_period
 * @property Carbon $reading_date
 * @property numeric-string $reading_value
 * @property string|null $operational_context
 */
class MeterReading extends Model
{
    protected $fillable = [
        'meter_installation_id',
        'billing_period',
        'reading_date',
        'reading_value',
        'reading_purpose',
        'operational_context',
        'recorded_by',
        'notes',
        'photo_path',
        'is_estimated',
        'estimate_basis',
    ];

    protected function casts(): array
    {
        return [
            'billing_period' => 'date',
            'reading_date' => 'date',
            'reading_value' => 'decimal:4',
            'is_estimated' => 'boolean',
        ];
    }

    /** @return BelongsTo<MeterInstallation, $this> */
    public function meterInstallation(): BelongsTo
    {
        return $this->belongsTo(MeterInstallation::class);
    }

    /** @return BelongsTo<User, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** @return HasOne<Bill, $this> */
    public function bill(): HasOne
    {
        return $this->hasOne(Bill::class);
    }

    /** @return HasMany<MeterReadingCorrection, $this> */
    public function corrections(): HasMany
    {
        return $this->hasMany(
            MeterReadingCorrection::class
        );
    }
}
