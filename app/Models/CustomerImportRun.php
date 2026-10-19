<?php

namespace App\Models;

use App\Imports\Customers\Concerns\ImmutableImportPlan;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $batch_id
 * @property string $stage
 * @property string $status
 * @property bool $execution_enabled
 * @property bool $database_checked
 * @property string $source_system
 * @property string $policy_version
 * @property string $source_checksum
 * @property string $source_manifest_hash
 * @property string $plan_hash
 * @property string $proposed_customer_status
 * @property int $created_by
 * @property array{total:int,ready:int,review_required:int,blocked:int,source_ready:int} $summary
 */
class CustomerImportRun extends Model
{
    use HasUuids, ImmutableImportPlan;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['summary' => 'array', 'execution_enabled' => 'boolean', 'database_checked' => 'boolean'];
    }

    /** @return HasMany<CustomerImportRunItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(CustomerImportRunItem::class, 'run_id');
    }

    /** @return HasMany<CustomerImportEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(CustomerImportEvent::class, 'run_id');
    }
}
