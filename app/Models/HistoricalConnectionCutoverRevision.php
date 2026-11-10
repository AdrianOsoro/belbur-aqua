<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property string $batch_id @property int $connection_id @property int $revision_number @property int $edited_by @property string $reason @property string $opening_reading @property string $reading_date @property bool $billing_eligible @property string $cutover_hash */
class HistoricalConnectionCutoverRevision extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['revision_number' => 'integer', 'opening_reading' => 'decimal:4', 'reading_date' => 'date:Y-m-d', 'billing_eligible' => 'boolean'];
    }

    /** @return BelongsTo<CustomerImportBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(CustomerImportBatch::class, 'batch_id');
    }

    /** @return BelongsTo<Connection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
    }

    /** @return BelongsTo<User, $this> */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }
}
