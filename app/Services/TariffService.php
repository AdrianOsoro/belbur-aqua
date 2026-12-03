<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\TariffBracket;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Support\Decimal;
use App\Support\Staff;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class TariffService
{
    private const PERIOD_OVERLAP_MESSAGE = 'This tariff period overlaps an existing tariff schedule.';

    /**
     * @param  array<int, array{min_consumption?: string|int|float, max_consumption?: string|int|float|null, rate_per_m3?: string|int|float}>  $brackets
     * @param  array<int, array{name?: string|null, percent?: string|int|float|null}>  $levies
     */
    public function create(
        string $name,
        CarbonInterface $effectiveFrom,
        ?CarbonInterface $effectiveTo,
        string $standingFee,
        int $dueDays,
        array $brackets,
        User $createdBy,
        string $category = 'DOMESTIC',
        string $bandMode = TariffSchedule::WHOLE,
        ?string $minimumCharge = null,
        array $levies = [],
        ?string $earlyDiscountPercent = null,
        ?int $earlyDiscountDays = null,
    ): TariffSchedule {
        if (! array_key_exists($category, TariffSchedule::CATEGORIES)) {
            throw ValidationException::withMessages(['category' => 'Choose a customer category.']);
        }
        // How the bands charge, and a minimum charge a month (the billing engine; owner's choice, 3 Dec 2026).
        if (! in_array($bandMode, [TariffSchedule::WHOLE, TariffSchedule::STEPPED], true)) {
            throw ValidationException::withMessages(['bandMode' => 'Choose how the bands charge.']);
        }
        $minimumCharge = $minimumCharge === null || trim($minimumCharge) === '' ? null : $this->decimal($minimumCharge, 2, 'minimumCharge');
        if ($minimumCharge !== null && Decimal::compare($minimumCharge, '0') <= 0) {
            throw ValidationException::withMessages(['minimumCharge' => 'A minimum charge must be more than 0, or left empty for none.']);
        }
        $levies = $this->levies($levies);
        // An early payment discount (billing engine, part 3): a percentage of the water charge back when the bill is
        // paid in full within so many days of being issued. Both or neither.
        $earlyDiscountPercent = $earlyDiscountPercent === null || trim($earlyDiscountPercent) === '' ? null : $this->decimal($earlyDiscountPercent, 4, 'earlyDiscountPercent');
        if (($earlyDiscountPercent === null) !== ($earlyDiscountDays === null)) {
            throw ValidationException::withMessages(['earlyDiscountPercent' => 'An early payment discount needs both a percentage and the days to pay in full, or neither.']);
        }
        if ($earlyDiscountPercent !== null && (Decimal::compare($earlyDiscountPercent, '0', 4) <= 0 || Decimal::compare($earlyDiscountPercent, '100', 4) > 0)) {
            throw ValidationException::withMessages(['earlyDiscountPercent' => 'An early payment discount is more than 0% and at most 100% of the water charge.']);
        }
        if ($earlyDiscountDays !== null && ($earlyDiscountDays < 0 || $earlyDiscountDays > 365)) {
            throw ValidationException::withMessages(['earlyDiscountDays' => 'The days to pay in full for the discount are 0 to 365.']);
        }
        try {
            return DB::transaction(function () use (
                $category,
                $name,
                $effectiveFrom,
                $effectiveTo,
                $standingFee,
                $dueDays,
                $brackets,
                $createdBy,
                $bandMode,
                $minimumCharge,
                $levies,
                $earlyDiscountPercent,
                $earlyDiscountDays
            ) {
                $createdBy = Staff::admin($createdBy);
                $name = trim($name);

                if ($name === '') {
                    throw ValidationException::withMessages([
                        'name' => 'The tariff name is required.',
                    ]);
                }

                $standingFee = $this->decimal($standingFee, 2, 'standingFee');

                if ($dueDays < 0) {
                    throw ValidationException::withMessages([
                        'dueDays' => 'Due days cannot be negative.',
                    ]);
                }

                if ($effectiveFrom->day !== 1) {
                    throw ValidationException::withMessages([
                        'effectiveFrom' => 'Tariff schedules must start on the first day of a calendar month.',
                    ]);
                }

                if (
                    $effectiveTo !== null &&
                    $effectiveTo->lt($effectiveFrom)
                ) {
                    throw ValidationException::withMessages([
                        'effectiveTo' => 'The end date cannot be before the start date.',
                    ]);
                }

                if (count($brackets) === 0) {
                    throw ValidationException::withMessages([
                        'brackets' => 'At least one tariff bracket is required.',
                    ]);
                }

                foreach ($brackets as $index => &$bracket) {
                    $bracket['min_consumption'] = $this->decimal((string) ($bracket['min_consumption'] ?? ''), 4, "brackets.{$index}.min_consumption");
                    $bracket['max_consumption'] = ($bracket['max_consumption'] ?? '') === '' || $bracket['max_consumption'] === null
                        ? null : $this->decimal((string) $bracket['max_consumption'], 4, "brackets.{$index}.max_consumption");
                    $bracket['rate_per_m3'] = $this->decimal((string) ($bracket['rate_per_m3'] ?? ''), 2, "brackets.{$index}.rate_per_m3");
                }
                unset($bracket);
                $this->validateBrackets($brackets);

                /*
                 * Do not allow two tariff schedules whose effective
                 * periods overlap.
                 */
                $overlapping = TariffSchedule::query()
                    ->where('category', $category)
                    ->where(function ($query) use (
                        $effectiveFrom

                    ) {
                        $query
                            ->whereNull('effective_to')
                            ->orWhereDate(
                                'effective_to',
                                '>=',
                                $effectiveFrom->toDateString()
                            );
                    })
                    ->where(function ($query) use (
                        $effectiveTo
                    ) {
                        if ($effectiveTo === null) {
                            return $query;
                        }

                        return $query->whereDate(
                            'effective_from',
                            '<=',
                            $effectiveTo->toDateString()
                        );
                    })
                    ->orderBy('effective_from')
                    ->first();

                if ($overlapping !== null) {
                    throw ValidationException::withMessages([
                        'effectiveFrom' => self::overlapMessage($overlapping, $effectiveFrom),
                    ]);
                }

                $tariff = TariffSchedule::create([
                    'band_mode' => $bandMode,
                    'minimum_charge' => $minimumCharge,
                    'early_discount_percent' => $earlyDiscountPercent,
                    'early_discount_days' => $earlyDiscountDays,
                    'name' => $name,
                    'effective_from' => $effectiveFrom->toDateString(),
                    'effective_to' => $effectiveTo?->toDateString(),
                    'standing_fee' => $standingFee,
                    'due_days' => $dueDays,
                    'created_by' => $createdBy->id,
                    'category' => $category,
                ]);

                foreach ($brackets as $bracket) {
                    TariffBracket::create([
                        'tariff_schedule_id' => $tariff->id,

                        'min_consumption' => $bracket['min_consumption'],

                        'max_consumption' => $bracket['max_consumption'],

                        'rate_per_m3' => $bracket['rate_per_m3'],
                    ]);
                }

                foreach ($levies as $position => $levy) {
                    $tariff->levies()->create(['name' => $levy['name'], 'percent' => $levy['percent'], 'position' => $position + 1]);
                }

                return $tariff->load(['brackets', 'levies']);
            });
        } catch (QueryException $exception) {
            // The transaction (or nested savepoint) has already been rolled back.
            $constraint = match ($exception->errorInfo[0] ?? null) {
                '23P01' => 'tariff_schedules_period_non_overlap',
                '23505' => 'tariff_schedules_effective_from_unique',
                default => null,
            };

            if ($constraint !== null && str_contains($exception->errorInfo[2] ?? '', '"'.$constraint.'"')) {
                throw ValidationException::withMessages([
                    'effectiveFrom' => self::PERIOD_OVERLAP_MESSAGE,
                ]);
            }

            throw $exception;
        }
    }

    /**
     * Close only the ongoing period; never change its rates or issued bills.
     * A repeated request is rejected after locking the now-closed predecessor.
     *
     * @param  array<int, array{min_consumption?: string|int|float, max_consumption?: string|int|float|null, rate_per_m3?: string|int|float}>  $brackets
     * @param  array<int, array{name?: string|null, percent?: string|int|float|null}>  $levies
     */
    public function supersede(
        TariffSchedule $ongoing,
        string $name,
        CarbonInterface $effectiveFrom,
        ?CarbonInterface $effectiveTo,
        string $standingFee,
        int $dueDays,
        array $brackets,
        User $createdBy,
        string $bandMode = TariffSchedule::WHOLE,
        ?string $minimumCharge = null,
        array $levies = [],
        ?string $earlyDiscountPercent = null,
        ?int $earlyDiscountDays = null,
    ): TariffSchedule {
        return DB::transaction(function () use ($ongoing, $name, $effectiveFrom, $effectiveTo, $standingFee, $dueDays, $brackets, $createdBy, $bandMode, $minimumCharge, $levies, $earlyDiscountPercent, $earlyDiscountDays) {
            $actor = Staff::admin($createdBy);

            $previous = TariffSchedule::query()->whereKey($ongoing->id)->lockForUpdate()->firstOrFail();
            if ($previous->effective_to !== null) {
                throw ValidationException::withMessages([
                    'supersedeId' => 'This tariff is no longer ongoing. Reload tariff history before trying again.',
                ]);
            }

            if ($effectiveFrom->toDateString() <= $previous->effective_from->toDateString()) {
                throw ValidationException::withMessages([
                    'effectiveFrom' => 'The successor must start after the original tariff start date.',
                ]);
            }

            // Include paid and void bills: issuance, not outstanding debt, protects history.
            if (Bill::query()->where('tariff_schedule_id', $previous->id)
                ->whereDate('billing_period', '>=', $effectiveFrom->toDateString())->exists()) {
                throw ValidationException::withMessages([
                    'effectiveFrom' => 'The successor must start after every already issued billing month using this tariff.',
                ]);
            }

            $previous->update([
                'effective_to' => $effectiveFrom->copy()->startOfDay()->subDay()->toDateString(),
            ]);

            // All successor validation and overlap handling use the ordinary creation path.
            // Any failure rolls back both this end date and the nested creation savepoint.
            return $this->create($name, $effectiveFrom, $effectiveTo, $standingFee, $dueDays, $brackets, $actor, (string) $previous->category, $bandMode, $minimumCharge, $levies, $earlyDiscountPercent, $earlyDiscountDays);
        });
    }

    /**
     * A tariff's levies (the billing engine, part 2): at most five, each named once, each more than 0% and at most
     * 100% of the water charge, in the order given (the order the bill prints them). Rows left wholly empty are
     * dropped.
     *
     * @param  array<int, array{name?: string|null, percent?: string|int|float|null}>  $levies
     * @return list<array{name: string, percent: string}>
     */
    private function levies(array $levies): array
    {
        $clean = [];
        $names = [];
        foreach (array_values($levies) as $index => $levy) {
            $name = trim((string) ($levy['name'] ?? ''));
            $percent = trim((string) ($levy['percent'] ?? ''));
            if ($name === '' && $percent === '') {
                continue;
            }
            if ($name === '' || mb_strlen($name) > 60) {
                throw ValidationException::withMessages(["levies.{$index}.name" => 'Give each levy a name of at most 60 characters, such as "Sewerage levy".']);
            }
            $percent = $this->decimal($percent, 4, "levies.{$index}.percent");
            if (Decimal::compare($percent, '0', 4) <= 0 || Decimal::compare($percent, '100', 4) > 0) {
                throw ValidationException::withMessages(["levies.{$index}.percent" => 'A levy is more than 0% and at most 100% of the water charge.']);
            }
            if (in_array(mb_strtolower($name), $names, true)) {
                throw ValidationException::withMessages(["levies.{$index}.name" => 'Each levy needs its own name.']);
            }
            $names[] = mb_strtolower($name);
            $clean[] = ['name' => $name, 'percent' => $percent];
        }
        if (count($clean) > 5) {
            throw ValidationException::withMessages(['levies' => 'A tariff can have at most five levies.']);
        }

        return $clean;
    }

    /**
     * Why a new tariff cannot start then, and what to do: name the tariff already covering those months. "This
     * tariff period overlaps an existing tariff schedule" left an owner trying a new tariff for March 2028 with no
     * idea that the current one, with no end date, already covers every month to come.
     */
    private static function overlapMessage(TariffSchedule $existing, CarbonInterface $effectiveFrom): string
    {
        $category = strtolower(TariffSchedule::CATEGORIES[$existing->category] ?? $existing->category);
        $from = $existing->effective_from->format('F Y');
        $covers = match (true) {
            $existing->effective_to === null => 'from '.$from.' with no end date',
            $existing->effective_to->format('F Y') === $from => 'in '.$from,
            default => 'from '.$from.' to '.$existing->effective_to->format('F Y'),
        };
        $how = $existing->effective_to === null && $existing->effective_from->lt($effectiveFrom)
            ? ' To start a new tariff in '.$effectiveFrom->format('F Y').', choose "Supersede '.$existing->name.'" at the top of this form: '
                .$existing->name.' then ends in '.$effectiveFrom->copy()->subMonth()->format('F Y').'.'
            : ' Choose a start date outside those months.';

        return $existing->name.' already applies to '.$category.' bills '.$covers.'.'.$how;
    }

    private function decimal(string $value, int $scale, string $field): string
    {
        try {
            return Decimal::nonNegative($value, $scale);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([$field => 'Enter a non-negative decimal within the supported range.']);
        }
    }

    /** @param array<int, array{min_consumption?: string|int|float, max_consumption?: string|int|float|null, rate_per_m3?: string|int|float}> $brackets */
    private function validateBrackets(
        array $brackets
    ): void {
        $previousMaximum = null;

        foreach ($brackets as $index => $bracket) {

            $row = $index + 1;

            $minimum =
                (string) ($bracket['min_consumption'] ?? '');

            $maximum =
                $bracket['max_consumption'] ?? null;

            $rate =
                (string) ($bracket['rate_per_m3'] ?? '');

            if (
                $minimum === '' ||
                ! is_numeric($minimum) ||
                bccomp($minimum, '0', 4) < 0
            ) {
                throw ValidationException::withMessages([
                    "brackets.{$index}.min_consumption" => "Bracket {$row} has an invalid minimum consumption.",
                ]);
            }

            if (
                $rate === '' ||
                ! is_numeric($rate) ||
                bccomp($rate, '0', 2) < 0
            ) {
                throw ValidationException::withMessages([
                    "brackets.{$index}.rate_per_m3" => "Bracket {$row} has an invalid rate.",
                ]);
            }

            if ($maximum !== null && $maximum !== '') {

                $maximum = (string) $maximum;

                if (
                    ! is_numeric($maximum) ||
                    bccomp(
                        $maximum,
                        $minimum,
                        4
                    ) < 0
                ) {
                    throw ValidationException::withMessages([
                        "brackets.{$index}.max_consumption" => "Bracket {$row} has an invalid maximum consumption.",
                    ]);
                }
            } else {
                $maximum = null;
            }

            /*
             * Every bracket after the first must start above the
             * previous bracket's maximum.
             */
            if (
                $previousMaximum !== null &&
                bccomp(
                    $minimum,
                    $previousMaximum,
                    4
                ) <= 0
            ) {
                throw ValidationException::withMessages([
                    "brackets.{$index}.min_consumption" => 'Tariff brackets cannot overlap.',
                ]);
            }

            /*
             * An unlimited bracket must be the final bracket.
             */
            if (
                $maximum === null &&
                $index !== array_key_last($brackets)
            ) {
                throw ValidationException::withMessages([
                    "brackets.{$index}.max_consumption" => 'Only the final tariff bracket may have no upper limit.',
                ]);
            }

            $expectedMinimum = $index === array_key_first($brackets)
                ? '0.0000' : Decimal::add((string) $previousMaximum, '0.0001', 4);
            if (Decimal::compare($minimum, $expectedMinimum, 4) !== 0) {
                throw ValidationException::withMessages([
                    "brackets.{$index}.min_consumption" => 'Tariff brackets must cover consumption contiguously from zero in increments of 0.0001.',
                ]);
            }
            if ($index === array_key_last($brackets) && $maximum !== null) {
                throw ValidationException::withMessages([
                    "brackets.{$index}.max_consumption" => 'The final tariff bracket must have no upper limit.',
                ]);
            }

            $previousMaximum = $maximum;
        }
    }
}
