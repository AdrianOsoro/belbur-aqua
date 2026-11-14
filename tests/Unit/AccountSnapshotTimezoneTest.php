<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\DB;
use Tests\Support\AccountLedgerPerformanceQueries;
use Tests\Support\AccountSnapshotTestCase;

final class AccountSnapshotTimezoneTest extends AccountSnapshotTestCase
{
    public function test_business_day_ledger_dates_ordering_and_page_balances_do_not_depend_on_the_database_session_timezone(): void
    {
        $originalTimezone = $this->sessionTimezone();
        try {
            DB::statement("SET TIME ZONE 'Africa/Nairobi'");
            self::assertSame('UTC', config('app.timezone'));
            self::assertSame('UTC', date_default_timezone_get());
            [$references, $nearMidnight] = $this->seedBoundaryEntries();
            $customer = $this->fixture->customer;

            // Prove the connection really returns a different calendar date and
            // offset: neither bootstrap nor fixture creation may reset it to UTC.
            self::assertSame('Africa/Nairobi', $this->sessionTimezone());
            $local = DB::selectOne('SELECT CAST(paid_at AS DATE) AS session_date, EXTRACT(TIMEZONE FROM paid_at) AS offset_seconds FROM payments WHERE id = ?', [$nearMidnight]);
            self::assertSame('2026-01-02', $local->session_date);
            self::assertSame(10800, (int) $local->offset_seconds);

            $expected = $this->fixture->expectedLedger($customer);
            // These explicit expectations do not reuse the SQL projection or
            // allow a matching bug in the PHP oracle to bless a wrong ordering.
            self::assertSame($references, array_column($expected, 'reference'));
            self::assertSame([
                // Statement dates are Nairobi business days: 21:30 UTC on 1 Jan is 00:30 on 2 Jan.
                ...array_fill(0, 8, '2026-01-01'), ...array_fill(0, 6, '2026-01-02'),
            ], array_column($expected, 'date'));
            self::assertSame([
                '2.00', '12.00', '11.00', '11.30', '11.20', '11.00', '10.95',
                '11.10', '10.70', '13.70', '13.20', '13.18', '17.18', '17.15',
            ], array_column($expected, 'balance'));

            foreach (['Africa/Nairobi', 'UTC'] as $timezone) {
                DB::selectOne("SELECT set_config('TimeZone', ?, false)", [$timezone]);
                self::assertSame($expected, $this->fixture->expectedLedger($customer));
                self::assertSame($expected, $this->fullLedger($customer));
                $lastUtcPayment = $this->service->ledger($customer)->firstWhere('reference', 'BEFORE-UTC-MIDNIGHT');
                // The same instant, shown on its Nairobi business day.
                self::assertSame('2026-01-01 23:59:59+00:00', $lastUtcPayment['date']->copy()->utc()->format('Y-m-d H:i:sP'));
                self::assertSame('2026-01-02', $lastUtcPayment['date']->toDateString());
                self::assertSame('17.15', $this->service->summary($customer)['account_balance']);
                self::assertSame('17.15', $this->service->accountBalance($customer));

                // Single-entry pages and boundaries across timestamp/type ties,
                // midnight and the last/out-of-range page must all retain parity.
                foreach ([1, 4] as $perPage) {
                    $last = (int) ceil(count($expected) / $perPage);
                    foreach (range(1, $last + 1) as $page) {
                        $slice = ['total' => count($expected), 'rows' => array_slice($expected, ($page - 1) * $perPage, $perPage)];
                        foreach (['production', 'legacy', 'windowCount', 'openingPage'] as $method) {
                            [$actual, $queries] = $this->capture(fn () => AccountLedgerPerformanceQueries::$method($this->service, $customer, $page, $perPage));
                            self::assertSame($slice, $actual, $timezone.' '.$method.' page '.$page.' size '.$perPage);
                            self::assertCount($method === 'legacy' ? 2 : 1, $queries);
                        }
                    }
                }
                self::assertSame($timezone, $this->sessionTimezone(), 'Ledger reads must not change the caller session timezone.');
            }
        } finally {
            DB::selectOne("SELECT set_config('TimeZone', ?, false)", [$originalTimezone]);
        }
        self::assertSame($originalTimezone, $this->sessionTimezone());
    }

    private function seedBoundaryEntries(): array
    {
        $customer = $this->fixture->customer;
        $first = $this->fixture->connection($customer);
        $second = $this->fixture->connection($customer, 'DISCONNECTED');
        $third = $this->fixture->connection($customer);
        $this->fixture->adjustment($customer, 'OPENING_BALANCE', '2.00', '2026-01-01', '2026-01-01 19:45:00', reference: 'OPENING');
        $bill = $this->fixture->bill($first, '2026-01-01', '10.00', '2026-01-01 20:00:00');
        // Include an offset-free application timestamp as well as explicit offsets.
        $this->fixture->payment($customer, null, '1.00', '2026-01-01 20:15:00', 'EARLY-PAYMENT');
        $tieBill = $this->fixture->bill($second, '2026-01-01', '0.30', '2026-01-01 20:30:00');
        $this->fixture->payment($customer, $first, '0.10', '2026-01-01 23:30:00+03:00', 'TIE-NAIROBI-OFFSET');
        $this->fixture->payment($customer, $second, '0.20', '2026-01-01 20:30:00+00:00', 'TIE-UTC-OFFSET');
        $this->fixture->adjustment($customer, 'CREDIT_ADJUSTMENT', '0.05', '2026-01-01', '2026-01-01 20:30:00', reference: 'TIE-CREDIT');
        $this->fixture->adjustment($customer, 'DEBIT_ADJUSTMENT', '0.15', '2026-01-01', '2026-01-01 20:30:00', reference: 'TIE-DEBIT');
        $this->fixture->payment($customer, null, '0.40', '2026-01-01 21:30:00+00:00', 'NAIROBI-AFTER-MIDNIGHT');
        $lateBill = $this->fixture->bill($third, '2026-01-01', '3.00', '2026-01-01 22:00:00');
        $nearMidnight = $this->fixture->payment($customer, null, '0.50', '2026-01-01 23:59:59+00:00', 'BEFORE-UTC-MIDNIGHT');
        $this->fixture->payment($customer, null, '0.02', '2026-01-02 00:00:00+00:00', 'AT-UTC-MIDNIGHT');
        $this->fixture->adjustment($customer, 'DEBIT_ADJUSTMENT', '4.00', '2026-01-02', '2026-01-02 00:00:00', reference: 'NEXT-DAY-DEBIT');
        $this->fixture->payment($customer, null, '0.03', '2026-01-02 00:30:00+00:00', 'AFTER-UTC-MIDNIGHT');
        $bills = DB::table('bills')->whereIn('id', [$bill, $tieBill, $lateBill])->pluck('bill_number', 'id');

        return [[
            'OPENING', $bills[$bill], 'EARLY-PAYMENT', $bills[$tieBill],
            'TIE-NAIROBI-OFFSET', 'TIE-UTC-OFFSET', 'TIE-CREDIT', 'TIE-DEBIT',
            // The late bill was issued at 01:00 on 2 Jan in Nairobi: it is dated that day, after the 00:30 payment.
            'NAIROBI-AFTER-MIDNIGHT', $bills[$lateBill], 'BEFORE-UTC-MIDNIGHT',
            'AT-UTC-MIDNIGHT', 'NEXT-DAY-DEBIT', 'AFTER-UTC-MIDNIGHT',
        ], $nearMidnight];
    }

    private function sessionTimezone(): string
    {
        return (string) DB::selectOne("SELECT current_setting('TimeZone') AS timezone")->timezone;
    }
}
