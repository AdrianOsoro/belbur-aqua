<?php

namespace App\Imports\Customers;

use App\Support\ActivityLog;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The rest of the Google Sheet's records from before the app: connection fees, texts sent, water turned off and on,
 * meters changed; and on the bills already brought over, their arrears, total due and paid. Apart from the accounts,
 * like SheetHistoryImport's: nothing here is charged, owed or sent, and no row it did not make itself is replaced.
 *
 * @phpstan-type SheetFee array{customer: string|null, name: string, phone: string, required: string, paid: string, status: string|null, payments: list<array{paid_on: string|null, amount: string, method: string|null, notes: string|null}>}
 * @phpstan-type SheetMessage array{customer: string, sent_at: string, kind: string, phone: string|null, body: string}
 * @phpstan-type SheetEvent array{customer: string, kind: string, happened_on: string, detail: string|null}
 * @phpstan-type SheetBillDetail array{customer: string, month: string, bill: string, arrears: string|null, total_due: string|null, paid_amount: string|null}
 * @phpstan-type SheetRecords array{bills: list<SheetBillDetail>, fees: list<SheetFee>, messages: list<SheetMessage>, events: list<SheetEvent>, notes: list<string>}
 */
final class SheetRecordsImport
{
    use ReadsBillingWorkbook;

    public function __construct(private SheetHistoryImport $history) {}

    /** The Sheet's own clock (File > Settings): a text sent at 09:11 in Nairobi is logged at 22:11 the day before. */
    private const SHEET_TIMEZONE = 'America/Los_Angeles';

    private const SHEETS = ['Customers', 'Readings_Bills', 'Connection_Fees', 'Connection_Fee_Payments_Log', 'SMS_Log', 'Reconnections', 'Meter_Replacements'];

    /** @return SheetRecords */
    public function read(string $workbook): array
    {
        return $this->rows($this->sheets($workbook, self::SHEETS));
    }

    /**
     * What history:prepare-records wrote.
     *
     * @return SheetRecords
     */
    public function decode(string $json): array
    {
        /** @var SheetRecords|null $records */
        $records = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (! isset($records['bills'], $records['fees'], $records['messages'], $records['events'], $records['notes'])) {
            throw new RuntimeException('it was not written by history:prepare-records.');
        }

        return $records;
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $sheets
     * @return SheetRecords notes: rows not taken as they stand, and why
     */
    public function rows(array $sheets): array
    {
        $notes = [];

        return [
            'bills' => array_map(fn (array $bill): array => ['customer' => $bill['customer'], 'month' => $bill['month'], 'bill' => $bill['bill'],
                'arrears' => $bill['arrears'], 'total_due' => $bill['total_due'], 'paid_amount' => $bill['paid']], $this->history->rows($sheets)['bills']),
            'fees' => $this->fees($sheets['Connection_Fees'] ?? [], $sheets['Connection_Fee_Payments_Log'] ?? [], $notes),
            'messages' => $this->messages($sheets['SMS_Log'] ?? [], $notes),
            'events' => $this->events($sheets['Customers'] ?? [], $sheets['Reconnections'] ?? [], $sheets['Meter_Replacements'] ?? [], $notes),
            'notes' => $notes,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $accounts
     * @param  list<array<string, mixed>>  $log
     * @param  list<string>  $notes
     * @return list<SheetFee>
     */
    private function fees(array $accounts, array $log, array &$notes): array
    {
        $fees = [];
        foreach ($accounts as $row) {
            $name = $this->text($row['AccountKey'] ?? null);
            if ($name === '') {
                continue;
            }
            $key = self::plain($name);
            if (str_contains($name, "\t") || isset($fees[$key])) {
                $notes[] = 'Connection fee of '.strtok($name, "\t").': '.(isset($fees[$key]) ? 'listed twice, kept once.' : 'a line pasted into the name, left out.');

                continue;
            }
            $customer = $this->identifier($row['CustomerID'] ?? null);
            $status = $this->text($row['Status'] ?? null);
            $fees[$key] = [
                'customer' => $customer !== null && ctype_digit($customer) ? $customer : null, 'name' => $name, 'phone' => $this->text($row['TelNumber'] ?? null),
                'required' => $this->number($row['RequiredFee'] ?? null, 2) ?? '0.00', 'paid' => $this->number($row['TotalPaid'] ?? null, 2) ?? '0.00',
                'status' => $status === '' ? null : mb_substr($status, 0, 255), 'payments' => [],
            ];
        }
        foreach ($log as $row) {
            $amount = $this->number($row['AmountPaid'] ?? null, 2);
            $name = $this->text($row['AccountKey'] ?? null);
            if ($name === '' || $amount === null) {
                continue;
            }
            $key = self::plain($name);
            if (! isset($fees[$key])) {
                $notes[] = "Connection fee payment of {$name}: not among the fee accounts, so listed on its own.";
                $fees[$key] = ['customer' => null, 'name' => $name, 'phone' => $this->text($row['TelNumber'] ?? null), 'required' => '0.00', 'paid' => '0.00', 'status' => null, 'payments' => []];
            }
            $date = $this->date($row['PaymentDate'] ?? null);
            $written = $this->text($row['PaymentDate'] ?? null);
            // A year such as 0202 is no date to show; what was typed is kept beside it.
            if ($date !== null && $date < '2020-01-01') {
                $date = null;
            }
            $words = array_filter([$this->text($row['Notes'] ?? null), $date === null && $written !== '' ? 'Date in the Sheet: '.$written : '']);
            $fees[$key]['payments'][] = ['paid_on' => $date, 'amount' => $amount, 'method' => $this->text($row['PaymentMethod'] ?? null) ?: null, 'notes' => $words === [] ? null : implode(' · ', $words)];
        }
        foreach ($fees as $fee) {
            $logged = array_reduce($fee['payments'], fn (string $sum, array $payment): string => Decimal::add($sum, $payment['amount']), '0.00');
            if (Decimal::compare($logged, $fee['paid']) !== 0) {
                $notes[] = "Connection fee of {$fee['name']}: the Sheet says {$fee['paid']} paid, its payments come to {$logged}.";
            }
        }

        return array_values($fees);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $notes
     * @return list<SheetMessage>
     */
    private function messages(array $rows, array &$notes): array
    {
        $messages = [];
        foreach ($rows as $row) {
            $body = $this->text($row['Message'] ?? null);
            if ($body === '') {
                continue;
            }
            $customer = $this->identifier($row['CustomerID'] ?? null);
            $sent = $row['SentAt'] ?? null;
            if ($customer === null || ! $sent instanceof DateTimeInterface) {
                $notes[] = 'A text without a customer or a time, left out.';

                continue;
            }
            $messages[] = [
                'customer' => $customer, 'sent_at' => CarbonImmutable::parse($sent->format('Y-m-d H:i:s'), self::SHEET_TIMEZONE)->utc()->format('Y-m-d H:i:s'),
                'kind' => $this->text($row['Month'] ?? null) === 'Announcement' ? 'announcement' : 'bill', 'phone' => $this->identifier($row['Phone'] ?? null), 'body' => $body,
            ];
        }

        return $messages;
    }

    /**
     * @param  list<array<string, mixed>>  $customers
     * @param  list<array<string, mixed>>  $reconnections
     * @param  list<array<string, mixed>>  $meters
     * @param  list<string>  $notes
     * @return list<SheetEvent>
     */
    private function events(array $customers, array $reconnections, array $meters, array &$notes): array
    {
        $events = [];
        $add = function (array $row, string $kind, mixed $date, string $detail) use (&$events, &$notes): void {
            $customer = $this->identifier($row['CustomerID'] ?? null);
            $day = $this->date($date) ?? (($month = $this->monthKey($date)) === null ? null : $month.'-01');
            if ($customer === null || $day === null) {
                $notes[] = "A '{$kind}' record without a customer or a date, left out.";

                return;
            }
            $events[] = ['customer' => $customer, 'kind' => $kind, 'happened_on' => $day, 'detail' => $detail === '' ? null : $detail];
        };
        $logged = [];
        foreach ($reconnections as $row) {
            if (($id = $this->identifier($row['CustomerID'] ?? null)) !== null) {
                $fee = $this->number($row['Fee Charged (KES)'] ?? null, 2);
                $logged[$id] = true;
                $add($row, 'reconnected', $row['ReconnectedDate'] ?? null, $fee === null ? '' : 'Reconnection fee KES '.Decimal::format($fee));
            }
        }
        foreach ($customers as $row) {
            if ($this->text($row['DisconnectedReason'] ?? null) !== '' || ($row['DisconnectedDate'] ?? '') instanceof DateTimeInterface) {
                $by = $this->text($row['DisconnectedBy'] ?? null);
                $add($row, 'disconnected', $row['DisconnectedDate'] ?? null, implode(' · ', array_filter([$this->text($row['DisconnectedReason'] ?? null), $by === '' ? '' : 'by '.$by, $this->text($row['DisconnectedNote'] ?? null)])));
            }
            if (! in_array($row['ReconnectedDate'] ?? null, [null, ''], true) && ! isset($logged[$this->identifier($row['CustomerID'] ?? null) ?? ''])) {
                $add($row, 'reconnected', $row['ReconnectedDate'], '');
            }
        }
        foreach ($meters as $row) {
            if ($this->identifier($row['CustomerID'] ?? null) !== null) {
                $add($row, 'meter', $row['ReplacementDate'] ?? null, implode(' · ', array_filter([
                    'Old meter '.$this->identifier($row['OldMeterNo'] ?? null).', last reading '.$this->reading($row['OldMeterFinalReading'] ?? null),
                    'New meter '.$this->identifier($row['NewMeterNo'] ?? null).', from '.$this->reading($row['NewMeterStartReading'] ?? null),
                    $this->text($row['Notes'] ?? null),
                ])));
            }
        }

        return $events;
    }

    /**
     * The same rows with the app's customer ids. A fee account without a CustomerID goes by its name, else by a phone
     * number only one customer has; one that fits nobody is kept under its own name.
     *
     * @param  SheetRecords  $records
     * @return array{bills: array<int, array<string, string|null>>, fees: list<array<string, mixed>>, messages: list<array<string, mixed>>, events: list<array<string, mixed>>, notes: list<string>, problems: list<string>}
     */
    public function match(array $records): array
    {
        $ids = [];
        $names = [];
        $phones = [];
        foreach (DB::table('customers')->get(['id', 'legacy_customer_id', 'name', 'phone', 'alt_phone']) as $row) {
            if ($row->legacy_customer_id !== null) {
                $ids[$row->legacy_customer_id] = (int) $row->id;
            }
            $names[self::plain((string) $row->name)][] = (int) $row->id;
            foreach ([$row->phone, $row->alt_phone] as $phone) {
                if (($digits = self::digits((string) $phone)) !== null) {
                    $phones[$digits][(int) $row->id] = (int) $row->id;
                }
            }
        }

        $notes = $records['notes'];
        $problems = [];
        // A bill's details go on the one saved bill of that customer, month and amount; others are left alone.
        $saved = DB::table('sheet_bills')->get(['id', 'customer_id', 'billing_period', 'total_charges'])
            ->groupBy(fn (object $bill): string => $bill->customer_id.'|'.substr((string) $bill->billing_period, 0, 7).'|'.Decimal::normalize((string) $bill->total_charges));
        $bills = [];
        foreach ($records['bills'] as $bill) {
            $found = $saved->get(($ids[$bill['customer']] ?? 0).'|'.$bill['month'].'|'.Decimal::normalize($bill['bill']));
            if ($found?->count() === 1) {
                $bills[(int) $found->first()->id] = array_intersect_key($bill, ['arrears' => 1, 'total_due' => 1, 'paid_amount' => 1]);
            }
        }
        if (count($bills) !== $saved->flatten(1)->count()) {
            $problems[] = 'Only '.count($bills).' of the '.$saved->flatten(1)->count().' bills saved before were found in the workbook.';
        }

        $fees = [];
        foreach ($records['fees'] as $fee) {
            $id = $fee['customer'] !== null ? ($ids[$fee['customer']] ?? null) : null;
            $byName = $names[self::plain($fee['name'])] ?? [];
            $byPhone = ($digits = self::digits($fee['phone'])) === null ? [] : array_values($phones[$digits] ?? []);
            $id ??= count($byName) === 1 ? $byName[0] : (count($byPhone) === 1 ? $byPhone[0] : null);
            if ($id === null) {
                $notes[] = "Connection fee of {$fee['name']}: no such customer in the app, kept under this name.";
            }
            $fees[] = ['customer_id' => $id] + array_diff_key($fee, ['customer' => 1, 'phone' => 1]);
        }
        $own = function (array $rows, string $what) use ($ids, &$problems): array {
            $matched = [];
            foreach ($rows as $row) {
                if (! isset($ids[$row['customer']])) {
                    $problems[] = "{$what} of customer {$row['customer']}: no such customer in the app.";

                    continue;
                }
                $matched[] = ['customer_id' => $ids[$row['customer']]] + array_diff_key($row, ['customer' => 1]);
            }

            return $matched;
        };

        return ['bills' => $bills, 'fees' => $fees, 'messages' => $own($records['messages'], 'Text'), 'events' => $own($records['events'], 'Record'), 'notes' => $notes, 'problems' => $problems];
    }

    /**
     * Save them in one transaction. Run again, only the rows this made are replaced: the bills and payments brought
     * over before keep every value, and a detail already on a bill stays.
     *
     * @param  array{bills: array<int, array<string, string|null>>, problems: list<string>, fees: list<array<string, mixed>>, messages: list<array<string, mixed>>, events: list<array<string, mixed>>}  $matched
     */
    public function save(array $matched): void
    {
        if ($matched['problems'] !== []) {
            throw new RuntimeException('Some rows could not be matched, so nothing was saved.');
        }
        DB::transaction(function () use ($matched): void {
            foreach (['sheet_connection_fee_payments', 'sheet_connection_fees', 'sheet_messages', 'sheet_events'] as $table) {
                DB::table($table)->delete();
            }
            foreach ($matched['bills'] as $id => $details) {
                DB::table('sheet_bills')->where('id', $id)->whereNull(['arrears', 'total_due', 'paid_amount'])->update($details);
            }
            foreach ($matched['fees'] as $fee) {
                $id = DB::table('sheet_connection_fees')->insertGetId(array_diff_key($fee, ['payments' => 1]) + ['created_at' => now()]);
                DB::table('sheet_connection_fee_payments')->insert(array_map(fn (array $payment): array => ['sheet_connection_fee_id' => $id] + $payment, $fee['payments']));
            }
            foreach (['sheet_messages' => $matched['messages'], 'sheet_events' => $matched['events']] as $table => $rows) {
                foreach (array_chunk($rows, 200) as $chunk) {
                    DB::table($table)->insert($chunk);
                }
            }
            ActivityLog::record('sheet records imported', null, [], count($matched['fees']).' connection fee accounts, '.count($matched['messages']).' texts and '.count($matched['events']).' disconnections, reconnections and meter changes from before the app brought over from the Google Sheet, to look back on. No balance changed.');
        });
    }

    private function reading(mixed $value): string
    {
        return ($number = $this->number($value, 4)) === null ? 'not recorded' : Decimal::quantity($number);
    }

    /** A name to compare by: capitals, spaces and the area some accounts carry ("- Ng'ondu", "(KIKAPU)") aside. */
    private static function plain(string $name): string
    {
        $name = (string) preg_replace("/[\s\-(]+(kikapu|gichobo|ng'?ondu|belbur)\)?\s*\z/iu", '', trim($name));

        return (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($name));
    }

    private static function digits(string $phone): ?string
    {
        $digits = (string) preg_replace('/\D/', '', $phone);

        return strlen($digits) >= 9 && strlen($digits) <= 12 ? substr($digits, -9) : null;
    }
}
