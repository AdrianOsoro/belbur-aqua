<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $kind
 * @property string $cause
 * @property list<string> $zones
 * @property Carbon $starts_at
 * @property Carbon|null $expected_end_at
 * @property Carbon|null $ended_at
 * @property Carbon|null $called_off_at planned work that never happened (ended_at is then its start: no hours without water)
 * @property bool|null $notify_restored whether customers are to be texted that supply is back (set on ending)
 */
class ServiceInterruption extends Model
{
    protected $fillable = ['kind', 'cause', 'zones', 'starts_at', 'expected_end_at', 'ended_at', 'notify', 'notice_sent_at', 'restored_sent_at', 'notify_restored', 'called_off_at', 'created_by', 'ended_by'];

    protected function casts(): array
    {
        return ['zones' => 'array', 'starts_at' => 'datetime', 'expected_end_at' => 'datetime', 'ended_at' => 'datetime', 'notify' => 'boolean', 'notify_restored' => 'boolean', 'notice_sent_at' => 'datetime', 'restored_sent_at' => 'datetime', 'called_off_at' => 'datetime'];
    }

    // timestamptz columns need an explicit offset (see FINANCIAL-SAFETY.md).
    /** @return Attribute<Carbon, mixed> */
    protected function startsAt(): Attribute
    {
        return $this->withOffset();
    }

    /** @return Attribute<Carbon|null, mixed> */
    protected function expectedEndAt(): Attribute
    {
        return $this->withOffset();
    }

    /** @return Attribute<Carbon|null, mixed> */
    protected function endedAt(): Attribute
    {
        return $this->withOffset();
    }

    /** @return Attribute<Carbon|null, mixed> */
    protected function calledOffAt(): Attribute
    {
        return $this->withOffset();
    }

    /** @return Attribute<mixed, mixed> */
    private function withOffset(): Attribute
    {
        return Attribute::make(
            set: fn ($value) => empty($value) ? $value : $this->asDateTime($value)->format('Y-m-d H:i:sP'),
        )->withoutObjectCaching();
    }

    /**
     * Not yet ended (current or upcoming).
     *
     * @param  Builder<self>  $query
     */
    public function scopeUnresolved(Builder $query): void
    {
        $query->whereNull('ended_at');
    }

    public function zonesLabel(): string
    {
        return $this->zones === [] ? 'the whole network' : implode(', ', $this->zones);
    }

    public function affects(?string $zone): bool
    {
        return $this->zones === [] || ($zone !== null && in_array($zone, $this->zones, true));
    }

    public function hasStarted(): bool
    {
        return $this->starts_at->lessThanOrEqualTo(now());
    }

    /** Hours without water (to now while it continues). */
    public function hours(): float
    {
        $end = $this->ended_at ?? now();

        return max(0, round($this->starts_at->diffInMinutes($end) / 60, 1));
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
