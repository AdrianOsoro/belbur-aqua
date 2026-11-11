<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property numeric-string $amount
 * @property Carbon $paid_at
 * @property string|null $operation_key
 * @property string|null $operation_payload_hash
 */
class Payment extends Model
{
    /** Accepted receipt methods for water and service-fee payments. */
    public const METHODS = ['MPESA', 'CASH', 'BANK', 'OTHER'];

    /** How each method is written on screen. */
    public const METHOD_LABELS = ['MPESA' => 'M-Pesa', 'CASH' => 'Cash', 'BANK' => 'Bank', 'OTHER' => 'Other'];

    public static function methodLabel(?string $method): string
    {
        return self::METHOD_LABELS[(string) $method] ?? ucfirst(strtolower((string) $method));
    }

    protected $fillable = [
        'payment_number',
        'customer_id',
        'connection_id',
        'amount',
        'method',
        'transaction_reference',
        'paid_at',
        'recorded_by',
        'notes',
        'operation_key',
        'operation_payload_hash',
        'reference_shared',
    ];

    protected function casts(): array
    {
        return [
            'reference_shared' => 'boolean',
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
        ];
    }

    /** @return Attribute<Carbon, mixed> */
    protected function paidAt(): Attribute
    {
        // timestamptz needs an explicit offset; other timestamp columns keep their usual format.
        return Attribute::make(
            set: fn ($value) => empty($value) ? $value : $this->asDateTime($value)->format('Y-m-d H:i:sP'),
        )->withoutObjectCaching();
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<Connection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
    }

    /** @return BelongsTo<User, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** @return HasMany<PaymentAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }
}
