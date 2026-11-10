<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $period
 * @property string $status
 * @property Carbon|null $closed_at
 * @property int|null $closed_by
 * @property array<string, mixed>|null $summary
 */
class BillingPeriod extends Model
{
    protected $fillable = ['period', 'status', 'closed_at', 'closed_by', 'summary'];

    protected function casts(): array
    {
        return ['period' => 'date', 'closed_at' => 'datetime', 'summary' => 'array'];
    }

    public function isClosed(): bool
    {
        return $this->status === 'CLOSED';
    }

    /** @return BelongsTo<User, $this> */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /** @return HasMany<BillingPeriodEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(BillingPeriodEvent::class)->orderByDesc('id');
    }
}
