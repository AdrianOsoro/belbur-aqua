<?php

namespace App\Models;

use App\Imports\Customers\Concerns\ImmutableImportPlan;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $plan_id
 * @property string $plan_hash
 * @property int $approved_by
 * @property string $reason
 * @property bool $acknowledged
 * @property CarbonImmutable $approved_at
 * @property CarbonImmutable $expires_at
 */
class CustomerServiceImportApproval extends Model
{
    use HasUuids, ImmutableImportPlan;

    protected $guarded = [];

    /** @return Attribute<CarbonImmutable, mixed> */
    protected function approvedAt(): Attribute
    {
        return Attribute::make(set: fn ($value) => empty($value) ? $value : $this->asDateTime($value)->format('Y-m-d H:i:sP'))->withoutObjectCaching();
    }

    /** @return Attribute<CarbonImmutable, mixed> */
    protected function expiresAt(): Attribute
    {
        return Attribute::make(set: fn ($value) => empty($value) ? $value : $this->asDateTime($value)->format('Y-m-d H:i:sP'))->withoutObjectCaching();
    }

    protected function casts(): array
    {
        return ['approved_by' => 'integer', 'reason' => 'encrypted', 'acknowledged' => 'boolean', 'approved_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
