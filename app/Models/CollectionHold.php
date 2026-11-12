<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $until
 * @property Carbon|null $released_at
 */
class CollectionHold extends Model
{
    protected $fillable = ['customer_id', 'until', 'reason', 'created_by', 'released_at', 'released_by'];

    protected function casts(): array
    {
        return ['until' => 'date', 'released_at' => 'datetime'];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
