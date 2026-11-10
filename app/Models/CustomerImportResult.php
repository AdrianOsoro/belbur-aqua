<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $run_id
 * @property string $batch_id
 * @property int $source_row
 * @property string|null $legacy_customer_id
 * @property string $outcome
 * @property int|null $customer_id
 * @property int|null $connection_id
 * @property list<string> $messages
 * @property int $imported_by
 */
class CustomerImportResult extends Model
{
    public const CREATED = 'CREATED';

    public const SERVICE_ADDED = 'SERVICE_ADDED';

    public const SKIPPED = 'SKIPPED';

    public const FAILED = 'FAILED';

    protected $fillable = [
        'run_id', 'batch_id', 'source_row', 'legacy_customer_id', 'outcome',
        'customer_id', 'connection_id', 'messages', 'imported_by',
    ];

    protected function casts(): array
    {
        return ['source_row' => 'integer', 'messages' => 'array'];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
