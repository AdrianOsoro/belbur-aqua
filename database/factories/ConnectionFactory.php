<?php

namespace Database\Factories;

use App\Models\Customer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Connection>
 */
class ConnectionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'connection_number' => fake()
                ->unique()
                ->numerify('DEMO-CON-####'),

            'customer_id' => Customer::factory(),

            'zone' => fake()->randomElement([
                'Zone A',
                'Zone B',
                'Zone C',
                'Zone D',
            ]),

            'address' => fake()->streetAddress(),

            'connected_at' => fake()->dateTimeBetween(
                '-5 years',
                '-1 month'
            ),

            'status' => 'ACTIVE',
        ];
    }

    public function disconnected(): static
    {
        return $this->state(fn () => [
            'status' => 'DISCONNECTED',
        ]);
    }
}