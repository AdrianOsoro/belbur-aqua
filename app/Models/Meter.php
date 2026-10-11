<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Meter extends Model
{
    protected $fillable = [
        'meter_number',
        'status',
        'notes',
    ];

    /** @return HasMany<MeterInstallation, $this> */
    public function installations(): HasMany
    {
        return $this->hasMany(MeterInstallation::class);
    }
}
