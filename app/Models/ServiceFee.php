<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use App\Services\AccountSettlementService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property numeric-string $standard_fee
 * @property numeric-string $piping_fee
 * @property Carbon $assessed_at
 */
class ServiceFee extends Model
{
    use LogsActivity;

    protected $fillable = [
        'connection_id',
        'standard_fee',
        'piping_fee',
        'assessed_at',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'standard_fee' => 'decimal:2',
            'piping_fee' => 'decimal:2',
            'assessed_at' => 'date',
        ];
    }

    /** Waived (application closed before installation): settled by a linked credit, takes no more payments. */
    public function isWaived(): bool
    {
        return AccountAdjustment::query()->where('reference', AccountSettlementService::WAIVE_PREFIX.$this->id)->exists();
    }

    /** @return BelongsTo<Connection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
    }

    /**
     * Receipts applied to this fee (fee payments are ordinary payments allocated here).
     *
     * @return HasMany<PaymentAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    /** @return BelongsToMany<Payment, $this> */
    public function payments(): BelongsToMany
    {
        return $this->belongsToMany(Payment::class, 'payment_allocations')->withPivot('amount');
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
