<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Customer>
 */
class CustomerFactory extends Factory
{
    public function definition(): array
    {
        return [
            'customer_number' => fake()
                ->unique()
                ->numerify('DEMO-####'),

            'name' => fake()->name(),

            'phone' => fake()
                ->optional(0.9)
                ->numerify('07########'),

            'status' => 'ACTIVE',

            'legacy_customer_id' => null,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn () => [
            'status' => 'INACTIVE',
        ]);
    }
}