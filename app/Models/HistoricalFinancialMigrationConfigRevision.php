<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property string $batch_id @property int $revision_number @property int $edited_by @property string $reason @property array<string,mixed> $field_mappings @property string $config_hash */
class HistoricalFinancialMigrationConfigRevision extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['final_legacy_billing_month' => 'date:Y-m-d', 'first_belbur_billing_month' => 'date:Y-m-d', 'cutover_effective_date' => 'date:Y-m-d', 'field_mappings' => 'array'];
    }

    /** @return BelongsTo<CustomerImportBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(CustomerImportBatch::class, 'batch_id');
    }

    /** @return BelongsTo<User, $this> */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }
}
