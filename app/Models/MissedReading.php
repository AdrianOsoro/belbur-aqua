<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A meter that could not be read in a month, and why.
 *
 * @property Carbon $billing_period
 * @property string $reason
 */
class MissedReading extends Model
{
    /** Reasons an agent can give, in the order offered. */
    public const REASONS = [
        'GATE_LOCKED' => 'Gate locked / nobody home',
        'METER_COVERED' => 'Meter buried or covered',
        'DIAL_UNREADABLE' => 'Dial dirty, fogged or unreadable',
        'METER_BROKEN' => 'Meter broken or stopped',
        'METER_MISSING' => 'Meter missing or tampered with',
        'DOG' => 'Dangerous dog',
        'CUSTOMER_REFUSED' => 'Customer refused access',
        'OTHER' => 'Other (explain in notes)',
    ];

    /** Reasons that mean the meter itself needs attention, not just another visit. */
    public const METER_FAULTS = ['METER_BROKEN', 'METER_MISSING'];

    /** Reasons the customer can fix; they are texted asking for access. */
    public const ACCESS_PROBLEMS = ['GATE_LOCKED', 'METER_COVERED', 'DOG', 'CUSTOMER_REFUSED'];

    /** What the "meter not reached" text asks of the customer, for each access problem (one SMS part in all). */
    public const CUSTOMER_ASKS = [
        'GATE_LOCKED' => 'The gate was locked: please let us in next time',
        'METER_COVERED' => 'It was covered: please clear it for next time',
        'DOG' => 'Please tie up your dog when we next visit',
        'CUSTOMER_REFUSED' => 'Please let us in when we next visit',
    ];

    protected $fillable = ['connection_id', 'meter_installation_id', 'billing_period', 'reason', 'notes', 'photo_path', 'reported_by'];

    protected function casts(): array
    {
        return ['billing_period' => 'date'];
    }

    public static function label(?string $reason): string
    {
        return self::REASONS[(string) $reason] ?? (string) $reason;
    }

    public function isMeterFault(): bool
    {
        return in_array($this->reason, self::METER_FAULTS, true);
    }

    /** @return BelongsTo<Connection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
    }

    /** @return BelongsTo<MeterInstallation, $this> */
    public function meterInstallation(): BelongsTo
    {
        return $this->belongsTo(MeterInstallation::class);
    }

    /** @return BelongsTo<User, $this> */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }
}
