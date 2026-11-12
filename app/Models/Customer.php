<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property string|null $customer_number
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

            do {
                $customerNumber = 'CUS-'.Str::upper(Str::random(8));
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
