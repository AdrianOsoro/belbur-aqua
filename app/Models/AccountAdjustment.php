<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountAdjustment extends Model
{
    protected $fillable = [
        'customer_id',
        'connection_id',
        'type',
        'amount',
        'adjustment_date',
        'reference',
        'reason',
        'created_by',
        'operation_key',
        'operation_payload_hash',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'adjustment_date' => 'date',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(
            Customer::class
        );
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
