<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Customer extends Model
{
    use HasFactory;
    
    protected $fillable = [
        'customer_number',
        'name',
        'phone',
        'status',
        'legacy_customer_id',
    ];

    public function connections(): HasMany
    {
        return $this->hasMany(Connection::class);
    }

    public function accountAdjustments(): HasMany
    {
        return $this->hasMany(
            AccountAdjustment::class
        );
    }
}