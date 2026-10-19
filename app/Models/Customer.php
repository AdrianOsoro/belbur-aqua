<?php

namespace App\Models;

use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** @property bool $migration_hold */
class Customer extends Model
{
    /** @use HasFactory<CustomerFactory> */
    use HasFactory;

    protected $fillable = [
        'customer_number',
        'name',
        'phone',
        'status',
        'legacy_customer_id',
    ];

    protected function casts(): array
    {
        return ['migration_hold' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::updating(function (Customer $customer): void {
            if ($customer->getRawOriginal('migration_hold') && $customer->isDirty('migration_hold') && ! $customer->migration_hold) {
                throw ValidationException::withMessages(['customer' => 'Migration hold release is unavailable in Stage A.1.']);
            }
        });

        static::creating(function (Customer $customer) {

            /*
             * Preserve an explicitly supplied number.
             *
             * This is useful later when importing historical
             * customer data from Excel.
             */
            if (filled($customer->customer_number)) {
                return;
            }

            do {
                $customerNumber =
                    'CUS-'.Str::upper(
                        Str::random(8)
                    );

            } while (
                static::where(
                    'customer_number',
                    $customerNumber
                )->exists()
            );

            $customer->customer_number =
                $customerNumber;
        });
    }

    /** @return HasMany<Connection, $this> */
    public function connections(): HasMany
    {
        return $this->hasMany(Connection::class);
    }

    /** @return HasMany<AccountAdjustment, $this> */
    public function accountAdjustments(): HasMany
    {
        return $this->hasMany(
            AccountAdjustment::class
        );
    }
}
