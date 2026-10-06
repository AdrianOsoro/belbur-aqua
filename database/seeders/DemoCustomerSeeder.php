<?php

namespace Database\Seeders;

use App\Models\Connection;
use App\Models\Customer;
use Illuminate\Database\Seeder;

class DemoCustomerSeeder extends Seeder
{
    public function run(): void
    {
        /*
         * 90 active customers with active connections.
         */
        Customer::factory()
            ->count(90)
            ->create()
            ->each(function (Customer $customer) {
                Connection::factory()
                    ->for($customer)
                    ->create([
                        'status' => 'ACTIVE',
                    ]);
            });

        /*
         * 8 active customers whose water
         * connections are disconnected.
         */
        Customer::factory()
            ->count(8)
            ->create()
            ->each(function (Customer $customer) {
                Connection::factory()
                    ->for($customer)
                    ->disconnected()
                    ->create();
            });

        /*
         * 2 inactive customers.
         *
         * We deliberately do not create connections
         * for these customers.
         */
        Customer::factory()
            ->inactive()
            ->count(2)
            ->create();
    }
}