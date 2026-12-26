<?php

namespace App\Support;

use App\Models\Bill;
use App\Models\Connection;
use Illuminate\Support\Str;

/**
 * Everything a printed water bill says, worked out once: the browser printout
 * (resources/views/documents/partials/bill-content.blade.php) and the month's PDF (BillsPdf, Typst) both print
 * these, so the two can never word a bill differently.
 */
final class BillPrintout
{
    /**
     * @param  array{bill: Bill, paid: string, outstanding: string, creditCovers?: string, accountBalance: string}  $document  from BillingDocuments
     * @return array<string, mixed>
     */
    public static function of(array $document): array
    {
        $bill = $document['bill'];
        $customer = $bill->connection->customer;
        $money = fn (string $amount): string => 'KES '.Decimal::format($amount);
        [$paid, $outstanding, $balance] = [$document['paid'], $document['outstanding'], $document['accountBalance']];
        $creditCovers = $document['creditCovers'] ?? '0';
        // The headline is everything owed, as the bill text's TOTAL DUE: with only this bill's amount there, a
        // customer with an imported balance read "KES 1,517.50" on paper and "TOTAL DUE KES 50,789.50" by text.
        $totalToPay = Decimal::compare($balance, '0') > 0 ? $balance : '0.00';
        $earlier = Decimal::subtract($totalToPay, $outstanding);
        $toPay = Decimal::wholeUp($totalToPay);
        $rounded = Decimal::compare($toPay, $totalToPay) > 0;
        $nothingToPay = Decimal::compare($totalToPay, '0') === 0;
        $estimated = (bool) $bill->meterReading?->is_estimated;
        $months = (int) $bill->months_covered;
        $ways = PaymentInstructions::ways($customer);

        return [
            'bill_number' => $bill->bill_number,
            'month' => $bill->billing_period->format('F Y'),
            'estimated' => $estimated,
            // Whole shillings, rounded up, as in the bill text; the lines below keep their cents.
            'total_to_pay' => $money($toPay),
            'total_note' => match (true) {
                $nothingToPay => Decimal::compare($balance, '0') < 0 ? 'Nothing to pay: covered by your credit' : 'Nothing to pay: paid in full',
                Decimal::compare($earlier, '0') > 0 => 'This bill '.$money($outstanding).' + earlier balance '.$money($earlier).($rounded ? ', rounded up' : ''),
                $rounded => $money($totalToPay).' rounded up',
                default => null,
            },
            'pay_by' => $nothingToPay ? 'Nothing to pay' : $bill->due_date->format('j M Y'),
            'customer_name' => $customer->name,
            'customer_number' => $customer->customer_number,
            'phone' => $customer->phone,
            'connection_number' => $bill->connection->connection_number,
            'zone' => $bill->connection->zone,
            // An empty cell Excel saved as a number ("0", "0.0") is kept as imported, but not printed.
            'address' => Connection::usableAddress($bill->connection->address) ? $bill->connection->address : null,
            'meter_number' => $bill->meterReading?->meterInstallation?->meter->meter_number ?? '—',
            'issued' => $bill->created_at?->timezone(BusinessDate::timezone())->format('j M Y') ?? '—',
            'due_date' => $bill->due_date->format('j M Y'),
            'previous_reading' => (string) $bill->previous_reading,
            'current_reading' => (string) $bill->current_reading,
            // As people write them ("2.1", not "2.1000"): the browser printout shows the raw values on a meter dial.
            'previous_shown' => Decimal::quantity((string) $bill->previous_reading),
            'current_shown' => Decimal::quantity((string) $bill->current_reading),
            'current_label' => ($estimated ? 'ESTIMATED reading' : 'Current reading')
                .($bill->meterReading?->reading_date ? ' ('.$bill->meterReading->reading_date->format('j M Y').')' : ''),
            'water_used' => Decimal::quantity((string) $bill->consumption),
            'water_line' => is_array($bill->water_bands)
                ? 'Water: '.Decimal::quantity((string) $bill->consumption).' m³, band by band'
                : 'Water: '.Decimal::quantity((string) $bill->consumption).' m³ × '.$money((string) $bill->rate_per_m3).'/m³',
            'water_charge' => $money((string) $bill->consumption_charge),
            // A step-by-step tariff: each band's part, which add up to the water charge ("4 m³ from 0 to 4 m³ ×
            // KES 95.00/m³ ... KES 380.00"). Empty on a whole-band bill.
            'water_bands' => array_map(fn (array $band): array => [
                'line' => Decimal::quantity((string) $band['m3']).' m³ ('.Decimal::quantity((string) $band['from']).' to '
                    .($band['to'] !== null ? Decimal::quantity((string) $band['to']) : 'more').' m³) × '.$money((string) $band['rate']).'/m³',
                'charge' => $money((string) $band['charge']),
            ], is_array($bill->water_bands) ? $bill->water_bands : []),
            // Topped up, the bill is exactly the minimum for its months: "Minimum charge (bills are at least KES
            // 300.00 a month)".
            'minimum_line' => Decimal::compare((string) $bill->minimum_top_up, '0') > 0
                ? 'Minimum charge (bills are at least '.$money(bcdiv((string) $bill->total_charges, (string) max(1, $months), 2)).' a month'.($months > 1 ? ', for '.$months.' months' : '').')'
                : null,
            'minimum_top_up' => Decimal::compare((string) $bill->minimum_top_up, '0') > 0 ? $money((string) $bill->minimum_top_up) : null,
            // Levies, each its own line: "Sewerage levy (10% of the water charge)  KES 207.50".
            'levies' => array_map(fn (array $levy): array => [
                'line' => $levy['name'].' ('.Decimal::quantity((string) $levy['percent']).'% of the water charge)',
                'amount' => $money((string) $levy['amount']),
            ], is_array($bill->levies) ? $bill->levies : []),
            'standing_line' => 'Standing fee'.($months > 1 ? ' ('.$months.' months: no reading for '.($months - 1).' '.Str::plural('month', $months - 1).')' : ''),
            'standing_fee' => $money((string) $bill->standing_fee),
            'bill_total' => $money((string) $bill->total_charges),
            'paid' => $money($paid),
            'credit_covers' => Decimal::compare($creditCovers, '0') > 0 ? $money($creditCovers) : null,
            'amount_due' => $money($outstanding),
            'balance' => match (Decimal::compare($balance, '0')) {
                1 => $money($balance).' owed',
                -1 => $money(ltrim($balance, '-')).' credit',
                default => 'settled',
            },
            'estimate_basis' => $estimated ? (string) $bill->meterReading->estimate_basis : null,
            // The early payment discount it offers (billing engine, part 3), while it can still be earned.
            'early_discount' => $bill->early_discount_by !== null && Decimal::compare((string) $bill->early_discount_amount, '0') > 0
                && ! $nothingToPay && $bill->early_discount_by->toDateString() >= BusinessDate::today()->toDateString()
                ? 'Pay this bill in full by '.$bill->early_discount_by->format('j M Y').' and get '.$money((string) $bill->early_discount_amount).' off (a discount on the water charge, credited to your account).'
                : null,
            'paybill' => $ways[0]['paybill'] ?? null,
            'account' => $ways[0]['account'] ?? null,
            'paybill_recommended' => $ways[0]['recommended'] ?? false,
            // The second Paybill, when customers are offered two; null otherwise.
            'other_paybill' => $ways[1]['paybill'] ?? null,
            'other_account' => $ways[1]['account'] ?? null,
        ];
    }
}
