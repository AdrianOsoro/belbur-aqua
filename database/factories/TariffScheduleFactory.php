<?php

namespace Database\Factories;

use App\Models\TariffSchedule;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A domestic tariff from 1 January 2026, due 15 days after issue, at one flat rate per m³ (100 unless set) and
 * no standing fee: TariffSchedule::factory()->flatRate('50')->standingFee('100')->create().
 *
 * @extends Factory<TariffSchedule>
 */
class TariffScheduleFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => 'Tariff '.fake()->unique()->numerify('####'),
            'effective_from' => '2026-01-01',
            'standing_fee' => 0,
            'due_days' => 15,
            'created_by' => User::factory()->state(['role' => 'ADMIN']),
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(fn (TariffSchedule $tariff) => $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => '100']));
    }

    /** (Runs after configure()'s bracket is made, so it can be chained with any other state.) */
    public function flatRate(string $rate): static
    {
        return $this->afterCreating(fn (TariffSchedule $tariff) => $tariff->brackets()->update(['rate_per_m3' => $rate]));
    }

    public function standingFee(string $fee): static
    {
        return $this->state(fn () => ['standing_fee' => $fee]);
    }
}
