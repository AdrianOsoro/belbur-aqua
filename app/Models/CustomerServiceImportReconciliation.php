<?php

namespace App\Models;

use App\Imports\Customers\Concerns\ImmutableImportPlan;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $approval_id
 * @property string $plan_id
 * @property int $actor_id
 * @property 'PASSED'|'FAILED'|'INCOMPLETE' $status
 * @property array<string, mixed> $report
 * @property string $report_hash
 * @property CarbonImmutable $recorded_at
 */
class CustomerServiceImportReconciliation extends Model
{
    use HasUuids, ImmutableImportPlan;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'actor_id' => 'integer',
            'report' => 'array',
            'recorded_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
