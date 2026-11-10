<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $action
 * @property string|null $reason
 * @property array<string, mixed>|null $summary
 * @property int $acted_by
 * @property Carbon $created_at
 */
class BillingPeriodEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['billing_period_id', 'action', 'reason', 'summary', 'acted_by'];

    protected function casts(): array
    {
        return ['summary' => 'array', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function actedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acted_by');
    }
}
