<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property string $batch_id @property int $revision_number @property int $generated_by @property string $source_manifest_hash @property array<string,mixed> $report @property string $report_hash */
class HistoricalFinancialReconciliationReport extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['revision_number' => 'integer', 'report' => 'encrypted:array'];
    }

    /** @return BelongsTo<CustomerImportBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(CustomerImportBatch::class, 'batch_id');
    }

    /** @return BelongsTo<User, $this> */
    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }
}
