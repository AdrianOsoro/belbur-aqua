<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    protected $fillable = [
        'customer_number',
        'name',
        'phone',
        'status',
        'legacy_customer_id',
    ];
}