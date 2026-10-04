<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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


    public function paymentAllocation(): BelongsTo
    {
        return $this->belongsTo(
            PaymentAllocation::class
        );
    }


    public function adjustedBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'adjusted_by'
        );
    }
}