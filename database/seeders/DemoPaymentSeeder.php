<?php

namespace Database\Seeders;

use App\Models\Bill;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentService;
use App\Support\Decimal;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DemoPaymentSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('DemoPaymentSeeder cannot run in production.');
        }

        DB::transaction(function () {

            $admin = User::query()->firstOrFail();
            $paymentService = app(PaymentService::class);

            /*
             * Only the 400 customers that have DEMO meters/bills.
             */
            $customers = Customer::query()
                ->whereBetween(
                    'customer_number',
                    ['DEMO-0001', 'DEMO-0400']
                )
                ->orderBy('customer_number')
                ->get();

            if ($customers->isEmpty()) {
                throw new RuntimeException(
                    'No billed DEMO customers: run DemoBillingSeeder first.'
                );
            }

            /*
             * Prevent accidentally running this seeder twice.
             */
            if (
                Payment::query()
                    ->whereIn('customer_id', $customers->pluck('id'))
                    ->where('notes', 'like', 'DEMO:%')
                    ->exists()
            ) {
                throw new RuntimeException(
                    'DEMO payments already exist. Seeder cancelled.'
                );
            }

            foreach ($customers as $index => $customer) {

                $number = $index + 1;

                $bills = Bill::query()
                    ->whereHas('connection', function ($query) use ($customer) {
                        $query->where(
                            'customer_id',
                            $customer->id
                        );
                    })
                    ->orderBy('billing_period')
                    ->get();

                // A connection is billed from its own first month (DemoBillingSeeder), so some demo
                // customers have fewer than the four demo months; "all but the last" still holds.
                if ($bills->isEmpty()) {
                    continue;
                }

                /*
                 * -------------------------------------------------
                 * DEMO-0001 -> DEMO-0250
                 *
                 * 250 customers:
                 * EVERY BILL FULLY PAID.
                 * -------------------------------------------------
                 */
                if ($number <= 250) {

                    foreach ($bills as $bill) {
                        $this->payBillFully(
                            $paymentService,
                            $customer,
                            $bill,
                            $admin
                        );
                    }

                    continue;
                }

                /*
                 * -------------------------------------------------
                 * DEMO-0251 -> DEMO-0320
                 *
                 * 70 customers:
                 * Every bill but the last paid.
                 * The last remains completely unpaid.
                 * -------------------------------------------------
                 */
                if ($number <= 320) {

                    foreach ($bills->slice(0, -1) as $bill) {
                        $this->payBillFully(
                            $paymentService,
                            $customer,
                            $bill,
                            $admin
                        );
                    }

                    continue;
                }

                /*
                 * -------------------------------------------------
                 * DEMO-0321 -> DEMO-0360
                 *
                 * 40 customers:
                 * Every bill but the last paid.
                 * OCT receives only 50%.
                 * -------------------------------------------------
                 */
                if ($number <= 360) {

                    foreach ($bills->slice(0, -1) as $bill) {
                        $this->payBillFully(
                            $paymentService,
                            $customer,
                            $bill,
                            $admin
                        );
                    }

                    $lastBill = $bills->last();

                    $partialAmount = Decimal::multiply((string) $lastBill->total_charges, '0.50');

                    $paymentService->recordAndAllocate(
                        customer: $customer,
                        bill: $lastBill,
                        amount: $partialAmount,
                        method: 'MPESA',
                        paidAt: Carbon::create(
                            2026,
                            10,
                            10,
                            12
                        ),
                        recordedBy: $admin,
                        transactionReference: self::mpesaCode('partial-'.$customer->customer_number),
                        notes: 'DEMO: partial bill payment'
                    );

                    continue;
                }

                /*
                 * -------------------------------------------------
                 * DEMO-0361 -> DEMO-0368
                 *
                 * 8 customers:
                 *
                 * Every bill but the last fully paid.
                 * OCT payment exceeds OCT bill by KSh 1,000.
                 *
                 * The bill becomes PAID and KSh 1,000 remains
                 * unallocated customer credit.
                 * -------------------------------------------------
                 */
                if ($number <= 368) {

                    foreach ($bills->slice(0, -1) as $bill) {
                        $this->payBillFully(
                            $paymentService,
                            $customer,
                            $bill,
                            $admin
                        );
                    }

                    $lastBill = $bills->last();

                    $overpayment = Decimal::add((string) $lastBill->total_charges, '1000.00');

                    $paymentService->recordAndAllocate(
                        customer: $customer,
                        bill: $lastBill,
                        amount: $overpayment,
                        method: 'MPESA',
                        paidAt: Carbon::create(
                            2026,
                            10,
                            10,
                            12
                        ),
                        recordedBy: $admin,
                        transactionReference: self::mpesaCode('credit-'.$customer->customer_number),
                        notes: 'DEMO: payment with unallocated credit'
                    );

                    continue;
                }

                /*
                 * -------------------------------------------------
                 * DEMO-0369 -> DEMO-0393
                 *
                 * 25 customers:
                 * EVERY BILL COMPLETELY UNPAID.
                 * -------------------------------------------------
                 */
                if ($number <= 393) {
                    continue;
                }

                /*
                 * -------------------------------------------------
                 * DEMO-0394 -> DEMO-0400
                 *
                 * 7 deliberately high-overdue accounts.
                 *
                 * No payments at all.
                 *
                 * These remain easy to identify when testing
                 * arrears/account screens.
                 * -------------------------------------------------
                 */
            }
        });

        $this->command->info(
            'Created DEMO payment and allocation data.'
        );
    }

    private function payBillFully(
        PaymentService $paymentService,
        Customer $customer,
        Bill $bill,
        User $admin
    ): void {
        /*
         * Use a plausible payment date after the bill period.
         */
        $paidAt = Carbon::parse($bill->billing_period)
            ->addDays(10)
            ->setTime(12, 0);

        $paymentService->recordAndAllocate(
            customer: $customer,
            bill: $bill,
            amount: (string) $bill->total_charges,
            method: 'MPESA',
            paidAt: $paidAt,
            recordedBy: $admin,
            transactionReference: self::mpesaCode('bill-'.$bill->bill_number),
            notes: 'DEMO: full bill payment'
        );
    }

    /**
     * A demo M-Pesa code in the real shape (10 letters and digits, as PaymentService requires), stable for the
     * same seed so a re-run reuses it. "DM" marks it as demo data.
     */
    private static function mpesaCode(string $seed): string
    {
        return 'DM'.strtoupper(substr(hash('sha256', $seed), 0, 8));
    }
}
