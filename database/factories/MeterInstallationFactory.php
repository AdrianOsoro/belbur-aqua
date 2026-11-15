<?php

namespace Database\Factories;

use App\Models\Connection;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A meter fitted on an active connection from 1 January 2026, reading 0. Most billing tests start here:
 * MeterInstallation::factory()->create() gives a customer, a connection and a meter ready to read.
 *
 * @extends Factory<MeterInstallation>
 */
class MeterInstallationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'connection_id' => Connection::factory()->state(['connected_at' => '2026-01-01']),
            'meter_id' => Meter::factory(),
            'installed_at' => '2026-01-01',
            'initial_reading' => '0.0000',
            'created_by' => User::factory()->state(['role' => 'ADMIN']),
        ];
    }

    public function startingAt(string $reading): static
    {
        return $this->state(fn () => ['initial_reading' => $reading]);
    }
}
