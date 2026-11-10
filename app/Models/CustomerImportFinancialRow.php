<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $batch_id
 * @property string $source_sheet
 * @property int $source_row
 * @property string $review_status
 * @property string $fingerprint
 * @property array<string,?string> $source_values
 * @property array<string,string> $source_types
 * @property array<string,?string> $normalized_values
 * @property list<string> $issues
 */
class CustomerImportFinancialRow extends Model
{
    protected $fillable = [
        'batch_id', 'source_sheet', 'source_row', 'review_status', 'fingerprint',
        'source_values', 'source_types', 'normalized_values', 'issues',
    ];

    protected $hidden = ['source_values', 'source_types', 'normalized_values'];

    protected function casts(): array
    {
        return [
            'source_row' => 'integer',
            'source_values' => 'encrypted:array',
            'source_types' => 'encrypted:array',
            'normalized_values' => 'encrypted:array',
            'issues' => 'array',
        ];
    }

    /** @return BelongsTo<CustomerImportBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(CustomerImportBatch::class, 'batch_id');
    }

    /** @return HasMany<CustomerImportFinancialRowRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(CustomerImportFinancialRowRevision::class, 'financial_row_id')->orderBy('revision_number');
    }
}
