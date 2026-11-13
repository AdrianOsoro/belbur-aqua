<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One kind of server error and how often it happened (App\Support\SystemHealth).
 *
 * @property int $id
 * @property string $fingerprint
 * @property string $exception
 * @property string $message
 * @property string $location
 * @property string|null $url
 * @property int $occurrences
 * @property Carbon $first_seen_at
 * @property Carbon $last_seen_at
 * @property Carbon|null $resolved_at
 */
class ErrorReport extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['first_seen_at' => 'datetime', 'last_seen_at' => 'datetime', 'resolved_at' => 'datetime', 'occurrences' => 'integer'];
    }
}
