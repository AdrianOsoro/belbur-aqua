<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MeterInstallation extends Model
{
    //
    public function readings(): HasMany
    {
        return $this->hasMany(MeterReading::class);
    }
}
