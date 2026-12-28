<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One run of the backup tool, as it reported it: a nightly database backup, or a restore check (the
 * newest backup restored into a scratch database and checked).
 *
 * @property int $id
 * @property string $kind
 * @property string $status
 * @property string $source
 * @property Carbon|null $started_at
 * @property Carbon $finished_at
 * @property int|null $size_bytes
 * @property string|null $location
 * @property string|null $detail
 * @property Carbon $created_at
 * @property Carbon|null $dismissed_at when an administrator dismissed this failure's alert
 * @property int|null $dismissed_by
 * @property-read User|null $dismisser
 */
class BackupReport extends Model
{
    public const BACKUP = 'BACKUP';

    public const RESTORE_CHECK = 'RESTORE_CHECK';

    public const OK = 'OK';

    public const FAILED = 'FAILED';

    public const UPDATED_AT = null;

    /**
     * Every column here is timestamptz: write each instant with an explicit offset so PostgreSQL never
     * reads it in its session time zone (FINANCIAL-SAFETY.md → timestamptz values).
     */
    protected $dateFormat = 'Y-m-d H:i:sP';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'finished_at' => 'datetime', 'created_at' => 'datetime', 'dismissed_at' => 'datetime', 'size_bytes' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function dismisser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dismissed_by');
    }

    public function label(): string
    {
        return $this->kind === self::BACKUP ? 'Nightly backup' : 'Restore check';
    }

    /** The newest report of this kind, optionally only successful ones. */
    public static function latestOf(string $kind, bool $okOnly = false): ?self
    {
        return self::query()->where('kind', $kind)
            ->when($okOnly, fn (Builder $q) => $q->where('status', self::OK))
            ->latest('finished_at')->latest('id')->first();
    }
}
