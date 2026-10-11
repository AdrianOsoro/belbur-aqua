<?php

namespace Database\Seeders;

use App\Models\TariffSchedule;
use App\Models\User;
use Illuminate\Database\Seeder;

class TariffSeeder extends Seeder
{
    public function run(): void
    {
        // Find the active Belbur administrator.
        // We use the real user ID rather than assuming the admin has ID 1.
        $admin = User::where('role', 'ADMIN')
            ->where('active', true)
            ->firstOrFail();

        // Create the tariff schedule if it does not already exist.
        $tariff = TariffSchedule::firstOrCreate(
            [
                'effective_from' => '2026-01-01',
            ],
            [
                'name' => 'Belbur Aqua Current Tariff',
                'standing_fee' => 200,
                'due_days' => 15,
                'created_by' => $admin->id,
            ]
        );

        // Create each tariff bracket only if it does not already exist.
        $brackets = [
            [
                'min_consumption' => 0,
                'max_consumption' => 3.9999,
                'rate_per_m3' => 95,
            ],
            [
                'min_consumption' => 4,
                'max_consumption' => 6.9999,
                'rate_per_m3' => 125,
            ],
            [
                'min_consumption' => 7,
                'max_consumption' => 10.9999,
                'rate_per_m3' => 155,
            ],
            [
                'min_consumption' => 11,
                'max_consumption' => 15.9999,
                'rate_per_m3' => 175,
            ],
            [
                'min_consumption' => 16,
                'max_consumption' => 20.9999,
                'rate_per_m3' => 195,
            ],
            [
                'min_consumption' => 21,
                'max_consumption' => null,
                'rate_per_m3' => 225,
            ],
        ];

        foreach ($brackets as $bracket) {
            $tariff->brackets()->firstOrCreate(
                [
                    'min_consumption' => $bracket['min_consumption'],
                    'max_consumption' => $bracket['max_consumption'],
                ],
                [
                    'rate_per_m3' => $bracket['rate_per_m3'],
                ]
            );
        }
    }
}
