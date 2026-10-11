<?php

namespace Database\Seeders;

use App\Models\Bill;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentService;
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

            if ($customers->count() !== 400) {
                throw new RuntimeException(
                    'Expected exactly 400 billed DEMO customers.'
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

                if ($bills->count() !== 4) {
                    throw new RuntimeException(
                        "Expected 4 bills for {$customer->customer_number}; ".
                        "found {$bills->count()}."
                    );
                }

                /*
                 * -------------------------------------------------
                 * DEMO-0001 -> DEMO-0250
                 *
                 * 250 customers:
                 * ALL FOUR BILLS FULLY PAID.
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
                 * JUL/AUG/SEP paid.
                 * OCT remains completely unpaid.
                 * -------------------------------------------------
                 */
                if ($number <= 320) {

                    foreach ($bills->take(3) as $bill) {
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
                 * JUL/AUG/SEP paid.
                 * OCT receives only 50%.
                 * -------------------------------------------------
                 */
                if ($number <= 360) {

                    foreach ($bills->take(3) as $bill) {
                        $this->payBillFully(
                            $paymentService,
                            $customer,
                            $bill,
                            $admin
                        );
                    }

                    $lastBill = $bills->last();

                    $partialAmount = round(
                        (float) $lastBill->total_charges * 0.50,
                        2
                    );

                    $paymentService->recordAndAllocate(
                        customer: $customer,
                        bill: $lastBill,
                        amount: number_format(
                            $partialAmount,
                            2,
                            '.',
                            ''
                        ),
                        method: 'MPESA',
                        paidAt: Carbon::create(
                            2026,
                            10,
                            10,
                            12
                        ),
                        recordedBy: $admin,
                        transactionReference:
                            'DEMO-PARTIAL-'.$customer->customer_number,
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
                 * JUL/AUG/SEP fully paid.
                 * OCT payment exceeds OCT bill by KSh 1,000.
                 *
                 * The bill becomes PAID and KSh 1,000 remains
                 * unallocated customer credit.
                 * -------------------------------------------------
                 */
                if ($number <= 368) {

                    foreach ($bills->take(3) as $bill) {
                        $this->payBillFully(
                            $paymentService,
                            $customer,
                            $bill,
                            $admin
                        );
                    }

                    $lastBill = $bills->last();

                    $overpayment =
                        (float) $lastBill->total_charges
                        + 1000.00;

                    $paymentService->recordAndAllocate(
                        customer: $customer,
                        bill: $lastBill,
                        amount: number_format(
                            $overpayment,
                            2,
                            '.',
                            ''
                        ),
                        method: 'MPESA',
                        paidAt: Carbon::create(
                            2026,
                            10,
                            10,
                            12
                        ),
                        recordedBy: $admin,
                        transactionReference:
                            'DEMO-CREDIT-'.$customer->customer_number,
                        notes: 'DEMO: payment with unallocated credit'
                    );

                    continue;
                }

                /*
                 * -------------------------------------------------
                 * DEMO-0369 -> DEMO-0393
                 *
                 * 25 customers:
                 * ALL FOUR BILLS COMPLETELY UNPAID.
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
        $paidAt = $bill->billing_period
            ->copy()
            ->addDays(10)
            ->setTime(12, 0);

        $paymentService->recordAndAllocate(
            customer: $customer,
            bill: $bill,
            amount: $bill->total_charges,
            method: 'MPESA',
            paidAt: $paidAt,
            recordedBy: $admin,
            transactionReference:
                'DEMO-'.$bill->bill_number,
            notes: 'DEMO: full bill payment'
        );
    }
}