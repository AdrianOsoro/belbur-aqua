<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property numeric-string $water_arrears
 * @property numeric-string $fee_outstanding
 * @property bool $allow_water_arrears
 * @property bool $allow_unpaid_fee
 * @property Carbon $approved_at
 */
class ReconnectionApproval extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    /** @return BelongsTo<User, $this> */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return BelongsTo<ReconnectionRequest, $this> */
    public function reconnectionRequest(): BelongsTo
    {
        return $this->belongsTo(ReconnectionRequest::class);
    }

    protected function casts(): array
    {
        return [
            'water_arrears' => 'decimal:2', 'fee_outstanding' => 'decimal:2',
            'allow_water_arrears' => 'boolean', 'allow_unpaid_fee' => 'boolean',
            'approved_at' => 'datetime',
        ];
    }
}
