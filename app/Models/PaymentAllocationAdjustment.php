<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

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
}
