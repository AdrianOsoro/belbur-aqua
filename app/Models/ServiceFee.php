<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ServiceFee extends Model
{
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

    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(ServiceFeePayment::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'created_by'
        );
    }
}