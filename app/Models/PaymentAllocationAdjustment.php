<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property numeric-string $previous_amount
 * @property numeric-string $new_amount
 */
class PaymentAllocationAdjustment extends Model
{
    protected $fillable = [
        'payment_allocation_id',
        'previous_amount',
        'new_amount',
        'reason',
        'adjusted_by',
    ];

    protected function casts(): array
    {
        return [
            'previous_amount' => 'decimal:2',
            'new_amount' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<PaymentAllocation, $this> */
    public function paymentAllocation(): BelongsTo
    {
        return $this->belongsTo(
            PaymentAllocation::class
        );
    }

    /** @return BelongsTo<User, $this> */
    public function adjustedBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'adjusted_by'
        );
    }
}
