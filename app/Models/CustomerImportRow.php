<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $batch_id
 * @property int $source_row
 * @property string $category
 * @property string|null $legacy_customer_id
 * @property string $fingerprint
 * @property array<string,?string> $source_values
 * @property array<string,string> $source_types
 * @property array<string,?string> $normalized_values
 * @property list<array{code:string,field:string,message:string,severity:string}> $issues
 */
class CustomerImportRow extends Model
{
    protected $fillable = [
        'batch_id', 'source_row', 'category', 'legacy_customer_id', 'fingerprint',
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
}
