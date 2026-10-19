<?php

namespace App\Models;

use App\Imports\Customers\Concerns\ImmutableImportPlan;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $run_id
 * @property string $batch_id
 * @property int $actor_id
 * @property string $event_type
 * @property array<string,mixed> $metadata
 */
class CustomerImportEvent extends Model
{
    use ImmutableImportPlan;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['metadata' => 'array'];
    }
}
