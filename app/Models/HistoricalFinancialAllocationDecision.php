<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property int $receipt_entry_id @property int|null $target_entry_id @property int $revision_number @property int $decided_by @property string $decision @property string|null $amount @property string $reason @property string $decision_hash */
class HistoricalFinancialAllocationDecision extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['revision_number' => 'integer', 'amount' => 'decimal:2'];
    }

    /** @return BelongsTo<HistoricalFinancialEntry, $this> */
    public function receipt(): BelongsTo
    {
        return $this->belongsTo(HistoricalFinancialEntry::class, 'receipt_entry_id');
    }

    /** @return BelongsTo<HistoricalFinancialEntry, $this> */
    public function target(): BelongsTo
    {
        return $this->belongsTo(HistoricalFinancialEntry::class, 'target_entry_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
