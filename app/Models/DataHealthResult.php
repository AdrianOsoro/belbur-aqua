<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $run_id
 * @property string $check_key
 * @property int $finding_count
 * @property int $new_count
 * @property int $duration_ms
 * @property string|null $error
 */
class DataHealthResult extends Model
{
    public $timestamps = false;

    protected $fillable = ['run_id', 'check_key', 'finding_count', 'new_count', 'duration_ms', 'error'];

    protected function casts(): array
    {
        return ['finding_count' => 'integer', 'new_count' => 'integer', 'duration_ms' => 'integer'];
    }
}
