<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property string $batch_id @property int $sequence_number @property int $actor_id @property string $event_type @property array<string,mixed> $metadata @property string|null $previous_hash @property string $event_hash */
class HistoricalFinancialAuditEvent extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['sequence_number' => 'integer', 'metadata' => 'array', 'recorded_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<CustomerImportBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(CustomerImportBatch::class, 'batch_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
