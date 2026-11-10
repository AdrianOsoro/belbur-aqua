<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property int $entry_id @property int $revision_number @property int $decided_by @property string $decision @property string $reason @property string $decision_hash */
class HistoricalFinancialEntryReviewDecision extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['revision_number' => 'integer'];
    }

    /** @return BelongsTo<HistoricalFinancialEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(HistoricalFinancialEntry::class, 'entry_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
