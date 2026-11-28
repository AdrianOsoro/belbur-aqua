<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use App\Support\CustomerNumber;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string|null $customer_number
 * @property string|null $previous_customer_number the CUS- number from before five-digit numbers, still matched on M-Pesa
 */
class Customer extends Model
{
    /** @use HasFactory<CustomerFactory> */
    use HasFactory, LogsActivity;

    protected function casts(): array
    {
        return ['sms_opt_out' => 'boolean'];
    }

    protected $fillable = [
        'customer_number',
        'name',
        'phone',
        'status',
        'legacy_customer_id',
        'sms_opt_out',
        'kind',
        'id_number',
        'kra_pin',
        'alt_phone',
        'email',
        'landlord_name',
        'landlord_phone',
    ];

    protected static function booted(): void
    {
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

            // Five digits with a check digit (CustomerNumber). The sequence never repeats, but a number typed
            // in by hand earlier could match, so skip any already taken.
            do {
                $customerNumber = CustomerNumber::next();
            } while (
                static::where('customer_number', $customerNumber)->exists()
            );

            $customer->customer_number = $customerNumber;
        });
    }

    /** @return HasMany<Connection, $this> */
    public function connections(): HasMany
    {
        return $this->hasMany(Connection::class);
    }

    /** @return HasMany<CutoverEvent, $this> */
    public function cutoverEvents(): HasMany
    {
        return $this->hasMany(CutoverEvent::class);
    }

    /** @return HasMany<AccountAdjustment, $this> */
    public function accountAdjustments(): HasMany
    {
        return $this->hasMany(
            AccountAdjustment::class
        );
    }
}
