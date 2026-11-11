<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A requested import of an uploaded customer file, run in the background. Its id is the run_id
 * of the customer_import_results rows the import writes.
 *
 * @property string $id
 * @property string $batch_id
 * @property string $status
 * @property int $total_rows
 * @property array{created: int, service_added: int, skipped: int, failed: int}|null $counts
 * @property string|null $error
 * @property int $requested_by
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 */
class CustomerImportTask extends Model
{
    use HasUuids;

    public const QUEUED = 'QUEUED';

    public const RUNNING = 'RUNNING';

    public const FINISHED = 'FINISHED';

    public const FAILED = 'FAILED';

    public const ACTIVE = [self::QUEUED, self::RUNNING];

    protected $fillable = ['batch_id', 'status', 'total_rows', 'counts', 'error', 'requested_by', 'started_at', 'finished_at'];

    protected function casts(): array
    {
        return [
            'total_rows' => 'integer',
            'counts' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    /** @return BelongsTo<CustomerImportBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(CustomerImportBatch::class, 'batch_id');
    }
}
