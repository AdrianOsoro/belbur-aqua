<?php

namespace App\Imports\Customers;

use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The Google Sheet's bills and payments from before the app, to look back on and for the charts (client, 26 Dec 2026).
 *
 * Two steps, so the workbook (names, phones) never goes to the server: read() turns it into a file of amounts by
 * CustomerID, and save() on the server puts them in sheet_bills and sheet_payments. Those tables are apart from the
 * accounts: no bill, payment, balance or text is made or changed. Saving again replaces what was there.
 *
 * @phpstan-type SheetBill array{customer: string, meter: string, month: string, billed_on: string, due_on: string|null, previous: string|null, current: string|null, used: string, water_charge: string, bill: string, left: string, arrears: string|null, total_due: string|null, paid: string|null}
 * @phpstan-type SheetPayment array{customer: string, paid_on: string, amount: string, reference: string|null, month: string|null, corrected: bool}
 */
final class SheetHistoryImport
{
    use ReadsBillingWorkbook;

    /** A payment dated further than this from the month it was for has a mistyped year (2020 or 2029 for 2026). */
    private const WRONG_YEAR_DAYS = 300;

    /** @return array{bills: list<SheetBill>, payments: list<SheetPayment>, skipped: int} */
    public function read(string $workbook): array
    {
        return $this->rows($this->sheets($workbook, ['Customers', 'Readings_Bills', 'Payments_Log']));
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $sheets  rows by sheet name, each keyed by its header
     * @return array{bills: list<SheetBill>, payments: list<SheetPayment>, skipped: int} skipped: rows with an amount but no customer, month or date
     */
    public function rows(array $sheets): array
    {
        $skipped = 0;
        $bills = [];
        foreach ($sheets['Readings_Bills'] ?? [] as $row) {
            $id = $this->identifier($row['CustomerID'] ?? null);
            $bill = $this->number($row['Bill'] ?? null, 2);
            $month = $this->monthKey($row['MonthKey'] ?? null);
            if ($bill === null) {
                continue;
            }
            $billedOn = $this->date($row['BillDate'] ?? null);
            if ($id === null || $month === null || $billedOn === null) {
                $skipped++;

                continue;
            }
            $left = Decimal::subtract(self::totalDue($this->number($row['TotalDue'] ?? null, 2) ?? '0.00', $this->number($row['Arrears'] ?? null, 2) ?? '0.00', $bill),
                $this->number($row['PaidAmount'] ?? null, 2) ?? '0.00');
            $bills[] = [
                'customer' => $id, 'meter' => $this->identifier($row['MeterNo'] ?? null) ?? '', 'month' => $month, 'billed_on' => $billedOn,
                'due_on' => $this->date($row['DueDate'] ?? null), 'previous' => $this->number($row['PreviousReading'] ?? null, 4), 'current' => $this->number($row['CurrentReading'] ?? null, 4),
                'used' => $this->number($row['Consumption'] ?? null, 4) ?? '0.0000', 'water_charge' => $this->number($row['ConsumptionCharge'] ?? null, 2) ?? $bill,
                'bill' => $bill, 'left' => $left, // what the customer owed after this bill and its payments
                'arrears' => $this->number($row['Arrears'] ?? null, 2), 'total_due' => $this->number($row['TotalDue'] ?? null, 2), 'paid' => $this->number($row['PaidAmount'] ?? null, 2), // as the Sheet shows them
            ];
        }

        $payments = [];
        foreach ($sheets['Payments_Log'] ?? [] as $row) {
            $amount = $this->number($row['AmountPaid'] ?? null, 2);
            if ($amount === null || Decimal::compare($amount, '0') === 0) {
                continue;
            }
            $id = $this->identifier($row['CustomerID'] ?? null);
            $date = $this->date($row['PaymentDate'] ?? null);
            if ($id === null || $date === null || Decimal::compare($amount, '0') < 0) {
                $skipped++;

                continue;
            }
            $month = $this->monthKey($this->date($row['BillMonth'] ?? null));
            $paidOn = self::rightYear($date, $month);
            $reference = mb_substr($this->text($row['MpesaRef'] ?? null), 0, 100);
            $payments[] = ['customer' => $id, 'paid_on' => $paidOn, 'amount' => $amount, 'reference' => $reference === '' ? null : $reference, 'month' => $month, 'corrected' => $paidOn !== $date];
        }

        return ['bills' => $bills, 'payments' => $payments, 'skipped' => $skipped];
    }

    /** The payment's date, with the year of the month it was for when the Sheet's year cannot be right. */
    private static function rightYear(string $date, ?string $month): string
    {
        if ($month === null) {
            return $date;
        }
        $paid = CarbonImmutable::parse($date);
        $for = CarbonImmutable::parse($month.'-01');
        if (abs($paid->diffInDays($for)) <= self::WRONG_YEAR_DAYS) {
            return $date;
        }
        $sameYear = $paid->setYear($for->year);

        return ($sameYear->lt($for) ? $sameYear->addYear() : $sameYear)->toDateString();
    }

    /**
     * What would be saved: rows matched to the app's customers and connections, up to the app's first day.
     *
     * Left out: payments after $until and bills of its month or later (the app has those itself), and payments the
     * app also has (the first days were entered in both).
     *
     * @param  array{bills: list<SheetBill>, payments: list<SheetPayment>}  $history
     * @return array{bills: list<array<string, mixed>>, payments: list<array<string, mixed>>, later: int, inApp: int, corrected: int, problems: list<string>}
     */
    public function match(array $history, CarbonImmutable $until): array
    {
        $customers = DB::table('customers')->whereNotNull('legacy_customer_id')->pluck('id', 'legacy_customer_id')->all();
        $connections = DB::table('connections')->orderBy('id')->get(['id', 'customer_id'])->groupBy('customer_id');
        $meters = [];
        foreach (DB::table('meter_installations as i')->join('meters as m', 'm.id', '=', 'i.meter_id')->join('connections as c', 'c.id', '=', 'i.connection_id')->orderBy('i.id')->get(['c.customer_id', 'c.id', 'm.meter_number']) as $row) {
            $meters[$row->customer_id.'|'.$row->meter_number] = (int) $row->id;
        }

        $problems = [];
        $later = 0;
        $bills = [];
        $lastMonth = $until->startOfMonth()->format('Y-m');
        foreach ($history['bills'] as $bill) {
            if ($bill['month'] >= $lastMonth) {
                $later++;

                continue;
            }
            $customer = $customers[$bill['customer']] ?? null;
            $own = $customer === null ? null : $connections->get($customer);
            // The meter may have been renumbered since: a customer with one connection has only that place for it.
            $connection = $customer === null ? null : ($meters[$customer.'|'.$bill['meter']] ?? ($own?->count() === 1 ? (int) $own->first()->id : null));
            // (A customer with none in the app, for want of a meter number, keeps the bill without one.)
            if ($customer === null || ($connection === null && $own !== null)) {
                $problems[] = "Bill {$bill['month']} of customer {$bill['customer']}: ".($customer === null ? 'no such customer in the app.' : 'it is not clear which of their connections it is for.');

                continue;
            }
            $key = ($connection ?? 'customer '.$customer).'|'.$bill['month'];
            if (isset($bills[$key])) {
                $problems[] = "Bill {$bill['month']} of customer {$bill['customer']}: a second bill for the same connection and month.";

                continue;
            }
            $bills[$key] = ['customer_id' => $customer, 'connection_id' => $connection, 'billing_period' => $bill['month'].'-01', 'billed_on' => $bill['billed_on'], 'due_on' => $bill['due_on'],
                'previous_reading' => $bill['previous'], 'current_reading' => $bill['current'], 'consumption' => $bill['used'], 'consumption_charge' => $bill['water_charge'],
                'total_charges' => $bill['bill'], 'unpaid' => '0.00', 'left' => $bill['left'],
                'arrears' => $bill['arrears'] ?? null, 'total_due' => $bill['total_due'] ?? null, 'paid_amount' => $bill['paid'] ?? null];
        }
        $bills = self::withUnpaid(array_values($bills));

        $inBoth = [];
        foreach (DB::table('payments')->get(['customer_id', 'amount', 'transaction_reference', 'paid_at']) as $row) {
            foreach (self::paymentKeys((int) $row->customer_id, (string) $row->amount, $row->transaction_reference, CarbonImmutable::parse((string) $row->paid_at)->setTimezone(BusinessDate::timezone())->toDateString()) as $key) {
                $inBoth[$key] = true;
            }
        }
        $payments = [];
        $inApp = 0;
        $corrected = 0;
        foreach ($history['payments'] as $payment) {
            $customer = $customers[$payment['customer']] ?? null;
            if ($customer === null) {
                $problems[] = "Payment of {$payment['paid_on']} by customer {$payment['customer']}: no such customer in the app.";

                continue;
            }
            if (array_filter(self::paymentKeys((int) $customer, $payment['amount'], $payment['reference'], $payment['paid_on']), fn (string $key): bool => isset($inBoth[$key])) !== []) {
                $inApp++;

                continue;
            }
            if ($payment['paid_on'] > $until->toDateString()) {
                $later++;

                continue;
            }
            $corrected += $payment['corrected'] ? 1 : 0;
            $payments[] = ['customer_id' => $customer, 'paid_on' => $payment['paid_on'], 'amount' => $payment['amount'], 'reference' => $payment['reference'],
                'for_month' => $payment['month'] === null ? null : $payment['month'].'-01', 'date_corrected' => $payment['corrected']];
        }

        return ['bills' => $bills, 'payments' => $payments, 'later' => $later, 'inApp' => $inApp, 'corrected' => $corrected, 'problems' => $problems];
    }

    /**
     * How much of each bill was still owed when the app took over: what the customer owed after the last bill is the
     * newest bills' (the oldest is paid first), as the app itself allocates payments. The Sheet's own "paid" on a
     * bill also covers arrears, so it does not say this.
     *
     * @param  list<array<string, mixed>>  $bills
     * @return list<array<string, mixed>>
     */
    private static function withUnpaid(array $bills): array
    {
        usort($bills, fn (array $a, array $b): int => [$a['customer_id'], $b['billing_period']] <=> [$b['customer_id'], $a['billing_period']]);
        $customer = null;
        $owed = '0.00';
        foreach ($bills as $i => $bill) {
            if ($bill['customer_id'] !== $customer) {
                $customer = $bill['customer_id'];
                $owed = $bill['left'];
            }
            if (Decimal::compare($owed, '0') > 0 && Decimal::compare($bill['total_charges'], '0') > 0) {
                $bills[$i]['unpaid'] = Decimal::compare($owed, $bill['total_charges']) < 0 ? $owed : $bill['total_charges'];
                $owed = Decimal::subtract($owed, $bills[$i]['unpaid']);
            }
            unset($bills[$i]['left']);
        }

        return $bills;
    }

    /**
     * What makes two records one payment: the customer and an M-Pesa code, or the customer, day and amount.
     *
     * @return list<string>
     */
    private static function paymentKeys(int $customer, string $amount, ?string $reference, string $day): array
    {
        $code = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $reference));
        $keys = [$customer.'|'.$day.'|'.Decimal::normalize($amount)];
        if (strlen($code) >= 8 && preg_match('/\d/', $code) === 1) {
            $keys[] = $customer.'|'.$code;
        }

        return $keys;
    }

    /**
     * Replace the saved history with these rows, in one transaction.
     *
     * @param  array{bills: list<array<string, mixed>>, payments: list<array<string, mixed>>, problems: list<string>}  $matched
     */
    public function save(array $matched): void
    {
        if ($matched['problems'] !== []) {
            throw new RuntimeException('Some rows could not be matched, so nothing was saved.');
        }
        DB::transaction(function () use ($matched): void {
            DB::statement('LOCK TABLE sheet_bills, sheet_payments IN SHARE ROW EXCLUSIVE MODE');
            DB::table('sheet_bills')->delete();
            DB::table('sheet_payments')->delete();
            foreach (['sheet_bills' => $matched['bills'], 'sheet_payments' => $matched['payments']] as $table => $rows) {
                foreach (array_chunk($rows, 200) as $chunk) {
                    DB::table($table)->insert(array_map(fn (array $row): array => $row + ['created_at' => now()], $chunk));
                }
            }
            ActivityLog::record('sheet history imported', null, [], count($matched['bills']).' bills and '.count($matched['payments']).' payments from before the app brought over from the Google Sheet, to look back on. No balance changed.');
        });
    }
}
