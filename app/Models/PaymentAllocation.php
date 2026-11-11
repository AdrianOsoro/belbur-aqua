<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property numeric-string $amount
 */
class PaymentAllocation extends Model
{
    protected $fillable = [
        'payment_id',
        'bill_id',
        'reconnection_request_id',
        'account_adjustment_id',
        'service_fee_id',
        'amount',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /** @return BelongsTo<Bill, $this> */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    /** @return BelongsTo<ReconnectionRequest, $this> */
    public function reconnectionRequest(): BelongsTo
    {
        return $this->belongsTo(ReconnectionRequest::class);
    }

    /** @return BelongsTo<AccountAdjustment, $this> */
    public function accountAdjustment(): BelongsTo
    {
        return $this->belongsTo(AccountAdjustment::class);
    }

    /** @return BelongsTo<ServiceFee, $this> */
    public function serviceFee(): BelongsTo
    {
        return $this->belongsTo(ServiceFee::class);
    }

    /** @return HasMany<PaymentAllocationAdjustment, $this> */
    public function adjustments(): HasMany
    {
        return $this->hasMany(
            PaymentAllocationAdjustment::class
        );
    }
}
