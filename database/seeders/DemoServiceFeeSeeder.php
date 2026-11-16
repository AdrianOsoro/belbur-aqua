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

                // Within the last year: ServiceFeeService refuses an older assessment date as a likely typo.
                $assessedAt = now()->subMonths(rand(1, 11));
                // Paid some days after the assessment and never in the future, so no fee is paid before it is charged.
                $paidAt = $assessedAt->copy()->addDays(rand(1, max(1, (int) $assessedAt->diffInDays(now()))))->min(now());

                $fee = $service->create(
                    connection: $connection,
                    standardFee: '5000.00',
                    pipingFee: '1000.00',
                    assessedAt: $assessedAt,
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
                        paymentDate: $paidAt,
                        method: 'MPESA',
                        recordedBy: $admin,
                        // The real shape of an M-Pesa code (10 letters and digits), as PaymentService requires.
                        transactionReference: sprintf('DMSF%06d', $index + 1),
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
                        paymentDate: $paidAt,
                        method: 'MPESA',
                        recordedBy: $admin,
                        // The real shape of an M-Pesa code (10 letters and digits), as PaymentService requires.
                        transactionReference: sprintf('DMSF%06d', $index + 1),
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
