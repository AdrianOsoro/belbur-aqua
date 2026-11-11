<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An administrator's decision that a data issue is acceptable (for example, a meter on order).
 *
 * @property string $check_key
 * @property string $record_id
 * @property string $reason
 * @property int $acknowledged_by
 */
class DataHealthAcknowledgement extends Model
{
    protected $fillable = ['check_key', 'record_id', 'reason', 'acknowledged_by'];

    /** @return BelongsTo<User, $this> */
    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }
}
