<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Database\Factories\MeterInstallationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $installed_at
 * @property Carbon|null $removed_at
 * @property numeric-string $initial_reading
 * @property Carbon|null $initial_reading_on the date an imported opening reading was read (null: fitted in the app)
 * @property numeric-string|null $final_reading
 */
class MeterInstallation extends Model
{
    /** @use HasFactory<MeterInstallationFactory> */
    use HasFactory, LogsActivity;

    protected $fillable = [
        'connection_id',
        'meter_id',
        'installed_at',
        'initial_reading',
        'initial_reading_on',
        'removed_at',
        'final_reading',
        'removal_reason',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'installed_at' => 'date',
            'removed_at' => 'date',
            'initial_reading_on' => 'date',
            'initial_reading' => 'decimal:4',
            'final_reading' => 'decimal:4',
        ];
    }

    /** @return BelongsTo<Connection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
    }

    /** @return BelongsTo<Meter, $this> */
    public function meter(): BelongsTo
    {
        return $this->belongsTo(Meter::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<MeterReading, $this> */
    public function readings(): HasMany
    {
        return $this->hasMany(MeterReading::class);
    }

    /** @return HasMany<CutoverEvent, $this> */
    public function cutoverEvents(): HasMany
    {
        return $this->hasMany(CutoverEvent::class);
    }
}
