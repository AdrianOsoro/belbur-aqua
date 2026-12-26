<?php

namespace App\Queries;

use App\Enums\AdjustmentType;
use App\Imports\Customers\SheetBalances;
use App\Models\AccountAdjustment;
use App\Models\Customer;
use App\Models\CustomerImportResult;
use App\Models\CustomerImportRow;
use App\Models\CutoverEvent;
use App\Models\MeterInstallation;
use App\Services\CutoverService;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Go-live progress for customers migrated from the spreadsheet (those with a legacy CustomerID).
 *
 * @phpstan-type Review array{
 *     readings: array<int, array{value: string, customer_id: int}>,
 *     balances: array<int, string>,
 *     owed: string, credit: string, net: string,
 *     importedTotal: string, importedCustomers: int, missingArrears: int,
 *     attention: array<int, list<string>>,
 *     fingerprint: string
 * }
 */
final class CutoverChecklist
{
    public const SHOW = ['pending', 'attention', 'all'];

    /**
     * An opening reading taken longer ago than this is not confirmed in bulk, nor as it stands without a reason:
     * the first bill charges all the water used since it, at one month's band (the live sheet's OpeningReading
     * was June's, four months back: KES 765,000 too much on the first bills).
     */
    public const READING_MAX_AGE_DAYS = 35;

    /**
     * Imported customers the import created without a connection (no meter number in the Sheet, a placeholder such
     * as "00", or a meter on two rows) and who still have none, with what the import file said, to add it on the
     * checklist. 24 Dec 2026: five were left so, shown only as "No meter installed", and once their balance was
     * confirmed they left the list altogether. Keyed by customer id.
     *
     * @return array<int, array{active: bool, meter: string, placeholder: string|null, shared: bool, reading: string, read_on: string, connected_at: string, zone: string, other: string|null}>
     */
    public function withoutMeter(): array
    {
        if ($this->withoutMeter !== null) {
            return $this->withoutMeter;
        }
        $results = CustomerImportResult::query()->whereNull('connection_id')->where('outcome', CustomerImportResult::CREATED)
            ->whereHas('customer', fn (Builder $query) => $query->whereNotNull('legacy_customer_id')->whereDoesntHave('connections'))
            ->orderBy('id')->get(['customer_id', 'batch_id', 'source_row', 'messages']);
        $rows = $results->isEmpty() ? collect() : CustomerImportRow::query()
            ->where(function (Builder $query) use ($results): void {
                foreach ($results as $result) {
                    $query->orWhere(fn (Builder $q) => $q->where('batch_id', $result->batch_id)->where('source_row', $result->source_row));
                }
            })->get(['batch_id', 'source_row', 'normalized_values'])->keyBy(fn (CustomerImportRow $row): string => $row->batch_id.'#'.$row->source_row);

        $found = [];
        foreach ($results as $result) {
            $row = $rows->get($result->batch_id.'#'.$result->source_row);
            $values = $row instanceof CustomerImportRow ? $row->normalized_values : [];
            $meter = trim((string) ($values['MeterNo'] ?? ''));
            // "00", "0000": a placeholder, not a meter. Left blank for the real number.
            $placeholder = $meter !== '' && preg_match('/[1-9A-Za-z]/', $meter) !== 1 ? $meter : null;
            $found[(int) $result->customer_id] = [
                // Disconnected in the Sheet: usually a former occupant whose meter is on the new one's row.
                'active' => strtoupper((string) ($values['Status'] ?? 'ACTIVE')) === 'ACTIVE',
                'meter' => $placeholder === null ? $meter : '',
                'placeholder' => $placeholder,
                'shared' => str_contains(json_encode($result->messages, JSON_THROW_ON_ERROR), 'appears on 2 rows')
                    || str_contains(json_encode($result->messages, JSON_THROW_ON_ERROR), 'rows in this file'),
                'reading' => (string) ($values['OpeningReading'] ?? ''),
                'read_on' => (string) ($values['OpeningReadingDate'] ?? ''),
                'connected_at' => (string) ($values['ConnectionDate'] ?? ''),
                'zone' => (string) ($values['Zone'] ?? ''),
                'other' => null,
            ];
        }

        // Who else has the shared meter, so the note can say: another row in the Sheet, or fitted on a customer since.
        $key = fn (string $meter): string => ltrim($meter, '0');
        foreach ($found as $customerId => $info) {
            if (! $info['shared'] || $info['meter'] === '') {
                continue;
            }
            $fitted = MeterInstallation::query()->whereNull('removed_at')
                ->whereHas('meter', fn (Builder $q) => $q->whereRaw("ltrim(meter_number, '0') = ?", [$key($info['meter'])]))
                ->with('connection.customer:id,customer_number')->first();
            if ($fitted !== null) {
                $found[$customerId]['other'] = 'fitted on customer '.$fitted->connection->customer->customer_number;

                continue;
            }
            foreach ($found as $otherId => $other) {
                if ($otherId !== $customerId && $key($other['meter']) === $key($info['meter'])) {
                    $number = Customer::query()->whereKey($otherId)->value('customer_number');
                    $found[$customerId]['other'] = 'also on customer '.$number.'\'s row'.($other['active'] ? '' : ' (disconnected in the Sheet)');
                    break;
                }
            }
        }

        return $this->withoutMeter = $found;
    }

    /** @var array<int, array{active: bool, meter: string, placeholder: string|null, shared: bool, reading: string, read_on: string, connected_at: string, zone: string, other: string|null}>|null */
    private ?array $withoutMeter = null;

    /**
     * What the checklist says about an imported customer with no meter yet.
     *
     * @param  array{active: bool, meter: string, placeholder: string|null, shared: bool, reading: string, read_on: string, connected_at: string, zone: string, other: string|null}  $info
     */
    public static function withoutMeterReason(array $info): string
    {
        $other = $info['shared'] ? 'meter '.$info['meter'].' is '.($info['other'] ?? 'on another customer\'s row in the Sheet too') : null;
        if (! $info['active']) {
            return 'Disconnected in the Sheet, so no meter was added'.($other !== null ? ': '.$other.'.' : '.').' Add one only if it is connected.';
        }

        return 'No meter yet: '.match (true) {
            $info['placeholder'] !== null => 'the Sheet\'s meter number is "'.$info['placeholder'].'". Enter the real one.',
            $other !== null && str_starts_with((string) $info['other'], 'fitted') => $other.'. Enter this customer\'s own meter, if it has one.',
            $other !== null => $other.'. Add it here if it is this customer\'s.',
            $info['meter'] === '' => 'no meter number in the Sheet. Enter it.',
            default => 'check the meter number and add it.',
        };
    }

    /** Whether an opening reading taken on $date (Y-m-d) is too old to confirm as it stands without a reason. */
    public static function readingTooOld(?string $date): bool
    {
        return $date !== null && CarbonImmutable::parse($date)->lt(BusinessDate::today()->subDays(self::READING_MAX_AGE_DAYS));
    }

    /** Why an opening reading taken on $date is kept out of the bulk confirm, or null when it can go in. */
    public static function readingDateProblem(?string $date): ?string
    {
        return match (true) {
            $date === null => 'Opening reading has no date in the import file: check it is the meter\'s latest reading, then verify it on its own.',
            self::readingTooOld($date) => 'Opening reading dated '.CarbonImmutable::parse($date)->format('j M Y').', more than '.self::READING_MAX_AGE_DAYS.' days ago. Not read since? Keep it with a reason: its first bill covers every month since. Billed after that date? Enter that latest billed reading.',
            default => null,
        };
    }

    /** @return array{customers: int, readings: int, readings_verified: int, balances_confirmed: int} */
    public function progress(): array
    {
        $imported = Customer::query()->whereNotNull('legacy_customer_id');

        return [
            'customers' => (clone $imported)->count(),
            'readings' => $this->activeInstallations()->count(),
            'readings_verified' => $this->activeInstallations()
                ->whereExists(fn ($query) => $query->selectRaw('1')->from('cutover_events')
                    ->whereColumn('cutover_events.meter_installation_id', 'meter_installations.id')
                    ->where('cutover_events.type', CutoverEvent::OPENING_READING))->count(),
            'balances_confirmed' => CutoverEvent::query()->where('type', CutoverEvent::OPENING_BALANCE)
                ->whereIn('customer_id', (clone $imported)->select('id'))->count(),
            'meters_to_add' => count(array_filter($this->withoutMeter(), fn (array $info): bool => $info['active'])),
        ];
    }

    /**
     * Imported customers with their active meter, verification events and spreadsheet arrears.
     *
     * @param  list<int>  $attentionIds  for 'attention': review()'s attention keys, in order
     * @return LengthAwarePaginator<int, Customer>
     */
    public function page(string $show = 'pending', string $search = '', int $perPage = 25, array $attentionIds = []): LengthAwarePaginator
    {
        // Imported meters only, as in activeInstallations(): a replacement has no imported reading to verify.
        $imported = function ($query) {
            $query->whereNull('removed_at')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('meter_installations as replaced')
                ->whereColumn('replaced.connection_id', 'meter_installations.connection_id')->whereNotNull('replaced.removed_at'));
            self::onlyImportedConnections($query);

            return $query;
        };
        $customers = Customer::query()->whereNotNull('legacy_customer_id')
            ->with(['connections.meterInstallations' => fn ($query) => $imported($query)->with('meter')->withExists('readings')])
            ->withExists(['connections as has_replacement_meter' => fn ($query) => $query->whereHas('meterInstallations', fn ($q) => $q->whereNotNull('removed_at'))])
            ->withExists('connections as has_connection');
        if ($show === 'attention') {
            // Keep review()'s order: missing balances first, then the largest amounts.
            $ids = array_map('intval', $attentionIds);
            $customers->whereIn('id', $ids === [] ? [0] : $ids)
                ->orderByRaw('array_position(?::bigint[], id)', ['{'.implode(',', $ids).'}']);
        } else {
            $customers->orderBy('name');
        }
        if (($search = trim($search)) !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $customers->where(fn (Builder $query) => $query->where('name', 'ilike', $like)
                ->orWhere('customer_number', 'ilike', $like)->orWhere('legacy_customer_id', 'ilike', $like));
        }
        if ($show === 'pending') {
            $meterless = array_keys(array_filter($this->withoutMeter(), fn (array $info): bool => $info['active']));
            $customers->where(fn (Builder $query) => $query
                ->whereIn('id', $meterless === [] ? [0] : $meterless)
                ->orWhereDoesntHave('cutoverEvents', fn ($query) => $query->where('type', CutoverEvent::OPENING_BALANCE))
                ->orWhereHas('connections.meterInstallations', fn ($query) => $imported($query)
                    ->whereDoesntHave('cutoverEvents', fn ($query) => $query->where('type', CutoverEvent::OPENING_READING))));
        }

        $page = $customers->paginate($perPage, pageName: 'cutoverPage');
        $customerIds = $page->getCollection()->modelKeys();
        $events = CutoverEvent::query()->whereIn('customer_id', $customerIds)->get();
        $legacyIds = $page->getCollection()->map(fn (Customer $customer): string => (string) $customer->legacy_customer_id)->values()->all();
        $arrears = $this->sourceArrears($legacyIds);

        // How the workbook makes up each balance the import left blank, to decide from.
        $undecided = app(SheetBalances::class)->for(array_values(array_filter($legacyIds, fn (string $id): bool => ($arrears[$id] ?? null) === null)));

        $page->getCollection()->each(function (Customer $customer) use ($events, $arrears, $undecided): void {
            $customer->setAttribute('opening_balance_event', $events->first(fn ($event) => $event->customer_id === $customer->id && $event->type === CutoverEvent::OPENING_BALANCE));
            $customer->setAttribute('verified_installation_ids', $events->where('customer_id', $customer->id)->where('type', CutoverEvent::OPENING_READING)->pluck('meter_installation_id')->all());
            $customer->setAttribute('source_arrears', $arrears[$customer->legacy_customer_id] ?? null);
            $customer->setAttribute('sheet_balance', $undecided[$customer->legacy_customer_id] ?? null);
            $customer->setAttribute('source_arrears_raw', $this->rawArrears[$customer->legacy_customer_id] ?? null);
        });

        return $page;
    }

    /**
     * Whether an opening balance of exactly this amount was typed by hand (it is linked on confirm, so an inactive
     * customer needs no reactivating for it).
     *
     * @param  Collection<int, int>  $handTyped
     */
    private function typedAs(int $customerId, string $amount, Collection $handTyped): bool
    {
        if (! $handTyped->has($customerId)) {
            return false;
        }
        $typed = CutoverService::handAdjustments($customerId)->where('type', AdjustmentType::OpeningBalance->value);

        return $typed->isNotEmpty() && Decimal::compare($typed->reduce(fn (string $sum, $a) => Decimal::add($sum, (string) $a->amount), '0.00'), $amount) === 0;
    }

    /**
     * What a bulk confirmation would do now. A step is in the batch when its value is the one imported
     * from the spreadsheet: an unverified opening reading still at its imported value, or an unconfirmed
     * balance with spreadsheet arrears. A value edited on screen, a missing spreadsheet amount or a
     * failure from an earlier batch leaves the customer for individual attention instead.
     *
     * @param  array<int|string, string>  $readingEdits  on-screen opening readings, by installation id
     * @param  array<int|string, string>  $balanceEdits  on-screen opening balances, by customer id
     * @param  array<int|string, list<string>>  $failures  messages from an earlier batch, by customer id
     * @return Review
     */
    public function review(array $readingEdits = [], array $balanceEdits = [], array $failures = []): array
    {
        $customers = Customer::query()->whereNotNull('legacy_customer_id')->get(['id', 'legacy_customer_id', 'name', 'status']);
        $arrears = $this->sourceArrears($customers->pluck('legacy_customer_id')->map(fn ($id): string => (string) $id)->all());
        $confirmed = CutoverEvent::query()->where('type', CutoverEvent::OPENING_BALANCE)
            ->whereIn('customer_id', $customers->modelKeys())->pluck('customer_id')->flip();

        // Customers with adjustments typed by hand (checked one by one only for these).
        $handTyped = AccountAdjustment::query()->whereIn('customer_id', $customers->modelKeys())->whereNull('category')
            ->whereIn('type', [AdjustmentType::OpeningBalance->value, AdjustmentType::DebitAdjustment->value, AdjustmentType::CreditAdjustment->value])
            ->where(fn ($q) => $q->whereNull('reference')->orWhere('reference', 'not like', 'CUTOVER-%'))->distinct()->pluck('customer_id')->flip(); // (narrowed by CutoverService::handAdjustments)
        $attention = [];
        $pending = [];
        $balances = [];
        $sortKey = [];
        $importedTotal = '0.00';
        $missing = 0;
        foreach ($customers as $customer) {
            $amount = $this->decimal($arrears[(string) $customer->legacy_customer_id] ?? null, 2);
            $amount === null ? $missing++ : $importedTotal = Decimal::add($importedTotal, $amount);
            if ($confirmed->has($customer->id)) {
                continue;
            }
            $pending[$customer->id] = true;
            $edit = $balanceEdits[$customer->id] ?? null;
            if ($amount === null) {
                $attention[$customer->id][] = ($this->rawArrears[(string) $customer->legacy_customer_id] ?? null) !== null
                    ? 'The spreadsheet\'s arrears could not be read as an amount: enter the balance, or 0 if nothing is owed.'
                    : 'No opening arrears in the import file: enter the balance (go-live:prepare leaves it blank when the sheet and its payments disagree; the reconciliation report has both), or 0 if nothing is owed.';
            } elseif ($edit !== null && $this->decimal($edit, 2) !== $amount) {
                $attention[$customer->id][] = 'Opening balance changed from the spreadsheet.';
            } elseif ($customer->status !== 'ACTIVE' && Decimal::compare($amount, '0') !== 0 && ! $this->typedAs($customer->id, $amount, $handTyped)) {
                // Refused for an inactive customer (CutoverService): left in the batch it failed every bulk confirm.
                $attention[$customer->id][] = 'Opening balance: '.$customer->name.' is inactive: reactivate the customer to confirm a balance, or confirm 0.';
            } elseif (isset($handTyped[$customer->id]) && ($refusal = CutoverService::handRefusal(CutoverService::handAdjustments($customer->id), $amount)) !== null) {
                // Adjustments typed by hand need a decision: a bulk confirm refused them every time, and the reason
                // was lost on reload (the customer counted as matching again).
                $attention[$customer->id][] = 'Opening balance: '.$refusal;
            } else {
                $balances[$customer->id] = $amount;
            }
            $sortKey[$customer->id] = $amount === null ? null : ltrim($amount, '-');
        }

        $readings = [];
        foreach ($this->activeInstallations()->whereNotExists(fn ($query) => $query->selectRaw('1')->from('cutover_events')
            ->whereColumn('cutover_events.meter_installation_id', 'meter_installations.id')
            ->where('cutover_events.type', CutoverEvent::OPENING_READING))
            ->orderBy('meter_installations.id')
            ->get(['meter_installations.id', 'meter_installations.initial_reading', 'meter_installations.initial_reading_on', 'connections.customer_id']) as $installation) {
            $pending[(int) $installation->customer_id] = true;
            $imported = Decimal::normalize((string) $installation->initial_reading, 4);
            $edit = $readingEdits[$installation->id] ?? null;
            if ($edit !== null && $this->decimal($edit, 4) !== $imported) {
                $attention[$installation->customer_id][] = 'Opening reading changed: give a reason and verify it on its own.';
                $sortKey[$installation->customer_id] ??= null;
            } elseif (($problem = self::readingDateProblem($installation->initial_reading_on !== null ? (string) $installation->initial_reading_on : null)) !== null) {
                // Undated (an older import file) or old: confirmed one by one, never in a batch nobody looked at.
                $attention[$installation->customer_id][] = $problem;
                $sortKey[$installation->customer_id] ??= null;
            } else {
                $readings[(int) $installation->id] = ['value' => $imported, 'customer_id' => (int) $installation->customer_id];
            }
        }

        foreach ($failures as $customerId => $messages) {
            $customerId = (int) $customerId;
            if (isset($pending[$customerId])) { // Otherwise resolved since the batch.
                $attention[$customerId] = array_values(array_unique([...($attention[$customerId] ?? []), ...$messages]));
                $sortKey[$customerId] ??= null;
            }
        }
        // A customer needing attention is confirmed by hand, so none of its steps go in the batch.
        $balances = array_diff_key($balances, $attention);
        $readings = array_filter($readings, fn (array $reading): bool => ! isset($attention[$reading['customer_id']]));
        // After that: a meter still to add is no reason to hold back the customer's matching balance.
        foreach ($this->withoutMeter() as $customerId => $info) {
            if ($info['active']) {
                $attention[$customerId][] = self::withoutMeterReason($info);
                $sortKey[$customerId] ??= null;
            }
        }

        // Missing amounts first (they need a decision), then the largest balances (comparing against zero
        // only split them into zero and non-zero, so the rest came out in customer order).
        uksort($attention, function (int $a, int $b) use ($sortKey): int {
            $amountA = $sortKey[$a] ?? null;
            $amountB = $sortKey[$b] ?? null;
            if ($amountA === null || $amountB === null) {
                return [$amountA !== null, $a] <=> [$amountB !== null, $b];
            }

            return Decimal::compare((string) $amountB, (string) $amountA) ?: $a <=> $b;
        });

        $owed = '0.00';
        $credit = '0.00';
        foreach ($balances as $amount) {
            Decimal::compare($amount, '0') >= 0 ? $owed = Decimal::add($owed, $amount) : $credit = Decimal::subtract($credit, $amount);
        }
        ksort($balances);

        return [
            'readings' => $readings,
            'balances' => $balances,
            'owed' => $owed,
            'credit' => $credit,
            'net' => Decimal::subtract($owed, $credit),
            'importedTotal' => $importedTotal,
            'importedCustomers' => $customers->count(),
            'missingArrears' => $missing,
            'attention' => $attention,
            // Identifies exactly this batch, so a confirmation cannot apply a list that changed after review.
            'fingerprint' => hash('sha256', json_encode([$readings, $balances], JSON_THROW_ON_ERROR)),
        ];
    }

    /** A plain decimal at $scale, or null when the value is blank or not a valid amount. */
    private function decimal(?string $value, int $scale): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        try {
            return Decimal::normalize(trim($value), $scale);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function activeInstallations(): QueryBuilder
    {
        return DB::table('meter_installations')
            ->join('connections', 'connections.id', '=', 'meter_installations.connection_id')
            ->join('customers', 'customers.id', '=', 'connections.customer_id')
            ->whereNotNull('customers.legacy_customer_id')
            ->whereNull('meter_installations.removed_at')
            // A meter fitted later to replace another was set up by staff, not imported: it has no opening
            // reading to verify (replacements reopened the checklist and could be "verified as imported").
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('meter_installations as replaced')
                ->whereColumn('replaced.connection_id', 'meter_installations.connection_id')->whereNotNull('replaced.removed_at'))
            ->where(fn ($query) => self::onlyImportedConnections($query));
    }

    /**
     * Installations on connections the import created. A connection staff added later to an imported customer
     * was not imported: when the import recorded which connections it created for the customer, only those
     * count (on the totals, the page, and for Verify).
     *
     * Narrows a query over meter_installations.
     */
    public static function onlyImportedConnections(\Illuminate\Contracts\Database\Query\Builder $query, string $installations = 'meter_installations'): void
    {
        // The import records the connection it created: a connection with no such result was added by staff, also
        // for a customer imported without one (that reopened the finished checklist). Customers with no import
        // results at all (imported before results were kept) count all their connections.
        $query->where(fn ($query) => $query->whereExists(fn ($q) => $q->selectRaw('1')->from('customer_import_results as r')->whereColumn('r.connection_id', $installations.'.connection_id'))
            // (Only results that created or connected something: a later re-upload's SKIPPED rows are no history.)
            ->orWhereNotExists(fn ($q) => $q->selectRaw('1')->from('customer_import_results as r')->join('connections as own', 'own.id', '=', $installations.'.connection_id')
                ->whereColumn('r.customer_id', 'own.customer_id')->whereIn('r.outcome', [CustomerImportResult::CREATED, CustomerImportResult::SERVICE_ADDED])));
    }

    /** @var array<string, string|null> the spreadsheet's OpeningArrears text when it was not a readable amount */
    private array $rawArrears = [];

    /** The spreadsheet's arrears for one customer, as an amount (null when not given or not an amount). */
    public function sheetArrears(Customer $customer): ?string
    {
        if ($customer->legacy_customer_id === null) {
            return null;
        }

        return $this->decimal($this->sourceArrears([(string) $customer->legacy_customer_id])[(string) $customer->legacy_customer_id] ?? null, 2);
    }

    /**
     * The spreadsheet OpeningArrears for each legacy ID, from the upload that actually created the customer.
     * A file only previewed later (never imported) must not change the balance the go-live confirm posts.
     *
     * @param  array<int, string>  $legacyIds
     * @return array<string, string|null>
     */
    private function sourceArrears(array $legacyIds): array
    {
        if ($legacyIds === []) {
            return [];
        }
        $arrears = [];
        CustomerImportRow::query()
            ->join('customer_import_batches', 'customer_import_batches.id', '=', 'customer_import_rows.batch_id')
            ->where('customer_import_batches.status', 'PREVIEWED')
            ->whereIn('customer_import_rows.legacy_customer_id', $legacyIds)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('customer_import_results as r')
                ->whereColumn('r.batch_id', 'customer_import_batches.id')
                ->whereColumn('r.legacy_customer_id', 'customer_import_rows.legacy_customer_id')
                ->where('r.outcome', CustomerImportResult::CREATED))
            ->orderBy('customer_import_batches.created_at')
            ->get(['customer_import_rows.legacy_customer_id', 'customer_import_rows.normalized_values', 'customer_import_rows.source_values'])
            ->each(function (CustomerImportRow $row) use (&$arrears): void {
                $arrears[(string) $row->legacy_customer_id] = $row->normalized_values['OpeningArrears'] ?? null;
                // What the sheet said when it could not be read as an amount ("500/=", "see notes").
                $raw = trim((string) ($row->source_values['OpeningArrears'] ?? ''));
                $this->rawArrears[(string) $row->legacy_customer_id] = $arrears[(string) $row->legacy_customer_id] === null && $raw !== '' ? mb_substr($raw, 0, 60) : null;
            });

        return $arrears;
    }
}
