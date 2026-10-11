<?php

namespace Database\Seeders;

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

class DevelopmentDataSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('DevelopmentDataSeeder cannot run in production.');
        }

        $admin = User::where('role', 'ADMIN')
            ->where('active', true)
            ->firstOrFail();

        $customer = Customer::firstOrCreate(
            ['customer_number' => 'DEV-001'],
            [
                'name' => 'Test Water Customer',
                'phone' => '0700000000',
                'status' => 'ACTIVE',
            ]
        );

        $connection = Connection::firstOrCreate(
            ['connection_number' => 'DEV-CON-001'],
            [
                'customer_id' => $customer->id,
                'zone' => 'Development Zone',
                'address' => 'Test Premises',
                'connected_at' => '2026-01-01',
                'status' => 'ACTIVE',
            ]
        );

        $meter = Meter::firstOrCreate(
            ['meter_number' => 'DEV-METER-001'],
            [
                'status' => 'INSTALLED',
                'notes' => 'Development testing meter',
            ]
        );

        MeterInstallation::firstOrCreate(
            [
                'connection_id' => $connection->id,
                'meter_id' => $meter->id,
            ],
            [
                'installed_at' => '2026-01-01',
                'initial_reading' => '100.0000',
                'created_by' => $admin->id,
            ]
        );
    }
}
