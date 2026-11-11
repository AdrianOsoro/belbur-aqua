<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $run_id
 * @property string $check_key
 * @property string $record_id
 * @property string|null $reference
 * @property int|null $customer_id
 * @property string|null $customer_name
 * @property int|null $reading_id
 * @property string|null $details
 * @property string|null $expected
 * @property string|null $actual
 * @property Carbon $first_seen_at
 */
class DataHealthFinding extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['first_seen_at' => 'datetime', 'customer_id' => 'integer', 'reading_id' => 'integer'];
    }
}
