<?php

namespace Tests\Unit;

use App\Support\Decimal;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccountSnapshotTestCase;

final class AccountSnapshotTest extends AccountSnapshotTestCase
{
    public function test_summary_is_one_statement_without_join_multiplication_or_decimal_loss(): void
    {
        $customer = $this->fixture->customer;
        $excluded = $this->fixture->createCustomer();
        $active = $this->fixture->connection($customer);
        $disconnected = $this->fixture->connection($customer, 'DISCONNECTED');
        $other = $this->fixture->connection($excluded);
        $time = '2026-01-01 10:00:00';
        $small = $this->fixture->bill($active, '2026-01-01', '0.30', $time, 'PAID');
        $unpaid = $this->fixture->bill($disconnected, '2026-01-01', '0.80', $time, 'VOID');
        $large = $this->fixture->bill($active, '2026-02-01', '9999999999.99', $time);
        $otherBill = $this->fixture->bill($other, '2026-01-01', '900.00', $time);
        $first = $this->fixture->payment($customer, $active, '0.10', $time);
        $second = $this->fixture->payment($customer, null, '0.25', $time);
        $third = $this->fixture->payment($customer, $disconnected, '0.50', $time);
        $this->fixture->payment($customer, null, '9999999999.97', $time);
        $otherPayment = $this->fixture->payment($excluded, $other, '900.00', $time);
        $this->fixture->allocate($first, $small, '0.10');
        $this->fixture->allocate($second, $small, '0.25');
        $this->fixture->allocate($third, $unpaid, '0.15');
        $this->fixture->allocate($third, $large, '0.00');
        // Preserve the existing ownership formulas even for anomalous cross-owner allocations.
        $this->fixture->allocate($third, $otherBill, '0.20');
        $this->fixture->allocate($otherPayment, $large, '0.10');
        foreach (['OPENING_BALANCE' => '0.20', 'DEBIT_ADJUSTMENT' => '0.10', 'CREDIT_ADJUSTMENT' => '0.05'] as $type => $amount) {
            $this->fixture->adjustment($customer, $type, $amount, '2026-01-01', $time);
        }
        $this->fixture->adjustment($excluded, 'DEBIT_ADJUSTMENT', '500.00', '2026-01-01', $time);

        [$summary, $queries] = $this->capture(fn () => $this->service->summary($customer));
        self::assertCount(1, $queries);
        self::assertSame([
            'total_billed' => '10000000001.09',
            'total_payments_received' => '10000000000.82',
            'total_allocated' => '0.70',
            'unallocated_credit' => '10000000000.12',
            'total_outstanding' => '10000000000.54',
            'service_fee_outstanding' => '0.00',
            'account_balance' => '0.52',
        ], $summary);
        $bills = $this->service->bills($customer);
        $payments = $this->service->payments($customer);
        self::assertSame($summary['total_billed'], $this->service->totalBilled($bills));
        self::assertSame($summary['total_payments_received'], $this->service->totalPaymentsReceived($payments));
        self::assertSame($summary['total_allocated'], $this->service->totalAllocated($payments));
        self::assertSame($summary['unallocated_credit'], $this->service->unallocatedCredit($payments));
        self::assertSame($summary['total_outstanding'], $this->service->totalOutstanding($bills));
        self::assertSame($summary['account_balance'], $this->service->accountBalance($customer));
        $ledger = $this->fixture->expectedLedger($customer);
        self::assertSame($summary['account_balance'], $ledger[array_key_last($ledger)]['balance']);
    }

    public function test_outstanding_is_clamped_per_bill_but_payment_credit_is_clamped_per_account(): void
    {
        $customer = $this->fixture->customer;
        $connection = $this->fixture->connection($customer);
        $time = '2026-01-01 10:00:00';
        $overpaid = $this->fixture->bill($connection, '2026-01-01', '0.30', $time);
        $this->fixture->bill($connection, '2026-02-01', '0.80', $time);
        $payment = $this->fixture->payment($customer, null, '0.10', $time);
        $this->fixture->payment($customer, null, '0.25', $time);
        $this->fixture->allocate($payment, $overpaid, '0.40');
        $summary = $this->service->summary($customer);
        self::assertSame('0.80', $summary['total_outstanding']);
        self::assertSame('0.00', $summary['unallocated_credit']);
        self::assertSame('0.75', $summary['account_balance']);

        DB::table('payment_allocations')->where('payment_id', $payment)->update(['amount' => '0.00']);
        $summary = $this->service->summary($customer);
        self::assertSame('1.10', $summary['total_outstanding']);
        self::assertSame('0.35', $summary['unallocated_credit']);
        self::assertSame('0.75', $summary['account_balance'], 'Allocations do not change overall balance.');
    }

    public function test_empty_credit_and_batch_balances_preserve_api_and_use_one_snapshot(): void
    {
        $empty = $this->fixture->customer;
        [$summary, $queries] = $this->capture(fn () => $this->service->summary($empty));
        self::assertCount(1, $queries);
        self::assertSame(array_fill_keys([
            'total_billed', 'total_payments_received', 'total_allocated', 'unallocated_credit', 'total_outstanding', 'service_fee_outstanding', 'account_balance',
        ], '0.00'), $summary);
        $credit = $this->fixture->createCustomer('INACTIVE');
        $this->fixture->payment($credit, null, '0.10', '2026-01-01 10:00:00');
        $this->fixture->adjustment($credit, 'CREDIT_ADJUSTMENT', '10.01', '2026-01-01', '2026-01-01 10:00:00');
        $ids = [$credit->id, $empty->id, -1];
        for ($i = 0; $i < 50; $i++) {
            $ids[] = $this->fixture->createCustomer()->id;
        }
        $input = (function () use ($ids) {
            yield from $ids;
            yield from $ids;
        })();
        [$balances, $queries] = $this->capture(fn () => $this->service->accountBalances($input));
        self::assertCount(1, $queries);
        self::assertSame($ids, $balances->keys()->all());
        self::assertSame('-10.11', $balances->get($credit->id));
        self::assertSame('0.00', $balances->get(-1));
        self::assertCount(1, $balances->except($credit->id)->unique());
        [$balance, $queries] = $this->capture(fn () => $this->service->accountBalance($credit));
        self::assertCount(1, $queries);
        self::assertSame('-10.11', $balance);
        self::assertSame('-10.11', $this->service->summary($credit)['account_balance']);
        [$balances, $queries] = $this->capture(fn () => $this->service->accountBalances([]));
        self::assertSame([], $queries);
        self::assertTrue($balances->isEmpty());
    }

    public function test_large_sparse_balance_batches_do_not_multiply_postgresql_bound_parameters(): void
    {
        $customer = $this->fixture->customer;
        $this->fixture->adjustment($customer, 'CREDIT_ADJUSTMENT', '0.01', '2026-01-01', '2026-01-01 10:00:00');
        $ids = [$customer->id, ...range(-23000, -1)];
        [$balances, $queries] = $this->capture(fn () => $this->service->accountBalances([...$ids, $customer->id]));
        self::assertCount(1, $queries);
        self::assertLessThanOrEqual(65535, count($queries[0]['bindings']));
        self::assertSame($ids, $balances->keys()->all());
        self::assertSame('-0.01', $balances->get($customer->id));
        self::assertSame(['0.00'], $balances->except($customer->id)->unique()->values()->all());
    }

    public function test_full_ledger_and_every_page_use_calendar_date_time_type_and_id_tiebreakers(): void
    {
        $customer = $this->fixture->customer;
        $first = $this->fixture->connection($customer);
        $second = $this->fixture->connection($customer, 'DISCONNECTED');
        $late = $this->fixture->connection($customer);
        $time = '2026-01-01 10:00:00';
        $backdated = $this->fixture->adjustment($customer, 'OPENING_BALANCE', '0.20', '2025-12-31', '2028-01-01 10:00:00', reference: 'BACKDATED');
        $this->fixture->payment($customer, null, '0.10', '2026-01-01 08:00:00', 'EARLY');
        $billOne = $this->fixture->bill($first, '2026-01-01', '0.30', $time);
        $billTwo = $this->fixture->bill($second, '2026-01-01', '0.40', $time);
        $this->fixture->payment($customer, $first, '0.15', $time, 'TIE-1');
        $this->fixture->payment($customer, $second, '0.25', $time, 'TIE-2');
        $this->fixture->adjustment($customer, 'DEBIT_ADJUSTMENT', '0.03', '2026-01-01', $time, reference: 'DEBIT');
        $this->fixture->adjustment($customer, 'CREDIT_ADJUSTMENT', '0.02', '2026-01-01', $time, reference: 'CREDIT');
        $lateBill = $this->fixture->bill($late, '2026-01-01', '0.50', '2026-01-01 18:00:00');
        $this->fixture->payment($customer, null, '0.07', '2026-01-01 19:00:00', 'LATE');
        $this->fixture->bill($first, '2026-02-01', '0.60', '2026-02-02 10:00:00');
        $expected = $this->fixture->expectedLedger($customer);
        $billReferences = DB::table('bills')->whereIn('id', [$billOne, $billTwo, $lateBill])->pluck('bill_number', 'id');
        self::assertSame([
            'BACKDATED', 'EARLY', $billReferences[$billOne], $billReferences[$billTwo],
            'TIE-1', 'TIE-2', 'DEBIT', 'CREDIT', $billReferences[$lateBill], 'LATE',
        ], array_slice(array_column($expected, 'reference'), 0, 10));
        self::assertSame($expected, $this->fullLedger($customer));
        // The UTC instant is kept (shown on its Nairobi business day).
        self::assertSame('08:00:00', $this->service->ledger($customer)->firstWhere('reference', 'EARLY')['date']->copy()->utc()->format('H:i:s'));
        $this->assertAllPages($expected, 3);
        self::assertSame('BACKDATED', DB::table('account_adjustments')->where('id', $backdated)->value('reference'));
        LengthAwarePaginator::currentPageResolver(fn ($name) => $name === 'independentStatementPage' ? 2 : 9);
        $page = $this->service->paginatedLedger($customer, 3, 'independentStatementPage');
        self::assertSame(2, $page->currentPage());
        self::assertSame(array_slice($expected, 3, 3), $page->items());
        self::assertStringContainsString('independentStatementPage=3', $page->nextPageUrl());
    }

    public function test_empty_and_out_of_range_pages_keep_the_snapshot_total_with_one_read(): void
    {
        $customer = $this->fixture->customer;
        foreach ([1, 8] as $number) {
            [$page, $queries] = $this->capture(fn () => $this->page($customer, $number));
            self::assertCount(1, $queries);
            self::assertSame(0, $page->total());
            self::assertSame(1, $page->lastPage());
            self::assertSame([], $page->items());
        }
        $this->fixture->adjustment($customer, 'CREDIT_ADJUSTMENT', '0.01', '1990-01-01', '2026-01-01 10:00:00');
        [$page, $queries] = $this->capture(fn () => $this->page($customer, 8));
        self::assertCount(1, $queries);
        self::assertSame(1, $page->total());
        self::assertSame([], $page->items());
        self::assertSame('-0.01', $this->page($customer, 1)->items()[0]['balance']);
    }

    public function test_long_history_and_arbitrary_old_corrections_recompute_every_page_balance(): void
    {
        $history = $this->fixture->history(73, 2, 5);
        $customer = $this->fixture->customer;
        $expected = $this->fixture->expectedLedger($customer);
        self::assertCount(657, $expected);
        self::assertSame($expected, $this->fullLedger($customer));
        $this->assertAllPages($expected, 37);
        $before = $this->page($customer, 12, 37)->items();
        DB::transaction(function () use ($history, $customer): void {
            DB::table('bills')->where('id', $history['bills'][0])->update([
                'total_charges' => '17.03', 'status' => 'VOID', 'created_at' => '2029-01-01 12:00:00',
            ]);
            DB::table('payment_allocations')->where('bill_id', $history['bills'][0])->update(['amount' => '0.00']);
            DB::table('payments')->where('id', $history['payments'][array_key_last($history['payments'])])->update([
                'amount' => '50000.07', 'paid_at' => '1989-12-31 12:00:00',
            ]);
            DB::table('account_adjustments')->where('id', $history['adjustments'][array_key_last($history['adjustments'])])->update([
                'amount' => '0.33', 'adjustment_date' => '1990-02-01', 'created_at' => '2029-01-01 10:00:00',
            ]);
            DB::table('account_adjustments')->where('id', $history['adjustments'][0])->delete();
            $this->fixture->adjustment($customer, 'OPENING_BALANCE', '0.15', '1988-01-01', '2030-01-01 10:00:00');
        });
        $corrected = $this->fixture->expectedLedger($customer);
        self::assertNotSame($before, $this->page($customer, 12, 37)->items());
        self::assertSame($corrected, $this->fullLedger($customer));
        $this->assertAllPages($corrected, 37);
        $final = $corrected[array_key_last($corrected)]['balance'];
        self::assertSame($final, $this->service->summary($customer)['account_balance']);
        self::assertSame($final, $this->service->accountBalance($customer));
        self::assertLessThan(0, Decimal::compare($final, '0.00'));
    }

    private function assertAllPages(array $expected, int $perPage): void
    {
        $last = max(1, (int) ceil(count($expected) / $perPage));
        $all = [];
        for ($number = 1; $number <= $last + 1; $number++) {
            [$page, $queries] = $this->capture(fn () => $this->page($this->fixture->customer, $number, $perPage));
            self::assertCount(1, $queries);
            self::assertSame(count($expected), $page->total());
            self::assertSame($last, $page->lastPage());
            self::assertSame($number, $page->currentPage());
            self::assertSame(array_slice($expected, ($number - 1) * $perPage, $perPage), $page->items(), 'Page '.$number);
            array_push($all, ...$page->items());
        }
        self::assertSame($expected, $all);
    }
}
