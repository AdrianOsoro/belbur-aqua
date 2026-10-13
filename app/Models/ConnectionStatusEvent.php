<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $effective_date
 * @property numeric-string|null $reconnection_fee
 */
class ConnectionStatusEvent extends Model
{
    protected $fillable = [
        'connection_id',
        'event_type',
        'effective_date',
        'reason',
        'reconnection_fee',
        'notes',
        'created_by',
        'operation_key',
        'operation_payload_hash',
    ];

    protected function casts(): array
    {
        return [
            'effective_date' => 'date',
            'reconnection_fee' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Connection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(
            Connection::class
        );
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
