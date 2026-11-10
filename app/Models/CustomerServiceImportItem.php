<?php

namespace App\Models;

use App\Imports\Customers\Concerns\ImmutableImportPlan;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $plan_id
 * @property string $run_id
 * @property int $run_item_id
 * @property array{run_item_id:int,source_row_id:int,source_row:int,customer_id:int|null,binding_id:string|null,readiness:'READY'|'REVIEW_REQUIRED'|'BLOCKED',payload:array{connection_date:string,meter_number:string,initial_reading:string,connection_status:string,zone:?string,address:?string,disconnection:?array{date:string,reason:?string,notes:?string},reconnection:?array{date:string,notes:?string}}|null,issues:list<array{code:string,field:string,message:string,severity:string}>} $planned_payload
 * @property string $payload_hash
 */
class CustomerServiceImportItem extends Model
{
    use ImmutableImportPlan;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['planned_payload' => 'array', 'plan_id' => 'string', 'run_id' => 'string', 'run_item_id' => 'integer', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
