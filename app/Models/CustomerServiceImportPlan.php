<?php

namespace App\Models;

use App\Imports\Customers\Concerns\ImmutableImportPlan;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $run_id
 * @property string $batch_id
 * @property string $plan_hash
 * @property array<string, mixed> $planned_payload
 * @property int $planned_by
 * @property CarbonImmutable $planned_at
 */
class CustomerServiceImportPlan extends Model
{
    use HasUuids, ImmutableImportPlan;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['planned_payload' => 'array', 'planned_by' => 'integer', 'planned_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return HasMany<CustomerServiceImportItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(CustomerServiceImportItem::class, 'plan_id');
    }

    /** @return HasMany<CustomerServiceImportApproval, $this> */
    public function approvals(): HasMany
    {
        return $this->hasMany(CustomerServiceImportApproval::class, 'plan_id');
    }
}
