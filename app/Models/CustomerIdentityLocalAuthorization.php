<?php

namespace App\Models;

use App\Imports\Customers\Concerns\ImmutableImportPlan;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property int $authorized_by
 * @property 'local' $environment
 * @property 'belbur_aqua_dev' $database_name
 * @property string $database_oid
 * @property '127.0.0.1'|'::1' $server_address
 * @property int<1, 65535> $server_port
 * @property bool $enabled
 * @property string|null $backup_manifest
 * @property string|null $backup_sha256
 * @property string|null $verification_hash
 * @property string|null $source_checksum
 * @property string|null $pilot_selection_hash
 * @property CarbonImmutable $issued_at
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class CustomerIdentityLocalAuthorization extends Model
{
    use HasUuids, ImmutableImportPlan;

    protected $guarded = [];

    /** @return Attribute<CarbonImmutable, mixed> */
    protected function issuedAt(): Attribute
    {
        // Explicit offsets keep authorization instants independent of the PostgreSQL session timezone.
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
            'authorized_by' => 'integer',
            'server_port' => 'integer',
            'enabled' => 'boolean',
            'issued_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
