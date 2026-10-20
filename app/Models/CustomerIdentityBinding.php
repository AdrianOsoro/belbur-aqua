<?php

namespace App\Models;

use App\Imports\Customers\Concerns\ImmutableImportPlan;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Authoritative success provenance; only the gated A.2a executor creates a binding.
 * A.1 planning never inserts or updates this evidence.
 *
 * @property string $id
 * @property string $run_id
 * @property string $approval_id
 * @property int $run_item_id
 * @property string $operation_key
 * @property string $source_system
 * @property string $legacy_customer_id
 * @property string $identity_fingerprint
 * @property string $payload_hash
 * @property int $customer_id
 * @property string|null $customer_number
 */
class CustomerIdentityBinding extends Model
{
    use HasUuids, ImmutableImportPlan;

    protected $guarded = [];

    /** @return Attribute<CarbonImmutable, mixed> */
    protected function appliedAt(): Attribute
    {
        return Attribute::make(set: fn ($value) => empty($value) ? $value : $this->asDateTime($value)->format('Y-m-d H:i:sP'))->withoutObjectCaching();
    }

    protected function casts(): array
    {
        return ['applied_at' => 'immutable_datetime'];
    }
}
