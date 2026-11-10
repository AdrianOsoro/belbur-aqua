<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $financial_row_id
 * @property int $revision_number
 * @property int $edited_by
 * @property string $reason
 * @property array<string,?string> $proposed_values
 * @property array<string,string> $proposed_types
 * @property string $revision_hash
 */
class CustomerImportFinancialRowRevision extends Model
{
    protected $fillable = [
        'financial_row_id', 'revision_number', 'edited_by', 'reason',
        'proposed_values', 'proposed_types', 'revision_hash',
    ];

    protected $hidden = ['proposed_values', 'proposed_types'];

    protected function casts(): array
    {
        return [
            'revision_number' => 'integer',
            'proposed_values' => 'encrypted:array',
            'proposed_types' => 'encrypted:array',
        ];
    }

    /** @return BelongsTo<CustomerImportFinancialRow, $this> */
    public function financialRow(): BelongsTo
    {
        return $this->belongsTo(CustomerImportFinancialRow::class, 'financial_row_id');
    }

    /** @return BelongsTo<User, $this> */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }
}
