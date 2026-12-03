<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property numeric-string $amount
 * @property Carbon $adjustment_date
 * @property string|null $operation_key
 * @property string|null $operation_payload_hash
 * @property int|null $undoes_adjustment_id the hand-typed debit this credit undoes
 * @property int|null $waives_service_fee_id the new-service fee this credit waives
 * @property int|null $bill_id the bill an early payment discount was earned on
 * @property int|null $earned_by_payment_id the payment that completed that bill in time
 */
class AccountAdjustment extends Model
{
    protected $fillable = [
        'customer_id',
        'connection_id',
        'type',
        'amount',
        'adjustment_date',
        'reference',
        'reason',
        'created_by',
        'operation_key',
        'operation_payload_hash',
        'category',
        'refund_method',
        'bill_id',
        'earned_by_payment_id',
    ];

    /** An early payment discount (credit), and its taking back (debit) when the payment that earned it is reversed. */
    public const EARLY_DISCOUNT = 'EARLY_DISCOUNT';

    public const EARLY_DISCOUNT_BACK = 'EARLY_DISCOUNT_BACK';

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'adjustment_date' => 'date',
        ];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(
            Customer::class
        );
    }

    /** @return BelongsTo<Connection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(
            Connection::class
        );
    }

    /** @return HasMany<PaymentAllocation, $this> */
    public function paymentAllocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class, 'account_adjustment_id');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'created_by'
        );
    }
}
