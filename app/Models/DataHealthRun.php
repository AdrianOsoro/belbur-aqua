<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A scan of every data health check.
 *
 * @property int $id
 * @property string $status
 * @property int|null $requested_by
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property string|null $error
 * @property Carbon|null $created_at
 */
class DataHealthRun extends Model
{
    public const QUEUED = 'QUEUED';

    public const RUNNING = 'RUNNING';

    public const FINISHED = 'FINISHED';

    public const FAILED = 'FAILED';

    protected $fillable = ['status', 'requested_by', 'started_at', 'finished_at', 'error'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function isActive(): bool
    {
        return in_array($this->status, [self::QUEUED, self::RUNNING], true);
    }

    /** @return HasMany<DataHealthResult, $this> */
    public function results(): HasMany
    {
        return $this->hasMany(DataHealthResult::class, 'run_id');
    }

    /** @return HasMany<DataHealthFinding, $this> */
    public function findings(): HasMany
    {
        return $this->hasMany(DataHealthFinding::class, 'run_id');
    }

    public static function latestFinished(): ?self
    {
        return self::query()->where('status', self::FINISHED)->latest('id')->first();
    }
}
