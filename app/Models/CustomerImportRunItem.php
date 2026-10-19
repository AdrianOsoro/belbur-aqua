<?php

namespace App\Models;

use App\Imports\Customers\Concerns\ImmutableImportPlan;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $run_id
 * @property string $batch_id
 * @property int $source_row_id
 * @property int $source_row
 * @property string|null $legacy_customer_id
 * @property string $identity_readiness
 * @property string $identity_fingerprint
 * @property string $payload_hash
 * @property string|null $operation_key
 * @property array{CustomerID:?string,Name:?string,Phone:?string,customer_status:string,migration_hold:bool} $identity_payload
 * @property list<array{code:string,field:string,message:string,severity:string}> $issues
 * @property string $service_category
 * @property string $execution_state
 */
class CustomerImportRunItem extends Model
{
    use ImmutableImportPlan;

    protected $guarded = [];

    protected $hidden = ['identity_payload'];

    protected function casts(): array
    {
        return ['identity_payload' => 'encrypted:array', 'issues' => 'array', 'source_row' => 'integer', 'source_row_id' => 'integer'];
    }
}
