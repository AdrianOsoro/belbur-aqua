<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MeterInstallation extends Model
{
    protected $fillable = [
        'connection_id',
        'meter_id',
        'installed_at',
        'initial_reading',
        'removed_at',
        'final_reading',
        'removal_reason',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'installed_at' => 'date',
            'removed_at' => 'date',
            'initial_reading' => 'decimal:4',
            'final_reading' => 'decimal:4',
        ];
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
    }

    public function meter(): BelongsTo
    {
        return $this->belongsTo(Meter::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function readings(): HasMany
    {
        return $this->hasMany(MeterReading::class);
    }
}