<?php

namespace Database\Seeders;

use App\Models\Bill;
use App\Models\MeterInstallation;
use App\Models\User;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DemoBillingSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('DemoBillingSeeder cannot run in production.');
        }

        $created = 0;
        DB::transaction(function () use (&$created) {

            $admin = User::query()->firstOrFail();
            $readingService = app(ReadingService::class);

            /*
             * Only installations belonging to our DEMO meters.
             */
            $installations = MeterInstallation::query()
                ->whereHas('meter', function ($query) {
                    $query->where(
                        'meter_number',
                        'like',
                        'DEMO-METER-%'
                    );
                })
                ->with(['meter', 'connection'])
                ->orderBy('id')
                ->get();

            if ($installations->count() !== 400) {
                throw new RuntimeException(
                    'Expected exactly 400 DEMO meter installations.'
                );
            }

            /*
             * Prevent accidentally generating the billing
             * history twice.
             */
            $connectionIds = $installations
                ->pluck('connection_id');

            if (
                Bill::query()
                    ->whereIn('connection_id', $connectionIds)
                    ->exists()
            ) {
                throw new RuntimeException(
                    'DEMO bills already exist. Seeder cancelled.'
                );
            }

            /*
             * Four historical billing periods.
             */
            $periods = [
                Carbon::create(2026, 7, 1),
                Carbon::create(2026, 8, 1),
                Carbon::create(2026, 9, 1),
                Carbon::create(2026, 10, 1),
            ];

            foreach ($installations as $index => $installation) {

                /*
                 * Start from the meter's installation reading.
                 */
                $currentReading =
                    (float) $installation->initial_reading;

                // Billing starts with the connection's own first month and the meter's installation month
                // (ReadingService refuses earlier months), so a demo connection that began in, say,
                // August is billed from August only. Without this the seeder stopped on its first such row.
                $startsFrom = max(
                    $installation->connection->connected_at !== null
                        ? Carbon::parse((string) $installation->connection->connected_at)->format('Y-m') : '0000-00',
                    $installation->installed_at->format('Y-m'),
                );

                foreach ($periods as $period) {
                    if ($period->format('Y-m') < $startsFrom) {
                        continue;
                    }

                    /*
                     * Generate realistic variation.
                     *
                     * Most households:
                     * 3 - 18 m³/month
                     *
                     * Some higher-use households:
                     * 19 - 30 m³/month
                     */
                    if (($index + 1) % 20 === 0) {
                        $consumption = random_int(19, 30);
                    } else {
                        $consumption = random_int(3, 18);
                    }

                    /*
                     * Add decimal variation.
                     */
                    $consumption += random_int(0, 99) / 100;

                    $currentReading += $consumption;

                    $readingDate = $period
                        ->copy()
                        ->endOfMonth();

                    $created++;
                    $readingService->record(
                        installation: $installation,
                        billingPeriod: $period,
                        readingDate: $readingDate,
                        readingValue: number_format(
                            $currentReading,
                            4,
                            '.',
                            ''
                        ),
                        recordedBy: $admin,
                        notes: 'Demo historical meter reading'
                    );
                }
            }
        });

        $this->command->info(
            'Created '.number_format($created).' DEMO readings and bills.'
        );
    }
}
