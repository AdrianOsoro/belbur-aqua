<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TariffSchedule extends Model
{
    protected $fillable = [
        'name',
        'effective_from',
        'effective_to',
        'standing_fee',
        'due_days',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'effective_to' => 'date',
            'standing_fee' => 'decimal:2',
            'due_days' => 'integer',
        ];
    }

    public function brackets(): HasMany
    {
        return $this->hasMany(TariffBracket::class);
    }
}
