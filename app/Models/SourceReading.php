<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A source meter's cumulative reading for one month.
 *
 * @property int $id
 * @property int $source_meter_id
 * @property Carbon $period
 * @property numeric-string $reading_value
 * @property Carbon $read_on
 * @property int $recorded_by
 * @property string|null $notes
 * @property numeric-string|null $original_value
 * @property int|null $corrected_by
 * @property Carbon|null $corrected_at
 * @property string|null $correction_reason
 */
class SourceReading extends Model
{
    // Every change in the activity log, with its value before and after: a reading corrected twice kept only the
    // first value and the latest correction (review item 16).
    use LogsActivity;

    protected $fillable = [
        'source_meter_id', 'period', 'reading_value', 'read_on', 'recorded_by', 'notes',
        'original_value', 'corrected_by', 'corrected_at', 'correction_reason', 'photo_path',
    ];

    protected function casts(): array
    {
        return ['period' => 'date', 'read_on' => 'date', 'corrected_at' => 'datetime'];
    }

    /** "EXTRACTION 2026-10" in the activity log. */
    public function activityLabel(): ?string
    {
        return ($this->meter->code ?? 'Source meter').' '.$this->period->format('Y-m');
    }

    /** @return BelongsTo<SourceMeter, $this> */
    public function meter(): BelongsTo
    {
        return $this->belongsTo(SourceMeter::class, 'source_meter_id');
    }

    /** @return BelongsTo<User, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** @return BelongsTo<User, $this> */
    public function correctedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'corrected_by');
    }
}
