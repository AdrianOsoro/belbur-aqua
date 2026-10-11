<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MeterReading extends Model
{
    protected $fillable = [
        'meter_installation_id',
        'billing_period',
        'reading_date',
        'reading_value',
        'reading_purpose',
        'recorded_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'billing_period' => 'date',
            'reading_date' => 'date',
            'reading_value' => 'decimal:4',
        ];
    }

    public function meterInstallation(): BelongsTo
    {
        return $this->belongsTo(MeterInstallation::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function bill(): HasOne
    {
    return $this->hasOne(Bill::class);
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(
            MeterReadingCorrection::class
        );
    }   
}
