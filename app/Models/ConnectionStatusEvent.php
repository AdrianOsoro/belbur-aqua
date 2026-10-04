<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
    ];

    protected function casts(): array
    {
        return [
            'effective_date' => 'date',
            'reconnection_fee' => 'decimal:2',
        ];
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(
            Connection::class
        );
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'created_by'
        );
    }
}