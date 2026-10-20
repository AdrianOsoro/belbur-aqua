<?php

namespace App\Models;

use App\Imports\Customers\Concerns\ImmutableImportPlan;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $permit_id
 * @property int $actor_id
 * @property 'PASSED'|'FAILED'|'INCOMPLETE' $status
 * @property array{counts: array<string, int<0, max>>, hashes: array<string, string>} $report
 * @property string $report_hash
 * @property CarbonImmutable $recorded_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class CustomerIdentityReconciliation extends Model
{
    use HasUuids, ImmutableImportPlan;

    protected $guarded = [];

    /** @return Attribute<CarbonImmutable, mixed> */
    protected function recordedAt(): Attribute
    {
        // Explicit offsets keep reconciliation instants independent of the PostgreSQL session timezone.
        return Attribute::make(set: fn ($value) => empty($value) ? $value : $this->asDateTime($value)->format('Y-m-d H:i:sP'))->withoutObjectCaching();
    }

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
