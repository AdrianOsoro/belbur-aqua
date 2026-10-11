<?php

namespace Database\Seeders;

use App\Models\Connection;
use App\Models\Customer;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DemoCustomerSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('DemoCustomerSeeder cannot run in production.');
        }

        DB::transaction(function () {

            /*
             * Safety check.
             *
             * This seeder expects no existing DEMO customers.
             */
            if (
                Customer::where(
                    'customer_number',
                    'like',
                    'DEMO-%'
                )->exists()
            ) {
                throw new RuntimeException(
                    'DEMO customers already exist. Seeder cancelled.'
                );
            }

            /*
             * 500 customers:
             *
             * 001-450 = ACTIVE customer + ACTIVE connection
             * 451-490 = ACTIVE customer + DISCONNECTED connection
             * 491-500 = INACTIVE customer + no connection
             */
            for ($i = 1; $i <= 500; $i++) {

                $isInactive = $i > 490;
                $isDisconnected = $i > 450 && $i <= 490;

                $customer = Customer::factory()->create([
                    'customer_number' => sprintf(
                        'DEMO-%04d',
                        $i
                    ),

                    'status' => $isInactive
                        ? 'INACTIVE'
                        : 'ACTIVE',
                ]);

                /*
                 * Inactive customers 491-500 deliberately
                 * have no physical connection.
                 */
                if ($isInactive) {
                    continue;
                }

                Connection::factory()
                    ->for($customer)
                    ->create([
                        'connection_number' => sprintf(
                            'DEMO-CON-%04d',
                            $i
                        ),

                        'status' => $isDisconnected
                            ? 'DISCONNECTED'
                            : 'ACTIVE',
                    ]);
            }
        });

        $this->command->info(
            'Created 500 DEMO customers and 490 connections.'
        );
    }
}
