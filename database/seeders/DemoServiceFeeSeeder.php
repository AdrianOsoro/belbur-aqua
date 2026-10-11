<?php

namespace Database\Seeders;

use App\Models\Connection;
use App\Models\ServiceFee;
use App\Models\User;
use App\Services\ServiceFeeService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DemoServiceFeeSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('DemoServiceFeeSeeder cannot run in production.');
        }

        DB::transaction(function () {

            $admin = User::query()->firstOrFail();
            $service = app(ServiceFeeService::class);

            $connections = Connection::query()
                ->where('connection_number', 'like', 'DEMO-CON-%')
                ->orderBy('connection_number')
                ->get();

            if ($connections->count() !== 490) {
                throw new RuntimeException(
                    'Expected exactly 490 DEMO connections.'
                );
            }

            /*
             * Don't accidentally seed these twice.
             */
            $alreadySeeded = ServiceFee::query()
                ->whereIn('connection_id', $connections->pluck('id'))
                ->exists();

            if ($alreadySeeded) {
                throw new RuntimeException(
                    'DEMO service fees already exist. Seeder cancelled.'
                );
            }

            foreach ($connections as $index => $connection) {

                /*
                 * Connections 481-490:
                 * No ServiceFee record.
                 */
                if ($index >= 480) {
                    continue;
                }

                $fee = $service->create(
                    connection: $connection,
                    standardFee: '5000.00',
                    pipingFee: '1000.00',
                    assessedAt: now()->subMonths(rand(6, 36)),
                    createdBy: $admin,
                    notes: 'Demo service fee'
                );

                /*
                 * 1-450 = fully paid
                 */
                if ($index < 450) {
                    $service->recordPayment(
                        serviceFee: $fee,
                        amount: '6000.00',
                        paymentDate: now()->subMonths(rand(1, 5)),
                        method: 'MPESA',
                        recordedBy: $admin,
                        transactionReference: sprintf(
                            'DEMO-SF-%04d',
                            $index + 1
                        ),
                        notes: 'Demo fully paid service fee'
                    );

                    continue;
                }

                /*
                 * 451-465 = partially paid.
                 *
                 * Required = 6,000
                 * Paid     = 2,500
                 * Balance  = 3,500
                 */
                if ($index < 465) {
                    $service->recordPayment(
                        serviceFee: $fee,
                        amount: '2500.00',
                        paymentDate: now()->subMonths(rand(1, 5)),
                        method: 'MPESA',
                        recordedBy: $admin,
                        transactionReference: sprintf(
                            'DEMO-SF-%04d',
                            $index + 1
                        ),
                        notes: 'Demo partial service fee payment'
                    );
                }

                /*
                 * 466-480 receive a ServiceFee but no payment.
                 * Therefore they're UNPAID.
                 */
            }
        });

        $this->command->info(
            'Created DEMO service-fee test data.'
        );
    }
}
