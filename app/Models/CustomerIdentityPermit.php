<?php

namespace App\Models;

use App\Imports\Customers\Concerns\ImmutableImportPlan;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $approval_id
 * @property string $authorization_id
 * @property 'PILOT'|'REMAINDER' $purpose
 * @property list<positive-int> $item_ids
 * @property string $selection_hash
 * @property array<string, mixed> $baseline
 * @property string $baseline_hash
 * @property string|null $pilot_reconciliation_id
 * @property int $approved_by
 * @property CarbonImmutable $approved_at
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class CustomerIdentityPermit extends Model
{
    use HasUuids, ImmutableImportPlan;

    protected $guarded = [];

    protected $hidden = ['baseline'];

    /** @return Attribute<CarbonImmutable, mixed> */
    protected function approvedAt(): Attribute
    {
        // Explicit offsets keep permit instants independent of the PostgreSQL session timezone.
        return Attribute::make(set: fn ($value) => empty($value) ? $value : $this->asDateTime($value)->format('Y-m-d H:i:sP'))->withoutObjectCaching();
    }

    /** @return Attribute<CarbonImmutable, mixed> */
    protected function expiresAt(): Attribute
    {
        return Attribute::make(set: fn ($value) => empty($value) ? $value : $this->asDateTime($value)->format('Y-m-d H:i:sP'))->withoutObjectCaching();
    }

    protected function casts(): array
    {
        return [
            'item_ids' => 'array',
            'baseline' => 'encrypted:array',
            'approved_by' => 'integer',
            'approved_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
