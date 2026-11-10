<?php

namespace App\Models;

use App\Imports\Customers\Concerns\ImmutableImportPlan;
use Illuminate\Database\Eloquent\Model;

class CustomerServiceImportOutcome extends Model
{
    use ImmutableImportPlan;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['item_id' => 'integer', 'connection_id' => 'integer', 'meter_id' => 'integer', 'installation_id' => 'integer', 'status_event_ids' => 'array', 'actor_id' => 'integer', 'recorded_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
