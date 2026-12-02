<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A meter reading taken on a phone with no signal and sent later. SAVED: it made $meter_reading_id. HELD: it
 * waits for the office ($held_reason says why). DISCARDED: the office set it aside.
 *
 * @property string $uuid
 * @property int $user_id
 * @property int $connection_id
 * @property int $meter_installation_id
 * @property string $reading_value
 * @property Carbon $read_at
 * @property Carbon $received_at
 * @property string|null $notes
 * @property string|null $photo_path
 * @property bool $confirmed_high_use
 * @property string $status
 * @property string|null $held_reason
 * @property int|null $meter_reading_id
 * @property Carbon|null $resolved_at
 */
class OfflineReading extends Model
{
    public const SAVED = 'SAVED';

    public const HELD = 'HELD';

    public const DISCARDED = 'DISCARDED';

    protected $fillable = [
        'uuid', 'user_id', 'connection_id', 'meter_installation_id', 'reading_value', 'read_at', 'received_at', 'notes',
        'photo_path', 'confirmed_high_use', 'status', 'held_reason', 'meter_reading_id', 'resolved_by', 'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'reading_value' => 'decimal:4',
            'read_at' => 'immutable_datetime',
            'received_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
            'confirmed_high_use' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<Connection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
    }

    /** @return BelongsTo<MeterInstallation, $this> */
    public function installation(): BelongsTo
    {
        return $this->belongsTo(MeterInstallation::class, 'meter_installation_id');
    }

    /** @return BelongsTo<MeterReading, $this> */
    public function meterReading(): BelongsTo
    {
        return $this->belongsTo(MeterReading::class);
    }
}
