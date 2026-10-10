<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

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


    protected static function booted(): void
    {
        static::creating(function (Connection $connection) {

            /*
             * Preserve an explicitly supplied number.
             *
             * This allows historical connection numbers to be
             * retained during future data imports.
             */
            if (filled($connection->connection_number)) {
                return;
            }


            do {
                $connectionNumber =
                    'CON-' . Str::upper(
                        Str::random(8)
                    );

            } while (
                static::where(
                    'connection_number',
                    $connectionNumber
                )->exists()
            );


            $connection->connection_number =
                $connectionNumber;
        });
    }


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