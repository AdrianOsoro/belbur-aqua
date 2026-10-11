<?php

namespace Database\Seeders;

use App\Models\Connection;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DemoMeterSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('DemoMeterSeeder cannot run in production.');
        }

        DB::transaction(function () {

            $admin = User::query()->firstOrFail();

            /*
             * Get the first 400 ACTIVE demo connections.
             *
             * DEMO-CON-0001 → DEMO-CON-0400
             */
            $connections = Connection::query()
                ->where('connection_number', 'like', 'DEMO-CON-%')
                ->where('status', 'ACTIVE')
                ->orderBy('connection_number')
                ->limit(400)
                ->get();

            if ($connections->count() !== 400) {
                throw new \RuntimeException(
                    'Expected at least 400 active DEMO connections.'
                );
            }

            /*
             * Prevent accidentally running this seeder twice.
             */
            if (
                Meter::where(
                    'meter_number',
                    'like',
                    'DEMO-METER-%'
                )->exists()
            ) {
                throw new \RuntimeException(
                    'DEMO meters already exist. Seeder cancelled.'
                );
            }

            foreach ($connections as $index => $connection) {

                $number = $index + 1;

                /*
                 * Create the physical meter.
                 */
                $meter = Meter::create([
                    'meter_number' => sprintf(
                        'DEMO-METER-%04d',
                        $number
                    ),

                    'status' => 'INSTALLED',

                    'notes' => 'Demo test meter',
                ]);

                /*
                 * Attach/install that meter on the connection.
                 */
                MeterInstallation::create([
                    'connection_id' => $connection->id,
                    'meter_id' => $meter->id,

                    'installed_at' => now()
                        ->subMonths(rand(6, 48))
                        ->toDateString(),

                    'initial_reading' => rand(0, 500),

                    'created_by' => $admin->id,
                ]);
            }
        });

        $this->command->info(
            'Created and installed 400 DEMO meters.'
        );
    }
}