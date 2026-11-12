<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Database\Factories\ConnectionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * @property string|null $connected_at
 */
class Connection extends Model
{
    /** @use HasFactory<ConnectionFactory> */
    use HasFactory, LogsActivity;

    protected $fillable = [
        'connection_number',
        'customer_id',
        'zone',
        'address',
        'connected_at',
        'status',
        'tariff_category',
    ];

    protected static function booted(): void
    {
        // A zone must be on the zones list: match an existing one regardless of case and spacing, or add it.
        static::saving(function (Connection $connection) {
            if ($connection->isDirty('zone')) {
                $connection->zone = Zone::ensure($connection->zone);
            }
        });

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
                $connectionNumber
                    = 'CON-'.Str::upper(
                        Str::random(8)
                    );

            } while (
                static::where(
                    'connection_number',
                    $connectionNumber
                )->exists()
            );

            $connection->connection_number
                = $connectionNumber;
        });
    }

    /**
     * The address as directions for a person, or null when it is a placeholder left by the import
     * ("0.0", "N/A", "oo", "-"): shown on the field walk list and reading form.
     */
    public static function usableAddress(?string $address): ?string
    {
        $address = trim((string) $address);

        return $address === '' || preg_match('/\A(0+(\.0+)?|n\/?a|none|nil|null|-+|o{1,3})\z/i', $address) === 1 ? null : $address;
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return HasMany<Bill, $this> */
    public function bills(): HasMany
    {
        return $this->hasMany(Bill::class);
    }

    /** @return HasMany<MeterInstallation, $this> */
    public function meterInstallations(): HasMany
    {
        return $this->hasMany(MeterInstallation::class);
    }

    /** @return HasMany<AccountAdjustment, $this> */
    public function accountAdjustments(): HasMany
    {
        return $this->hasMany(
            AccountAdjustment::class
        );
    }

    /** @return HasOne<ServiceFee, $this> */
    public function serviceFee(): HasOne
    {
        return $this->hasOne(ServiceFee::class);
    }

    /** @return HasMany<ConnectionStatusEvent, $this> */
    public function statusEvents(): HasMany
    {
        return $this->hasMany(
            ConnectionStatusEvent::class
        );
    }

    /** @return HasOne<ConnectionStatusEvent, $this> */
    public function latestDisconnection(): HasOne
    {
        return $this->hasOne(ConnectionStatusEvent::class)->ofMany([
            'effective_date' => 'max',
            'id' => 'max',
        ], function (Builder $query): void {
            $query->where('event_type', 'DISCONNECTION');
        });
    }
}
