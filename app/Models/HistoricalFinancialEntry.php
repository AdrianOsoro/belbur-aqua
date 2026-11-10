<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** @property int $id @property string $batch_id @property int $source_financial_row_id @property int|null $customer_id @property string|null $legacy_customer_id @property string $source_sheet @property int $source_row @property string $entry_type @property string $review_status @property string $source_key @property string $source_fingerprint @property array<string,mixed> $source_evidence @property array<string,mixed> $reviewed_evidence @property string|null $effective_date @property string|null $billing_period @property string|null $amount @property string|null $currency */
class HistoricalFinancialEntry extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'source_row' => 'integer',
            'source_evidence' => 'encrypted:array',
            'reviewed_evidence' => 'encrypted:array',
            'effective_date' => 'date:Y-m-d',
            'billing_period' => 'date:Y-m-d',
        ];
    }

    /** @return BelongsTo<CustomerImportBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(CustomerImportBatch::class, 'batch_id');
    }

    /** @return BelongsTo<CustomerImportFinancialRow, $this> */
    public function sourceRow(): BelongsTo
    {
        return $this->belongsTo(CustomerImportFinancialRow::class, 'source_financial_row_id');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return HasMany<HistoricalFinancialAllocationDecision, $this> */
    public function allocationDecisions(): HasMany
    {
        return $this->hasMany(HistoricalFinancialAllocationDecision::class, 'receipt_entry_id')->orderBy('revision_number');
    }

    /** @return HasMany<HistoricalFinancialEntryReviewDecision, $this> */
    public function reviewDecisions(): HasMany
    {
        return $this->hasMany(HistoricalFinancialEntryReviewDecision::class, 'entry_id')->orderBy('revision_number');
    }
}
