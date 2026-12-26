<?php

namespace App\Imports\Customers;

use App\Models\Customer;
use App\Services\AccountService;
use App\Sms\PhoneNumber;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Each customer's figures in the app, for comparing with the Google Sheet while the two run side by side
 * (SheetComparison). Written on the server and compared on a computer holding the Sheet: the workbook never
 * goes to the server (DEPLOYMENT.md §17), so each side stays where it is.
 *
 * Only what the comparison needs: no names or addresses.
 */
final class AppSnapshot
{
    public const HEADERS = ['CustomerID', 'CustomerNumber', 'Status', 'Phone', 'OtherPhone', 'MeterNo', 'LatestReading', 'LatestReadingDate', 'Balance', 'GoLiveBalance'];

    /** Status of a customer with no connection (a meter shared with another customer is added by hand). */
    public const NO_CONNECTION = 'NO CONNECTION';

    public function __construct(private readonly AccountService $accounts) {}

    /** @return list<array<string, string>> one row per customer, by the Sheet's CustomerID (else the app's number) */
    public function rows(): array
    {
        $rows = [];
        Customer::query()->orderBy('id')->chunkById(500, function ($customers) use (&$rows): void {
            $ids = $customers->pluck('id')->all();
            $balances = $this->accounts->accountBalances($ids);
            // Each customer's meters fitted now, and the latest reading on any of their meters (else the opening one).
            $meters = DB::table('meter_installations as i')->join('connections as c', 'c.id', '=', 'i.connection_id')->join('meters as m', 'm.id', '=', 'i.meter_id')
                ->whereIn('c.customer_id', $ids)->whereNull('i.removed_at')->orderBy('m.meter_number')
                ->get(['c.customer_id', 'm.meter_number', 'i.initial_reading', 'i.installed_at', 'i.initial_reading_on'])->groupBy('customer_id');
            $latest = DB::table('meter_readings as r')->join('meter_installations as i', 'i.id', '=', 'r.meter_installation_id')->join('connections as c', 'c.id', '=', 'i.connection_id')
                ->whereIn('c.customer_id', $ids)->whereNull('i.removed_at')
                ->select(['c.customer_id', 'r.reading_value', 'r.reading_date'])->distinct('c.customer_id')
                ->orderBy('c.customer_id')->orderByDesc('r.reading_date')->orderByDesc('r.id')->get()->keyBy('customer_id');
            // Disconnection is the connection's, not the customer's.
            $statuses = DB::table('connections')->whereIn('customer_id', $ids)->orderBy('status')->get(['customer_id', 'status'])->groupBy('customer_id');
            // Imported customers whose opening balance the go-live checklist confirmed: without it the app has none.
            $confirmed = DB::table('cutover_events')->whereIn('customer_id', $ids)->where('type', 'OPENING_BALANCE')->distinct()->pluck('customer_id')->flip();
            $imported = DB::table('customer_import_results')->whereIn('customer_id', $ids)->distinct()->pluck('customer_id')->flip();
            foreach ($customers as $customer) {
                $fitted = $meters->get($customer->id, collect());
                $reading = $latest->get($customer->id);
                $opening = $fitted->first();
                $rows[] = [
                    'CustomerID' => (string) ($customer->legacy_customer_id ?? $customer->customer_number),
                    'CustomerNumber' => (string) $customer->customer_number,
                    'Status' => $statuses->has($customer->id) ? $statuses[$customer->id]->pluck('status')->unique()->implode(';') : self::NO_CONNECTION,
                    'Phone' => (string) PhoneNumber::kenyan($customer->phone),
                    'OtherPhone' => (string) PhoneNumber::kenyan($customer->alt_phone),
                    'MeterNo' => $fitted->pluck('meter_number')->implode(';'),
                    'LatestReading' => $reading !== null ? Decimal::normalize((string) $reading->reading_value, 4)
                        : ($opening !== null ? Decimal::normalize((string) $opening->initial_reading, 4) : ''),
                    'LatestReadingDate' => $reading !== null ? substr((string) $reading->reading_date, 0, 10)
                        : ($opening !== null ? substr((string) ($opening->initial_reading_on ?? $opening->installed_at), 0, 10) : ''),
                    'Balance' => Decimal::normalize((string) ($balances->get($customer->id) ?? '0'), 2),
                    // Blank for a customer added in the app, who has no go-live step.
                    'GoLiveBalance' => $confirmed->has($customer->id) ? 'confirmed' : ($imported->has($customer->id) ? 'not confirmed' : ''),
                ];
            }
        });

        return $rows;
    }

    /** @param  resource  $stream */
    public function write($stream): void
    {
        fputcsv($stream, self::HEADERS, ',', '"', '');
        foreach ($this->rows() as $row) {
            fputcsv($stream, array_values($row), ',', '"', '');
        }
    }

    /** @return list<array<string, string>> a snapshot written by write() */
    public static function read(string $path): array
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('No readable app snapshot at '.$path.'.');
        }
        try {
            $headers = fgetcsv($handle, null, ',', '"', '');
            if ($headers !== self::HEADERS) {
                throw new RuntimeException('That file is not an app snapshot (php artisan customers:snapshot): its columns are not '.implode(', ', self::HEADERS).'.');
            }
            $rows = [];
            while (($values = fgetcsv($handle, null, ',', '"', '')) !== false) {
                if ($values === [null]) {
                    continue;
                }
                if (count($values) !== count(self::HEADERS)) {
                    throw new RuntimeException('The app snapshot has a row with '.count($values).' columns instead of '.count(self::HEADERS).'.');
                }
                $rows[] = array_combine(self::HEADERS, array_map(fn ($v): string => (string) $v, $values));
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }
}
