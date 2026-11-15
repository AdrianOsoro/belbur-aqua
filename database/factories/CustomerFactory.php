<?php

namespace Database\Factories;

use App\Models\Customer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Customer>
 */
class CustomerFactory extends Factory
{
    public function definition(): array
    {
        return [
            // customer_number is at most 30 characters (a UUID did not fit).
            'customer_number' => 'CUS-'.fake()->unique()->regexify('[A-Z0-9]{10}'),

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
