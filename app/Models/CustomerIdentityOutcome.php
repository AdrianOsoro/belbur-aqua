<?php

namespace App\Models;

use App\Imports\Customers\Concerns\ImmutableImportPlan;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $run_id
 * @property int $run_item_id
 * @property string $approval_id
 * @property string|null $binding_id
 * @property int|null $customer_id
 * @property 'CREATED'|'IDENTICAL_RETRY'|'CONFLICT'|'SKIPPED' $outcome
 * @property string $code
 * @property int $actor_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class CustomerIdentityOutcome extends Model
{
    use ImmutableImportPlan;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'run_item_id' => 'integer',
            'customer_id' => 'integer',
            'actor_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
