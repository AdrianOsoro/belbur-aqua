<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Connection extends Model
{
    use HasFactory;
    
    protected $fillable = [
        'connection_number',
        'customer_id',
        'zone',
        'address',
        'connected_at',
        'status',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function bills(): HasMany
    {
        return $this->hasMany(Bill::class);
    }

    public function meterInstallations(): HasMany
    {
        return $this->hasMany(MeterInstallation::class);
    }

    public function accountAdjustments(): HasMany
    {
        return $this->hasMany(
            AccountAdjustment::class
        );
    }

    public function serviceFee(): HasOne
    {
        return $this->hasOne(ServiceFee::class);
    }

    public function statusEvents(): HasMany
    {
        return $this->hasMany(
            ConnectionStatusEvent::class
        );
    }
}