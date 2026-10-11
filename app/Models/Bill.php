<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Bill extends Model
{
    protected $fillable = [
        'bill_number',
        'connection_id',
        'meter_reading_id',
        'tariff_schedule_id',
        'billing_period',
        'previous_reading',
        'current_reading',
        'consumption',
        'rate_per_m3',
        'consumption_charge',
        'standing_fee',
        'total_charges',
        'due_date',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'billing_period' => 'date',
            'due_date' => 'date',
            'previous_reading' => 'decimal:4',
            'current_reading' => 'decimal:4',
            'consumption' => 'decimal:4',
            'rate_per_m3' => 'decimal:2',
            'consumption_charge' => 'decimal:2',
            'standing_fee' => 'decimal:2',
            'total_charges' => 'decimal:2',
        ];
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(BillRevision::class);
    }

    public function paymentAllocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
    }

    public function meterReading(): BelongsTo
    {
        return $this->belongsTo(MeterReading::class);
    }

    public function tariffSchedule(): BelongsTo
    {
        return $this->belongsTo(TariffSchedule::class);
    }
}
