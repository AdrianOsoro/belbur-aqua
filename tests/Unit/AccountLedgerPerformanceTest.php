<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\DB;
use Tests\Support\AccountLedgerPerformanceQueries;
use Tests\Support\AccountSnapshotTestCase;

final class AccountLedgerPerformanceTest extends AccountSnapshotTestCase
{
    public function test_benchmark_alternatives_have_exact_page_parity_before_and_after_old_corrections(): void
    {
        $history = $this->fixture->history(31, 3, 6);
        // Nullable historical timestamps must not be lost by an opening-boundary optimization.
        DB::table('bills')->where('id', $history['bills'][0])->update(['created_at' => null]);
        DB::table('account_adjustments')->where('id', $history['adjustments'][0])->update(['created_at' => null]);
        $this->assertAlternatives();
        DB::transaction(function () use ($history): void {
            DB::table('bills')->where('id', $history['bills'][0])->update(['total_charges' => '0.17']);
            DB::table('payments')->where('id', $history['payments'][array_key_last($history['payments'])])
                ->update(['amount' => '5000.03', 'paid_at' => '1988-01-01 10:00:00']);
            $this->fixture->adjustment($this->fixture->customer, 'CREDIT_ADJUSTMENT', '0.01', '1987-01-01', '2030-01-01 10:00:00');
        });
        $this->assertAlternatives();
    }

    public function test_benchmark_alternatives_keep_totals_for_an_empty_account(): void
    {
        $this->assertAlternatives();
    }

    private function assertAlternatives(): void
    {
        $customer = $this->fixture->customer;
        $entries = $this->fixture->expectedLedger($customer);
        self::assertSame($entries, $this->fullLedger($customer));
        $perPage = 17;
        $last = max(1, (int) ceil(count($entries) / $perPage));
        foreach (range(1, $last + 1) as $page) {
            $expected = ['total' => count($entries), 'rows' => array_slice($entries, ($page - 1) * $perPage, $perPage)];
            foreach (['legacy', 'production', 'windowCount', 'openingPage'] as $method) {
                [$actual, $queries] = $this->capture(fn () => AccountLedgerPerformanceQueries::$method($this->service, $customer, $page, $perPage));
                self::assertSame($expected, $actual, $method.' page '.$page);
                self::assertCount($method === 'legacy' ? 2 : 1, $queries);
            }
        }
    }
}
