<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property numeric-string $fee_amount
 * @property Carbon $assessed_at
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $cancelled_at
 */
class ReconnectionRequest extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'fee_amount' => 'decimal:2', 'assessed_at' => 'date', 'confirmed_at' => 'datetime', 'cancelled_at' => 'datetime',
            'disconnection_event_id' => 'integer', 'status_event_id' => 'integer',
        ];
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

    /** @return HasMany<PaymentAllocation, $this> */
    public function paymentAllocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    /** @return HasMany<ReconnectionApproval, $this> */
    public function approvals(): HasMany
    {
        return $this->hasMany(ReconnectionApproval::class);
    }

    /** @return HasOne<ReconnectionApproval, $this> */
    public function latestApproval(): HasOne
    {
        return $this->hasOne(ReconnectionApproval::class)->latestOfMany();
    }
}
