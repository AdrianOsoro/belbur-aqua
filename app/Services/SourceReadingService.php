<?php

namespace App\Services;

use App\Models\SourceMeter;
use App\Models\SourceReading;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Records the monthly readings of the scheme's own meters. Readings are cumulative, so a month's
 * reading may never be lower than an earlier month's or higher than a later month's.
 */
final class SourceReadingService
{
    /**
     * More than three times a meter's usual month (and at least this many m³ more) asks for a second look: a
     * borehole reading with one digit too many (238,821 for 23,882) saved "216,714 m³ used", and the next
     * month's true reading was then refused as lower.
     */
    public const UNUSUAL_FACTOR = 3;

    public const UNUSUAL_MIN_EXTRA = 10;

    /**
     * Run every check recordMonth() makes, without saving: the screen asks before it opens its confirmation,
     * so a reading lower than last month's is refused there, not after "Save readings".
     *
     * @param  array<string, string|null>  $values
     */
    public function check(array $values, CarbonInterface $period, CarbonInterface $readOn): void
    {
        $period = CarbonImmutable::parse($period->toDateString())->startOfMonth();
        foreach (SourceMeter::query()->whereIn('code', array_keys(array_filter($values, fn ($v) => $v !== null && trim($v) !== '')))->get() as $meter) {
            $field = "values.{$meter->code}";
            $value = $this->value((string) $values[$meter->code], $field);
            $this->assertInstalled($meter, $period, $field, $readOn);
            if ($meter->readings()->whereDate('period', $period->toDateString())->exists()) {
                throw ValidationException::withMessages([$field => "{$meter->name} already has a reading for {$period->format('F Y')}. An administrator can correct it."]);
            }
            $this->assertInSequence($meter, $period, $value, null, $field, $readOn);
        }
    }

    /**
     * The meters whose water this month would be unusually high: meter code => the sentence to show.
     *
     * @param  array<string, string|null>  $values
     * @return array<string, string>
     */
    public function unusual(array $values, CarbonInterface $period): array
    {
        $period = CarbonImmutable::parse($period->toDateString())->startOfMonth();
        $found = [];
        foreach (SourceMeter::query()->whereIn('code', array_keys(array_filter($values, fn ($v) => $v !== null && is_numeric(trim($v)))))->orderBy('sort_order')->get() as $meter) {
            $usual = $this->usualVolume($meter, $period);
            $before = $meter->readings()->whereDate('period', '<', $period->toDateString())->orderByDesc('period')->value('reading_value') ?? $meter->opening_reading;
            $used = Decimal::subtract(Decimal::normalize(trim((string) $values[$meter->code]), 4), (string) $before, 4);
            if ($usual !== null && Decimal::compare($usual, '0', 4) > 0
                && Decimal::compare($used, Decimal::multiply($usual, (string) self::UNUSUAL_FACTOR, 4), 4) > 0
                && Decimal::compare(Decimal::subtract($used, $usual, 4), (string) self::UNUSUAL_MIN_EXTRA, 4) >= 0) {
                $found[$meter->code] = "{$meter->name}: ".Decimal::quantity($used).' m³ this month is more than three times its usual '.Decimal::format($usual, 0).' m³.';
            }
        }

        return $found;
    }

    /**
     * A meter's usual month: the average of its last three monthly volumes before $period, each between
     * readings a month apart. Not the first reading of a meter with no opening reading (its lifetime count).
     */
    public function usualVolume(SourceMeter $meter, CarbonInterface $period): ?string
    {
        $readings = $meter->readings()->whereDate('period', '<', CarbonImmutable::parse($period->toDateString())->startOfMonth()->toDateString())->orderBy('period')->get();
        $volumes = [];
        $previous = null;
        foreach ($readings as $reading) {
            if ($previous !== null && (int) round(CarbonImmutable::parse($previous->period->toDateString())->diffInMonths($reading->period->toDateString())) === 1) {
                $volumes[] = Decimal::subtract((string) $reading->reading_value, (string) $previous->reading_value, 4);
            }
            $previous = $reading;
        }
        $last = array_slice($volumes, -3);
        if ($last === []) {
            return null;
        }

        return Decimal::normalize(bcdiv(array_reduce($last, fn (string $sum, string $v) => Decimal::add($sum, $v, 4), '0'), (string) count($last), 4), 4);
    }

    /**
     * Record one month's readings for several meters together: all are saved or none are. A reading far above
     * its meter's usual month is refused unless $checkedUnusual (see unusual()).
     *
     * @param  array<string, string|null>  $values  meter code => reading; blank meters are skipped
     * @param  array<string, string>  $photos  meter code => photo path on the reading-photos disk
     * @return Collection<int, SourceReading>
     */
    public function recordMonth(array $values, CarbonInterface $period, CarbonInterface $readOn, User $recordedBy, ?string $notes = null, array $photos = [], bool $checkedUnusual = false): Collection
    {
        $period = CarbonImmutable::parse($period->toDateString())->startOfMonth();
        // Calendar months as text: the month parsed at UTC midnight is "after" Nairobi's 1st (21:00 UTC the day
        // before), so this month's reading was refused as in the future all month.
        if ($period->format('Y-m') > BusinessDate::today()->format('Y-m')) {
            throw ValidationException::withMessages(['period' => 'The month cannot be in the future.']);
        }
        if (BusinessDate::isFuture($readOn)) {
            throw ValidationException::withMessages(['readOn' => 'The reading date cannot be in the future.']);
        }
        if ($readOn->toDateString() < $period->toDateString()) {
            throw ValidationException::withMessages(['readOn' => 'The reading date cannot be before the month it is for.']);
        }
        if ($notes !== null && mb_strlen($notes) > 2000) {
            throw ValidationException::withMessages(['notes' => 'Notes must not exceed 2000 characters.']);
        }

        $values = array_filter($values, fn ($value) => $value !== null && trim($value) !== '');
        if ($values === []) {
            throw ValidationException::withMessages(['values' => 'Enter at least one meter reading.']);
        }

        if (! $checkedUnusual && ($unusual = $this->unusual($values, $period)) !== []) {
            throw ValidationException::withMessages(['checkedUnusual' => implode(' ', $unusual).' Check the number; if it is right, tick "I have checked the readings".']);
        }

        return DB::transaction(function () use ($values, $period, $readOn, $recordedBy, $notes, $photos) {
            $recordedBy = Staff::readingRecorder($recordedBy);
            // Lock the meters in a fixed order so concurrent saves for the same month serialise.
            $meters = SourceMeter::query()->whereIn('code', array_keys($values))->orderBy('id')->lockForUpdate()->get()->keyBy('code');
            if ($meters->count() !== count($values)) {
                throw ValidationException::withMessages(['values' => 'Choose a valid source meter.']);
            }

            $saved = collect();
            foreach ($meters->sortBy('sort_order') as $code => $meter) {
                $value = $this->value($values[$code], "values.{$code}");
                $this->assertInstalled($meter, $period, "values.{$code}", $readOn);
                if ($meter->readings()->whereDate('period', $period->toDateString())->exists()) {
                    throw ValidationException::withMessages(["values.{$code}" => "{$meter->name} already has a reading for {$period->format('F Y')}. An administrator can correct it."]);
                }
                $this->assertInSequence($meter, $period, $value, null, "values.{$code}", $readOn);

                $saved->push(SourceReading::query()->create([
                    'source_meter_id' => $meter->id,
                    'period' => $period->toDateString(),
                    'reading_value' => $value,
                    'read_on' => $readOn->toDateString(),
                    'recorded_by' => $recordedBy->id,
                    'notes' => $notes,
                    'photo_path' => $photos[$code] ?? null,
                ]));
            }

            return $saved;
        });
    }

    /** Administrators correct a reading; the first recorded value is kept with who changed it and why. */
    public function correct(SourceReading $reading, string $value, string $reason, User $correctedBy): SourceReading
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Say why this reading is being corrected.']);
        }

        return DB::transaction(function () use ($reading, $value, $reason, $correctedBy) {
            $correctedBy = Staff::admin($correctedBy);
            $reading = SourceReading::query()->whereKey($reading->id)->firstOrFail();
            $meter = SourceMeter::query()->whereKey($reading->source_meter_id)->lockForUpdate()->firstOrFail();
            $reading->refresh();
            $value = $this->value($value, 'value');
            $period = CarbonImmutable::parse($reading->period->toDateString());

            if (Decimal::compare($value, (string) $reading->reading_value, 4) === 0) {
                throw ValidationException::withMessages(['value' => 'The corrected reading is the same as the current one.']);
            }
            $this->assertInSequence($meter, $period, $value, $reading->id, 'value');

            $reading->forceFill([
                'original_value' => $reading->original_value ?? $reading->reading_value,
                'reading_value' => $value,
                'corrected_by' => $correctedBy->id,
                'corrected_at' => now(),
                'correction_reason' => $reason,
            ])->save();

            return $reading;
        });
    }

    /** Administrators set the reading a meter showed when it started being used, and that date. */
    public function setOpening(SourceMeter $meter, string $openingReading, ?CarbonInterface $installedOn, User $changedBy): SourceMeter
    {
        return DB::transaction(function () use ($meter, $openingReading, $installedOn, $changedBy) {
            Staff::admin($changedBy);
            $meter = SourceMeter::query()->whereKey($meter->id)->lockForUpdate()->firstOrFail();
            $opening = $this->value($openingReading, 'openingReading');
            if ($installedOn !== null && BusinessDate::isFuture($installedOn)) {
                throw ValidationException::withMessages(['installedOn' => 'The installation date cannot be in the future.']);
            }

            $first = $meter->readings()->orderBy('period')->first();
            if ($first !== null && Decimal::compare($opening, (string) $first->reading_value, 4) > 0) {
                throw ValidationException::withMessages(['openingReading' => "The opening reading cannot be higher than the first monthly reading ({$first->period->format('M Y')}: ".Decimal::format((string) $first->reading_value, 4).').']);
            }
            $earliestRead = $meter->readings()->min('read_on');
            if ($earliestRead !== null && $installedOn !== null && $installedOn->toDateString() > CarbonImmutable::parse((string) $earliestRead)->toDateString()) {
                throw ValidationException::withMessages(['installedOn' => 'The meter was already read on '.CarbonImmutable::parse((string) $earliestRead)->format('j M Y').', so it was installed by then.']);
            }
            if ($first !== null && $installedOn !== null && $installedOn->copy()->startOfMonth()->toDateString() > $first->period->toDateString()) {
                throw ValidationException::withMessages(['installedOn' => "The meter already has a reading for {$first->period->format('F Y')}, so it was installed by then."]);
            }

            $meter->forceFill(['opening_reading' => $opening, 'installed_on' => $installedOn?->toDateString()])->save();

            return $meter;
        });
    }

    /** @return numeric-string */
    private function value(string $value, string $field): string
    {
        try {
            return Decimal::nonNegative(trim($value), 4);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([$field => 'Enter the reading as a number of cubic metres, 0 or more.']);
        }
    }

    private function assertInstalled(SourceMeter $meter, CarbonImmutable $period, string $field, ?CarbonInterface $readOn = null): void
    {
        if ($meter->installed_on !== null && $period->toDateString() < $meter->installed_on->copy()->startOfMonth()->toDateString()) {
            throw ValidationException::withMessages([$field => "{$meter->name} was installed in {$meter->installed_on->format('F Y')}; it has no reading for {$period->format('F Y')}."]);
        }
        if ($meter->installed_on !== null && $readOn !== null && $readOn->toDateString() < $meter->installed_on->toDateString()) {
            throw ValidationException::withMessages([$field => "{$meter->name} was installed on {$meter->installed_on->format('j M Y')}: it cannot have been read before that."]);
        }
    }

    /** A cumulative reading must sit between the readings either side of it (or the opening reading). */
    private function assertInSequence(SourceMeter $meter, CarbonImmutable $period, string $value, ?int $ignoreId, string $field, ?CarbonInterface $readOn = null): void
    {
        $others = $meter->readings()->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId));
        $before = (clone $others)->whereDate('period', '<', $period->toDateString())->orderByDesc('period')->first();
        $after = (clone $others)->whereDate('period', '>', $period->toDateString())->orderBy('period')->first();
        // Months follow one another in the days they were read too (September's reading taken before August's).
        if ($readOn !== null && $before !== null && $readOn->toDateString() < $before->read_on->toDateString()) {
            throw ValidationException::withMessages([$field => "{$meter->name}: the {$before->period->format('F Y')} reading was taken on {$before->read_on->format('j M Y')}, after this date. Check the date."]);
        }
        if ($readOn !== null && $after !== null && $readOn->toDateString() > $after->read_on->toDateString()) {
            throw ValidationException::withMessages([$field => "{$meter->name}: the {$after->period->format('F Y')} reading was taken on {$after->read_on->format('j M Y')}, before this date. Check the date."]);
        }

        $floor = $before === null ? $meter->opening_reading : $before->reading_value;
        if (Decimal::compare($value, (string) $floor, 4) < 0) {
            $where = $before ? "the {$before->period->format('F Y')} reading" : 'the opening reading';
            throw ValidationException::withMessages([$field => "{$meter->name}: this is lower than {$where} (".Decimal::quantity((string) $floor).'). Meter readings only go up; check the number.']);
        }
        if ($after !== null && Decimal::compare($value, (string) $after->reading_value, 4) > 0) {
            throw ValidationException::withMessages([$field => "{$meter->name}: this is higher than the {$after->period->format('F Y')} reading (".Decimal::quantity((string) $after->reading_value).').']);
        }
    }
}
