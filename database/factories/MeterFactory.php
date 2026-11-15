<?php

namespace Database\Factories;

use App\Models\Meter;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Meter>
 */
class MeterFactory extends Factory
{
    public function definition(): array
    {
        return [
            'meter_number' => 'M-'.fake()->unique()->regexify('[A-Z0-9]{10}'),
            'status' => 'INSTALLED',
        ];
    }
}
