<?php

namespace Database\Seeders;

use App\Models\Connection;
use App\Models\User;
use App\Services\ServiceFeeService;
use Illuminate\Database\Seeder;

class DemoServiceFeeSeeder extends Seeder
{
    public function run(): void
    {
        $service = app(ServiceFeeService::class);

        /*
         * We need an administrator for created_by / recorded_by.
         */
        $admin = User::query()->firstOrFail();

        /*
         * Only operate on DEMO connections.
         *
         * There should currently be exactly 98:
         * 90 ACTIVE + 8 DISCONNECTED.
         */
        $connections = Connection::query()
            ->where(
                'connection_number',
                'like',
                'DEMO-CON-%'
            )
            ->orderBy('id')
            ->get();

        if ($connections->count() !== 98) {
            throw new \RuntimeException(
                'Expected exactly 98 DEMO connections, found '
                . $connections->count()
                . '.'
            );
        }

        /*
         * Distribution:
         *
         * First 92  -> fully paid
         * Next 2    -> partially paid
         * Last 4    -> no service fee allocated
         */
        $fullyPaid = $connections->take(92);

        $partiallyPaid = $connections
            ->slice(92, 2);

        /*
         * The remaining four deliberately receive
         * NO ServiceFee record.
         */
        $unallocated = $connections
            ->slice(94, 4);

        /*
         * 92 fully-paid New Service Fees.
         *
         * Example:
         * Standard fee = 5,000
         * Piping fee   = 1,000
         * Total        = 6,000
         * Payment      = 6,000
         */
        foreach ($fullyPaid as $connection) {
            $fee = $service->create(
                connection: $connection,
                standardFee: '5000.00',
                pipingFee: '1000.00',
                assessedAt: now()->subMonths(3),
                createdBy: $admin,
                notes: 'DEMO fully paid New Service Fee.',
            );

            $service->recordPayment(
                serviceFee: $fee,
                amount: $service->required($fee),
                paymentDate: now()->subMonths(2),
                method: 'MPESA',
                recordedBy: $admin,
                transactionReference:
                    'DEMO-SF-' . $connection->id,
                notes: 'DEMO full service fee payment.',
            );
        }

        /*
         * 2 partially-paid New Service Fees.
         *
         * Required = 6,000
         * Paid     = 2,500
         * Balance  = 3,500
         */
        foreach ($partiallyPaid as $connection) {
            $fee = $service->create(
                connection: $connection,
                standardFee: '5000.00',
                pipingFee: '1000.00',
                assessedAt: now()->subMonths(3),
                createdBy: $admin,
                notes: 'DEMO partially paid New Service Fee.',
            );

            $service->recordPayment(
                serviceFee: $fee,
                amount: '2500.00',
                paymentDate: now()->subMonth(),
                method: 'MPESA',
                recordedBy: $admin,
                transactionReference:
                    'DEMO-SF-PART-' . $connection->id,
                notes: 'DEMO partial service fee payment.',
            );
        }

        /*
         * Intentionally do nothing with these four.
         * They are our UNALLOCATED service-fee cases.
         */
        foreach ($unallocated as $connection) {
            // Intentionally unallocated.
        }
    }
}