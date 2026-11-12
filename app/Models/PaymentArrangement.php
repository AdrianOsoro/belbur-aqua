<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property numeric-string $total_amount
 * @property string $status
 * @property Carbon $created_at
 * @property Carbon|null $ended_at
 */
class PaymentArrangement extends Model
{
    public const ACTIVE = 'ACTIVE';

    public const COMPLETED = 'COMPLETED';

    public const BROKEN = 'BROKEN';

    public const CANCELLED = 'CANCELLED';

    protected $fillable = ['customer_id', 'total_amount', 'status', 'notes', 'created_by', 'ended_at', 'ended_by', 'end_reason'];

    protected function casts(): array
    {
        return ['total_amount' => 'decimal:2', 'ended_at' => 'datetime'];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return HasMany<PaymentArrangementInstalment, $this> */
    public function instalments(): HasMany
    {
        return $this->hasMany(PaymentArrangementInstalment::class)->orderBy('sequence');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
