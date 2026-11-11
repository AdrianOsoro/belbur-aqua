<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $customer_id
 * @property string $body
 * @property bool $pinned
 * @property int $created_by
 * @property Carbon|null $created_at
 */
class CustomerNote extends Model
{
    protected $fillable = ['customer_id', 'body', 'pinned', 'created_by'];

    protected function casts(): array
    {
        return ['pinned' => 'boolean'];
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
