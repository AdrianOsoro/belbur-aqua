<?php

namespace App\Imports\Customers;

use App\Enums\AdjustmentType;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportResult;
use App\Models\CustomerImportRow;
use App\Models\CutoverEvent;
use App\Models\Meter;
use App\Models\User;
use App\Models\Zone;
use App\Services\ConnectionStatusService;
use App\Services\CustomerConnectionLifecycleService;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Turns a previewed upload into real customers.
 *
 * plan() decides, per source row, what an import would do *right now* (it re-checks the live
 * database instead of trusting checks frozen at upload time). import() re-plans and executes
 * each row in its own transaction through the same domain services used by the manual
 * "Add customer" and "Add connection" screens, so imported customers are ordinary customers.
 *
 * Re-running is safe: customers are matched on their unique legacy CustomerID, so a second run
 * skips rows that already exist and only fills in a missing service.
 *
 * @phpstan-type ServicePlan array{connectedAt:string, zone:?string, address:?string, meterNumber:string, initialReading:string, initialReadingOn:?string, status:string, disconnectedDate:?string, disconnectedReason:?string, disconnectedNotes:?string}
 * @phpstan-type RowPlan array{source_row:int, legacy_customer_id:?string, name:?string, phone:?string, meter:?string, action:string, customer_id:?int, customer_number:?string, service:?ServicePlan, errors:list<string>, notes:list<string>}
 */
final class CustomerImporter
{
    /** Warnings that do not need a person's attention, so are not shown as notes on the plan. */
    private const QUIET_WARNINGS = ['TEXT_TRIMMED', 'STATUS_NORMALIZED', 'NUMERIC_IDENTIFIER_CONVERTED'];

    /**
     * Columns whose bad value is left out (with a note) rather than skipping the customer: ones the import does
     * not act on (an opening reading's date only decides whether the go-live checklist may confirm it in bulk), and the phone (a number Excel stored as a number lost its leading zero; the customer is
     * imported without a phone, to be added on their page).
     */
    private const OPTIONAL_FIELDS = ['OpeningArrears', 'OpeningReadingDate', 'Phone', 'ReconnectedDate', 'DisconnectedBy', 'DisconnectedNote'];

    public const CREATE = 'CREATE';

    public const ADD_SERVICE = 'ADD_SERVICE';

    public const SKIP = 'SKIP';

    private const LOCK_NAMESPACE = 72540;

    public function __construct(
        private CustomerConnectionLifecycleService $lifecycle,
        private ConnectionStatusService $statuses,
        private NormalizesImportRows $normalizer,
    ) {}

    /** @return list<RowPlan> */
    public function plan(CustomerImportBatch $batch): array
    {
        if ($batch->status !== 'PREVIEWED') {
            return [];
        }

        // Re-validate the stored raw source with the current rules, so a plan never depends on
        // diagnostics frozen at upload time.
        $rows = [];
        $sourceRows = $batch->rows()->orderBy('source_row')->get();
        // All rows checked in one go (one run of the Rust normalizer when it is switched on).
        $results = $this->normalizer->normalizeAll(array_values($sourceRows->map(fn ($row): array => ['values' => $row->source_values, 'types' => $row->source_types])->all()));
        foreach ($sourceRows->values() as $index => $row) {
            $result = $results[$index];
            // The phone used to spot the same person twice: also a phone Excel stored as a number (left out of the
            // customer, but its last 9 digits still identify them; else every such row was "a new person").
            $result['normalized']['MatchPhone'] = $result['normalized']['Phone']
                ?? (preg_match('/\A[0-9]{9,12}\z/', (string) preg_replace('/\.0+\z/', '', trim((string) ($row->source_values['Phone'] ?? '')))) === 1
                    ? (string) preg_replace('/\.0+\z/', '', trim((string) $row->source_values['Phone'])) : null);
            $rows[] = [$row->source_row, $result];
        }

        $idCounts = $meterCounts = $phones = [];
        $this->firstRowByPerson = $this->firstRowPhoneKept = $this->fileZones = $this->looseIds = [];
        $spellings = [];
        foreach ($rows as [, $result]) {
            $values = $result['normalized'];
            if (filled($values['Zone'] ?? null)) {
                $spelling = (string) preg_replace('/\s+/u', ' ', trim((string) $values['Zone'])); // as Zone::ensure stores it
                $spellings[mb_strtolower($spelling)][$spelling] = ($spellings[mb_strtolower($spelling)][$spelling] ?? 0) + 1;
            }
            if ($values['CustomerID'] !== null) {
                $idCounts[$values['CustomerID']] = ($idCounts[$values['CustomerID']] ?? 0) + 1;
                // "007" and "7" in one file: the same number once Excel drops the zeros (a later upload already
                // treats them as one customer, so the same file must not create two).
                if (ctype_digit($values['CustomerID'])) {
                    $this->looseIds[ltrim($values['CustomerID'], '0') ?: '0'][$values['CustomerID']] = true;
                }
            }
        }
        // Only a row that can be imported counts: as a person's first row (a duplicate of a refused row was
        // skipped too, and neither imported), and as holding a meter (a refused or repeated row kept the valid
        // row's meter from being installed).
        foreach ($rows as [$sourceRow, $result]) {
            $values = $result['normalized'];
            $id = $values['CustomerID'];
            $blocked = collect($result['issues'])->contains(fn (array $issue) => $issue['severity'] === 'error' && ! in_array($issue['field'], self::OPTIONAL_FIELDS, true))
                || ($id !== null && (($idCounts[$id] ?? 0) > 1 || count($this->looseIds[ctype_digit($id) ? (ltrim($id, '0') ?: '0') : ''] ?? []) > 1));
            $repeat = false;
            if (! $blocked && $values['Name'] !== null && $values['MatchPhone'] !== null) {
                $key = $this->namePhoneKey((string) $values['Name'], $values['MatchPhone']);
                $repeat = isset($this->firstRowByPerson[$key]);
                if (! $repeat) {
                    $this->firstRowByPerson[$key] = $sourceRow;
                    // Whether that row's phone is kept: one Excel stored as a number is left out, and a repeat row
                    // may hold the only usable one.
                    $this->firstRowPhoneKept[$key] = $values['Phone'] !== null
                        && ! collect($result['issues'])->contains(fn (array $issue) => $issue['severity'] === 'error' && $issue['field'] === 'Phone');
                }
            }
            if (! $blocked && ! $repeat && $values['MeterNo'] !== null) {
                $meterCounts[self::meterKey($values['MeterNo'])] = ($meterCounts[self::meterKey($values['MeterNo'])] ?? 0) + 1;
            }
        }
        // Each zone under its most common spelling in the file ("Kikapu" on 30 rows, not "kikapu" on the first).
        foreach ($spellings as $key => $variants) {
            arsort($variants);
            $this->fileZones[$key] = [(string) array_key_first($variants), array_sum($variants)];
        }
        foreach ($rows as [, $result]) {
            $values = $result['normalized'];
            if ($values['MatchPhone'] !== null) {
                $phones[$values['MatchPhone']] = true;
            }
        }

        $existing = [];
        foreach (array_chunk(array_map('strval', array_keys($idCounts)), 1000) as $chunk) {
            Customer::query()->whereIn('legacy_customer_id', $chunk)->withCount('connections')
                ->with(['connections' => fn ($q) => $q->select(['id', 'customer_id', 'status', 'zone', 'address', 'connected_at'])->orderBy('id'), 'connections.meterInstallations' => fn ($q) => $q->whereNull('removed_at')->with('meter:id,meter_number')])
                ->get(['id', 'customer_number', 'name', 'phone', 'legacy_customer_id', 'status'])
                ->each(function (Customer $customer) use (&$existing): void {
                    $existing[(string) $customer->legacy_customer_id] = $customer;
                });
        }

        // What each of them looked like in the upload that imported them: a re-uploaded workbook is compared
        // with that, so an edit made in the app since is not reported as a change in the file.
        $this->originals = [];
        foreach (array_chunk(array_keys($existing), 1000) as $chunk) {
            CustomerImportRow::query()
                ->whereIn('customer_import_rows.legacy_customer_id', $chunk)
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('customer_import_results as r')
                    ->whereColumn('r.batch_id', 'customer_import_rows.batch_id')->whereColumn('r.source_row', 'customer_import_rows.source_row')
                    ->whereIn('r.outcome', [CustomerImportResult::CREATED, CustomerImportResult::SERVICE_ADDED]))
                ->orderBy('customer_import_rows.created_at')->orderBy('customer_import_rows.id')
                ->select(['customer_import_rows.id', 'customer_import_rows.legacy_customer_id', 'customer_import_rows.normalized_values', 'customer_import_rows.issues'])
                ->selectSub(DB::table('customer_import_results as o')->whereColumn('o.batch_id', 'customer_import_rows.batch_id')
                    // The result that applied the row (a second run of the same upload adds a SKIPPED result after it).
                    ->whereColumn('o.source_row', 'customer_import_rows.source_row')->whereIn('o.outcome', [CustomerImportResult::CREATED, CustomerImportResult::SERVICE_ADDED])
                    ->orderByDesc('o.id')->limit(1)->select('o.outcome'), 'outcome')
                ->get()
                ->each(function (CustomerImportRow $row): void {
                    $values = array_filter($row->normalized_values, fn ($value) => $value !== null);
                    // A value the import left out (a phone with a stray space, two numbers in one cell) was never
                    // stored: the customer started with none, so a corrected value in the file is a change.
                    foreach ($row->issues as $issue) {
                        if ($issue['severity'] === 'error' && in_array($issue['field'], self::OPTIONAL_FIELDS, true)) {
                            unset($values[$issue['field']]);
                        }
                    }
                    // (A phone too long to store was left out as well.)
                    if (isset($values['Phone']) && mb_strlen((string) $values['Phone']) > 30) {
                        unset($values['Phone']);
                    }
                    // A row that only added a connection applied only its service fields: its phone, name and
                    // arrears were not taken, so they are not "what was imported".
                    if ($row->getAttribute('outcome') === CustomerImportResult::SERVICE_ADDED) {
                        $values = array_intersect_key($values, array_flip(self::SERVICE_FIELDS));
                    }
                    $this->originals[(string) $row->legacy_customer_id] = $values + ($this->originals[(string) $row->legacy_customer_id] ?? []);
                });
        }
        // Opening balances confirmed on the go-live checklist: what the account really started with.
        $this->confirmedArrears = [];
        foreach (array_chunk(array_values(array_map(fn (Customer $c) => $c->id, $existing)), 1000) as $chunk) {
            DB::table('cutover_events')->whereIn('customer_id', $chunk)->where('type', CutoverEvent::OPENING_BALANCE)->orderBy('id')
                ->get(['customer_id', 'confirmed_value', 'created_at'])
                ->each(function ($event): void {
                    // An "Opening balance" posted by hand after go-live corrects it. Other debits and credits since are
                    // charges and corrections of their own (counting them, the note advised cancelling a meter charge).
                    $since = DB::table('account_adjustments')->where('customer_id', $event->customer_id)->whereNull('category')
                        ->where('type', AdjustmentType::OpeningBalance->value)->where('created_at', '>=', $event->created_at)
                        ->where(fn ($q) => $q->whereNull('reference')->orWhere('reference', 'not like', 'CUTOVER-%'))
                        ->selectRaw("COALESCE(SUM(CASE WHEN type = 'CREDIT_ADJUSTMENT' THEN -amount ELSE amount END), 0) AS net")->value('net');
                    $this->confirmedArrears[(int) $event->customer_id] = Decimal::add(Decimal::normalize((string) $event->confirmed_value), Decimal::normalize((string) $since));
                });
        }

        // The same all-digit ID without its leading zeros ("7" for "007"): Excel drops them when a file is
        // re-saved. Matched loosely only to warn, never to update the wrong customer.
        $loose = [];
        $numericIds = array_values(array_filter(array_map('strval', array_keys($idCounts)), fn (string $id) => ctype_digit($id)));
        foreach (array_chunk(array_values(array_unique(array_map(fn (string $id) => ltrim($id, '0') ?: '0', $numericIds))), 1000) as $chunk) {
            Customer::query()->whereNotNull('legacy_customer_id')->whereRaw("legacy_customer_id ~ '^[0-9]+$'")
                ->whereIn(DB::raw("COALESCE(NULLIF(LTRIM(legacy_customer_id, '0'), ''), '0')"), $chunk)
                ->get(['id', 'customer_number', 'legacy_customer_id'])
                ->each(function (Customer $customer) use (&$loose): void {
                    $loose[ltrim((string) $customer->legacy_customer_id, '0') ?: '0'] ??= $customer;
                });
        }

        // Compared without leading zeros when all digits: "023103325" is the meter registered as 23103325.
        // A meter waiting in stock is not taken: the import installs it (registered before the import, every row
        // with one was refused and had to be added by hand).
        $existingMeters = [];
        foreach (array_chunk(array_map('strval', array_keys($meterCounts)), 1000) as $chunk) {
            foreach (Meter::query()->whereIn(DB::raw(Meter::KEY_SQL), $chunk)->where('status', '!=', 'AVAILABLE')->pluck('status', 'meter_number') as $meter => $status) {
                $existingMeters[self::meterKey((string) $meter)] = (string) $status;
            }
        }

        // Customers created by hand (no import ID) that may be the same person as a source row. Phones are
        // compared on their last 9 digits: "0712 000 001" typed by hand is 0712000001 in the file.
        $unlinked = [];
        $lastNine = array_values(array_unique(array_filter(array_map(fn ($phone) => self::lastNine((string) $phone), array_keys($phones)))));
        foreach (array_chunk($lastNine, 1000) as $chunk) {
            // Imported customers too: someone re-submitted through the Google Form gets a new CustomerID and was
            // imported a second time.
            Customer::query()
                ->whereIn(DB::raw("RIGHT(REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', '', 'g'), 9)"), $chunk)
                ->get(['id', 'customer_number', 'name', 'phone', 'legacy_customer_id'])
                ->each(function (Customer $customer) use (&$unlinked): void {
                    $unlinked[$this->namePhoneKey($customer->name, $customer->phone)] ??= $customer;
                });
        }

        return array_map(
            fn (array $row): array => $this->planRow($row[0], $row[1], $idCounts, $meterCounts, $existing, $existingMeters, $unlinked, $loose),
            $rows,
        );
    }

    /**
     * @return array{run_id:string, created:int, service_added:int, skipped:int, failed:int}
     */
    public function import(CustomerImportBatch $batch, User $actor, ?string $runId = null): array
    {
        $actor = Staff::admin($actor);
        if ($batch->status !== 'PREVIEWED') {
            throw ValidationException::withMessages(['import' => 'This upload could not be read, so there is nothing to import. Fix the file and upload it again.']);
        }

        $lockKey = crc32((string) $batch->id) & 0x7FFFFFFF;
        $locked = DB::selectOne('SELECT pg_try_advisory_lock(?, ?) AS locked', [self::LOCK_NAMESPACE, $lockKey])->locked;
        if (! $locked) {
            throw ValidationException::withMessages(['import' => 'This file is already being imported. Wait for it to finish, then refresh.']);
        }

        try {
            $runId ??= (string) Str::uuid();
            $counts = ['created' => 0, 'service_added' => 0, 'skipped' => 0, 'failed' => 0];

            foreach ($this->plan($batch) as $item) {
                // The row's records and its outcome together, or neither: a failure in between left a customer
                // with no record of which run created it.
                $outcome = DB::transaction(function () use ($item, $actor, $runId, $batch): string {
                    [$outcome, $customerId, $connectionId, $messages] = $item['action'] === self::SKIP
                        ? [CustomerImportResult::SKIPPED, $item['customer_id'], null, [...$item['errors'], ...$item['notes']]]
                        : $this->executeRow($item, $actor);

                    CustomerImportResult::query()->create([
                        'run_id' => $runId,
                        'batch_id' => $batch->id,
                        'source_row' => $item['source_row'],
                        // Cut to the column's size: a refused row with a 52-character ID stopped the whole import here.
                        'legacy_customer_id' => $item['legacy_customer_id'] !== null ? mb_substr($item['legacy_customer_id'], 0, 50) : null,
                        'outcome' => $outcome,
                        'customer_id' => $customerId,
                        'connection_id' => $connectionId,
                        'messages' => $messages,
                        'imported_by' => $actor->id,
                    ]);

                    return $outcome;
                });

                $counts[match ($outcome) {
                    CustomerImportResult::CREATED => 'created',
                    CustomerImportResult::SERVICE_ADDED => 'service_added',
                    CustomerImportResult::SKIPPED => 'skipped',
                    default => 'failed',
                }]++;
            }

            return ['run_id' => $runId, ...$counts];
        } finally {
            DB::select('SELECT pg_advisory_unlock(?, ?)', [self::LOCK_NAMESPACE, $lockKey]);
        }
    }

    /**
     * @param  array{normalized: array<string, ?string>, issues: list<array{code: string, field: string, message: string, severity: string}>}  $result
     * @param  array<string,int>  $idCounts
     * @param  array<string,int>  $meterCounts
     * @param  array<string,Customer>  $existing
     * @param  array<string,string>  $existingMeters  meter key => status
     * @param  array<string,Customer>  $unlinked
     * @param  array<string,Customer>  $loose
     * @return RowPlan
     */
    private function planRow(int $sourceRow, array $result, array $idCounts, array $meterCounts, array $existing, array $existingMeters, array $unlinked, array $loose = []): array
    {
        $values = $result['normalized'];
        $legacyId = $values['CustomerID'];
        $errors = [];
        $setAside = [];
        foreach ($result['issues'] as $issue) {
            if ($issue['severity'] !== 'error') {
                continue;
            }
            // A value the import does not use (arrears are confirmed on the go-live checklist; reconnection and
            // "disconnected by" details are history) no longer stops the whole customer from being imported.
            if (in_array($issue['field'], self::OPTIONAL_FIELDS, true)) {
                $values[$issue['field']] = null;
                $setAside[] = $issue['field'].' was left out ('.$issue['message'].')';

                continue;
            }
            $errors[] = $issue['field'].': '.$issue['message'];
        }
        if ($legacyId !== null && mb_strlen($legacyId) > 50) {
            $errors[] = 'CustomerID: must be at most 50 characters.';
        }
        if ($values['Phone'] !== null && mb_strlen($values['Phone']) > 30) {
            $errors[] = 'Phone: must be at most 30 characters.';
        }
        if ($legacyId !== null && ctype_digit($legacyId) && count($aliases = $this->looseIds[ltrim($legacyId, '0') ?: '0'] ?? []) > 1) {
            $errors[] = 'CustomerID: '.implode(' and ', array_keys($aliases)).' are the same number once leading zeros are dropped. Give each customer a different ID.';
        }
        if ($legacyId !== null && ($idCounts[$legacyId] ?? 0) > 1) {
            $errors[] = 'CustomerID: appears on '.$idCounts[$legacyId].' rows in this file. Keep one row per customer.';
        }

        $action = self::SKIP;
        $customerId = $customerNumber = $service = null;
        $notes = [];

        if ($errors === []) {
            $service = $this->planService($values, $meterCounts, $existingMeters, $notes);
            $customer = $existing[(string) $legacyId] ?? null;
            $match = $customer === null && ($values['MatchPhone'] ?? null) !== null
                ? ($unlinked[$this->namePhoneKey((string) $values['Name'], $values['MatchPhone'])] ?? null)
                : null;

            if ($customer !== null) {
                $customerId = $customer->id;
                $customerNumber = $customer->customer_number;
                if ($customer->connections_count > 0) {
                    // An updated workbook is not applied to customers already imported: say what differs, so the
                    // office does not assume a re-upload changed a phone, a meter or a disconnection.
                    $changes = $this->differences($customer, $values);
                    $notes = [$changes === []
                        ? 'Already imported as '.$customerNumber.' with a connection; nothing to change.'
                        : 'Already imported as '.$customerNumber.'. Changed in the file but NOT applied (change it on the customer\'s page): '.implode('; ', $changes).'.'];
                } elseif ($service === null) {
                    array_unshift($notes, 'Already imported as '.$customerNumber.'; no service data to add.');
                    // A changed name, phone or arrears is said here too (it was never reported for a customer
                    // without a connection).
                    $changes = array_values(array_filter($this->differences($customer, $values), fn (string $line) => preg_match('/\A(name|phone|opening arrears) /', $line) === 1));
                    if ($changes !== []) {
                        $notes[] = 'Changed in the file but NOT applied (change it on the customer\'s page): '.implode('; ', $changes).'.';
                    }
                } elseif ($customer->status !== 'ACTIVE') {
                    // Refused on import (an inactive customer gets no service): said in the plan, not only after.
                    array_unshift($notes, 'Customer '.$customerNumber.' is inactive, so its connection cannot be added. Reactivate the customer first, then upload again.');
                } else {
                    $action = self::ADD_SERVICE;
                    array_unshift($notes, 'Customer '.$customerNumber.' already exists; its connection and meter will be added.');
                    // Only the connection and meter are added: a changed name, phone or arrears is not applied.
                    $changes = array_values(array_filter($this->differences($customer, $values), fn (string $line) => preg_match('/\A(name|phone|opening arrears) /', $line) === 1));
                    if ($changes !== []) {
                        $notes[] = 'Changed in the file but NOT applied (change it on the customer\'s page): '.implode('; ', $changes).'.';
                    }
                }
            } elseif ($match !== null) {
                $notes = [$match->legacy_customer_id === null
                    ? 'Possible duplicate of existing customer '.$match->customer_number.' (same name and phone, added manually). Not imported, to avoid a duplicate account.'
                    : 'Possible duplicate of '.$match->customer_number.' (same name and phone, imported with CustomerID '.$match->legacy_customer_id.'). Not imported: if it is the same person submitted again, keep their first CustomerID in the file.'];
            } elseif ($legacyId !== null && ctype_digit($legacyId) && ($twin = $loose[ltrim($legacyId, '0') ?: '0'] ?? null) !== null) {
                $notes = ['CustomerID '.$legacyId.' matches '.$twin->customer_number.' (imported as '.$twin->legacy_customer_id.') once leading zeros are ignored: Excel may have dropped them. Not imported, to avoid a duplicate. Fix the ID in the file.'];
            } elseif (($values['MatchPhone'] ?? null) !== null && ($first = $this->firstRowByPerson[$this->namePhoneKey((string) $values['Name'], $values['MatchPhone'])] ?? $sourceRow) !== $sourceRow) {
                // The same person on two rows of this file (a Google Form submitted twice gets two CustomerIDs).
                $notes = ['Same name and phone as row '.$first.' of this file. Not imported, to avoid a duplicate account: if it is a second property, give it a different phone or add its connection on the customer\'s page.'];
                if ($values['Phone'] !== null && ! ($this->firstRowPhoneKept[$this->namePhoneKey((string) $values['Name'], $values['MatchPhone'])] ?? true)) {
                    $notes[] = 'Row '.$first.' was imported without a phone: add '.$values['Phone'].' on the customer\'s page.';
                }
            } else {
                $action = self::CREATE;
            }

            // Warnings worth a look (a phone format, a shortened reason). Routine ones are left out: on a real
            // workbook every row had an ID stored as a number by Excel, and the note on all of them hid the rest.
            foreach ($result['issues'] as $issue) {
                // No warning about a phone that is left out anyway (its "was left out" note says why).
                if ($issue['severity'] !== 'error' && ! in_array($issue['code'], self::QUIET_WARNINGS, true)
                    && ! ($issue['field'] === 'Phone' && $values['Phone'] === null)
                    // Nor on a row already imported: the app's phone is what counts now (it may have been corrected).
                    && ! ($issue['field'] === 'Phone' && $legacyId !== null && isset($existing[$legacyId]))) {
                    $notes[] = $issue['field'].': '.$issue['message'];
                }
            }

            // (OpeningArrears is confirmed on the go-live checklist; the import dialog says so once, not on every row.)
            // A zone not on the zones list is created as a new one: a typo ("Belbu") split a zone in two.
            // On a first import (no zones yet) every zone is new: only a spelling close to a more common one in the
            // file is worth a note ("Belbu" on one row, "Belbur" on forty).
            $zone = $values['Zone'] ?? null;
            // Compared as Zone::ensure stores it (spaces collapsed): "Belbur  West" is the existing Belbur West.
            $zone = $zone !== null ? (string) preg_replace('/\s+/u', ' ', trim($zone)) : null;
            if ($action !== self::SKIP && $zone !== null && $zone !== '' && ! in_array(mb_strtolower($zone), array_map('mb_strtolower', $this->knownZones()), true)) {
                $near = collect($this->knownZones())->first(fn (string $known) => levenshtein(mb_strtolower($known), mb_strtolower($zone)) <= 2);
                $ownCount = $this->fileZones[mb_strtolower(trim($zone))][1] ?? 1;
                $inFile = collect($this->fileZones)->filter(fn (array $other, string $key) => $key !== mb_strtolower(trim($zone)) && $other[1] > $ownCount
                    && levenshtein($key, mb_strtolower(trim($zone))) <= 2)->sortByDesc(fn (array $other) => $other[1])->first();
                if ($this->knownZones() !== [] || $inFile !== null) {
                    $notes[] = 'Zone "'.$zone.'" is not on the zones list and will be created'.match (true) {
                        $near !== null => ': did you mean '.$near.'?',
                        $inFile !== null => ': did you mean '.$inFile[0].' (on '.$inFile[1].' rows of this file)?',
                        default => '.',
                    };
                }
            }
        }

        return [
            'source_row' => $sourceRow,
            'legacy_customer_id' => $legacyId,
            'name' => $values['Name'],
            'phone' => $values['Phone'],
            'meter' => $values['MeterNo'],
            'action' => $action,
            'customer_id' => $customerId,
            'customer_number' => $customerNumber,
            'service' => $action === self::SKIP ? null : $service,
            'errors' => $errors,
            // "Left out" only matters on a row that creates something (not on a customer already imported).
            'notes' => [...$notes, ...($errors === [] && $action !== self::SKIP ? $setAside : [])],
        ];
    }

    /**
     * @param  array<string,?string>  $values
     * @param  array<string,int>  $meterCounts
     * @param  array<string,string>  $existingMeters  meter key => status
     * @param  list<string>  $notes
     * @return ServicePlan|null
     */
    private function planService(array $values, array $meterCounts, array $existingMeters, array &$notes): ?array
    {
        $meter = $values['MeterNo'];
        $status = $values['Status'] ?? 'ACTIVE';

        $problem = match (true) {
            $meter === null => 'No meter number, so no connection is created.',
            preg_match('/\A0+\z/', $meter) === 1 => 'Meter number is a placeholder (all zeros); add the connection manually.',
            mb_strlen($meter) > 50 => 'Meter number is longer than 50 characters; add the connection manually.',
            ($meterCounts[self::meterKey($meter)] ?? 0) > 1 => 'Meter '.$meter.' appears on '.$meterCounts[self::meterKey($meter)].' rows in this file (counting leading zeros as the same); add the connection manually to the correct customer.',
            // Installed on another connection, or out of use: say which (a faulty one was "add it manually", and the
            // manual form refused it too).
            isset($existingMeters[self::meterKey($meter)]) => $existingMeters[self::meterKey($meter)] === 'INSTALLED'
                ? 'Meter '.$meter.' is already registered; add the connection manually.'
                : 'Meter '.$meter.' is marked '.strtolower(Meter::STATUSES[$existingMeters[self::meterKey($meter)]] ?? $existingMeters[self::meterKey($meter)]).' under Meters. If it is fine, put it back in stock there and upload again; otherwise use another meter.',
            $values['ConnectionDate'] === null => 'ConnectionDate is missing, so no connection was created.',
            $values['OpeningReading'] === null => 'OpeningReading is missing, so no meter was installed.',
            ! in_array($status, ['ACTIVE', 'DISCONNECTED'], true) => 'Status '.$status.' is not imported; add the connection manually.',
            default => null,
        };

        if ($problem !== null) {
            $notes[] = $problem;

            return null;
        }

        if ($values['Status'] === null) {
            $notes[] = 'Status is blank; the connection is imported as ACTIVE.';
        }

        $disconnectedNotes = null;
        if ($status === 'DISCONNECTED') {
            $disconnectedNotes = implode("\n", array_filter([
                $values['DisconnectedNote'],
                $values['DisconnectedBy'] !== null ? 'Disconnected by (source): '.$values['DisconnectedBy'] : null,
                $values['DisconnectedDate'] === null ? 'Source had no disconnection date; recorded on the import date.' : null,
            ]));
            $notes[] = 'Connection will be recorded as disconnected'.($values['DisconnectedDate'] !== null ? ' on '.$values['DisconnectedDate'] : '').'.';
        } elseif ($values['DisconnectedDate'] !== null || $values['ReconnectedDate'] !== null) {
            $notes[] = 'Past disconnection/reconnection dates are not imported as history.';
        }

        return [
            'connectedAt' => $values['ConnectionDate'],
            'zone' => $values['Zone'] !== null ? ($this->fileZones[mb_strtolower((string) preg_replace('/\s+/u', ' ', trim((string) $values['Zone'])))][0] ?? $values['Zone']) : null,
            'address' => Connection::usableAddress($values['Address']),
            // Stored as compared: without spaces, upper case ("9100 0001" and 91000001 are one meter, and the
            // manual form, search and the readings filter look it up exactly).
            'meterNumber' => mb_strtoupper((string) preg_replace('/\s+/u', '', (string) $meter)),
            'initialReading' => $values['OpeningReading'],
            // When it was read: the first bill is for the round after that reading's (ReadingRound::roundOf).
            'initialReadingOn' => $values['OpeningReadingDate'] ?? null,
            'status' => $status,
            'disconnectedDate' => $values['DisconnectedDate'],
            'disconnectedReason' => $values['DisconnectedReason'],
            'disconnectedNotes' => $disconnectedNotes !== '' ? $disconnectedNotes : null,
        ];
    }

    /**
     * @param  RowPlan  $item
     * @return array{0:string, 1:?int, 2:?int, 3:list<string>}
     */
    private function executeRow(array $item, User $actor): array
    {
        $notes = $item['notes'];

        try {
            return DB::transaction(function () use ($item, $actor, &$notes): array {
                if ($item['action'] === self::CREATE) {
                    $customer = $this->lifecycle->saveCustomer(null, [
                        'name' => (string) $item['name'],
                        'phone' => $item['phone'],
                        'status' => 'ACTIVE',
                        // Cut to the column's size: a refused row with a 52-character ID stopped the whole import here.
                        'legacy_customer_id' => $item['legacy_customer_id'] !== null ? mb_substr($item['legacy_customer_id'], 0, 50) : null,
                    ], $actor);
                    $outcome = CustomerImportResult::CREATED;
                } else {
                    $customer = Customer::query()->lockForUpdate()->findOrFail($item['customer_id']);
                    if ($customer->connections()->exists()) {
                        return [CustomerImportResult::SKIPPED, $customer->id, null, ['Customer '.$customer->customer_number.' already has a connection; nothing to change.']];
                    }
                    $outcome = CustomerImportResult::SERVICE_ADDED;
                }

                $connection = null;
                if ($item['service'] !== null) {
                    try {
                        $connection = DB::transaction(fn (): Connection => $this->createService($customer, $item['service'], $actor));
                    } catch (ValidationException|UniqueConstraintViolationException $exception) {
                        if ($item['action'] === self::ADD_SERVICE) {
                            throw $exception;
                        }
                        // The customer is still useful on its own; the service can be added by hand.
                        $notes[] = 'Customer created, but the connection was not: '.$this->describe($exception);
                    }
                }

                return [$outcome, $customer->id, $connection?->id, $notes];
            });
        } catch (UniqueConstraintViolationException) {
            return [CustomerImportResult::SKIPPED, null, null, ['This customer was imported by another request at the same time; nothing was duplicated.']];
        } catch (ValidationException $exception) {
            return [CustomerImportResult::FAILED, $item['customer_id'], null, [$this->describe($exception)]];
        } catch (AuthorizationException $exception) {
            // The admin running it was deactivated meanwhile: the whole run stops with that said (each remaining
            // row failed as "unexpected error").
            throw $exception;
        } catch (Throwable $exception) {
            Log::error('Customer import row failed.', ['source_row' => $item['source_row'], 'exception' => $exception]);

            return [CustomerImportResult::FAILED, $item['customer_id'], null, ['Unexpected error while importing this row. Nothing was saved for it; see the application log.']];
        }
    }

    /** @param ServicePlan $service */
    private function createService(Customer $customer, array $service, User $actor): Connection
    {
        $connection = $this->lifecycle->createConnectionWithMeter($customer->id, [
            'connectedAt' => $service['connectedAt'],
            'zone' => $service['zone'],
            'address' => $service['address'],
            'meterNumber' => $service['meterNumber'],
            'initialReading' => $service['initialReading'],
            'initialReadingOn' => $service['initialReadingOn'],
        ], $actor, historical: true);

        if ($service['status'] === 'DISCONNECTED') {
            $this->statuses->disconnect(
                $connection,
                $service['disconnectedDate'] !== null ? CarbonImmutable::parse($service['disconnectedDate']) : BusinessDate::today(),
                $service['disconnectedReason'] ?? 'Disconnected before import',
                $actor,
                $service['disconnectedNotes'],
                historical: true,
            );
            $connection->refresh();
        }

        return $connection;
    }

    private function describe(Throwable $exception): string
    {
        if ($exception instanceof ValidationException) {
            return implode(' ', array_merge(...array_values($exception->errors())));
        }

        return 'That meter or customer number is already in use.';
    }

    /**
     * What the file says differently about a customer already imported.
     *
     * @param  array<string, mixed>  $values
     * @return list<string>
     */
    private function differences(Customer $customer, array $values): array
    {
        $original = $this->originals[(string) $customer->legacy_customer_id] ?? null;
        $connection = $customer->connections->first();
        $installation = $connection?->meterInstallations->first();
        // What the app holds now, for each field the file can change.
        $live = [
            'Name' => $customer->name,
            'Phone' => $customer->phone,
            'Status' => $connection?->status,
            'MeterNo' => $installation?->meter?->meter_number,
            'Zone' => $connection?->zone,
            'OpeningReading' => $installation !== null ? (string) $installation->initial_reading : null,
            'OpeningArrears' => $this->confirmedArrears[$customer->id] ?? null,
            'Address' => $connection !== null ? Connection::usableAddress($connection->address) : null,
            'ConnectionDate' => $connection?->connected_at !== null ? CarbonImmutable::parse((string) $connection->connected_at)->toDateString() : null,
        ];
        $same = fn (string $field, ?string $a, ?string $b): bool => match ($field) {
            'Name', 'Zone', 'Address' => mb_strtolower((string) preg_replace('/\s+/u', ' ', trim((string) $a))) === mb_strtolower((string) preg_replace('/\s+/u', ' ', trim((string) $b))),
            'Phone' => self::lastNine((string) $a) === self::lastNine((string) $b),
            'MeterNo' => self::meterKey((string) $a) === self::meterKey((string) $b),
            'Status' => ($a ?? 'ACTIVE') === ($b ?? 'ACTIVE'),
            'OpeningReading', 'OpeningArrears' => self::sameAmount($a, $b),
            'ConnectionDate' => substr((string) $a, 0, 10) === substr((string) $b, 0, 10),
            default => $a === $b,
        };
        $labels = ['Name' => 'name', 'Phone' => 'phone', 'Status' => 'connection', 'MeterNo' => 'meter', 'Zone' => 'zone', 'OpeningReading' => 'opening reading', 'OpeningArrears' => 'opening arrears',
            'Address' => 'address', 'ConnectionDate' => 'connection date'];
        $changes = [];
        foreach ($labels as $field => $label) {
            $file = $values[$field] ?? null;
            // An empty address Excel saved as a number ("0.0", "0", "n/a") is no address.
            if ($field === 'Address') {
                $file = Connection::usableAddress($file);
            }
            if ($file === null || ($field === 'Status' && ! in_array($file, ['ACTIVE', 'DISCONNECTED'], true))) {
                continue;
            }
            // Already what the app holds (corrected in the app, or confirmed at go-live): nothing to apply.
            if (($live[$field] ?? null) !== null && $same($field, $live[$field], $file)) {
                continue;
            }
            // Against the imported row when there is one; otherwise (imported before rows were kept) the app.
            $before = $original !== null ? ($original[$field] ?? ($field === 'Status' ? 'ACTIVE' : null)) : ($live[$field] ?? null);
            // Arrears unchanged in the file since the import: nothing to say, even when go-live confirmed another
            // figure on purpose (re-uploading the same file suggested undoing that decision).
            if ($field === 'OpeningArrears' && $original !== null && isset($original['OpeningArrears']) && $same($field, $original['OpeningArrears'], $file)) {
                continue;
            }
            // The opening balance confirmed at go-live is what the account started with, whatever the sheet said,
            // plus adjustments posted since to correct it (else the note asked for the same adjustment again).
            if ($field === 'OpeningArrears' && isset($this->confirmedArrears[$customer->id])) {
                $before = $this->confirmedArrears[$customer->id];
                if ($same($field, $before, $file)) {
                    continue;
                }
            }
            if ($field === 'Address' && $before !== null) {
                $before = Connection::usableAddress($before);
            }
            // A value missing from the import (a phone left out, no zone or address then): compared with the app,
            // and a change from nothing is still a change ("nothing to change" hid a corrected phone).
            if ($before === null && $original !== null && in_array($field, ['Phone', 'Zone', 'Address'], true)) {
                $before = $live[$field] ?? 'none';
                if ($before !== 'none' && $same($field, $before, $file)) {
                    continue;
                }
            }
            // An opening amount added to the file after the import is a change too (shown as "none").
            if ($before === null && $original !== null && in_array($field, ['OpeningArrears', 'OpeningReading'], true)) {
                $before = 'none';
            }
            if ($before === null || $same($field, $before, $file)) {
                continue;
            }
            $show = fn (?string $value) => match ($field) {
                'Status' => strtolower((string) ($value ?? 'ACTIVE')),
                'Name' => '"'.$value.'"',
                'Zone' => (string) preg_replace('/\s+/u', ' ', trim((string) $value)), // as it will be stored
                default => (string) $value,
            };
            $line = $label.' '.$show($before).' → '.$show($file);
            if ($field !== 'OpeningArrears' && $original !== null && ($live[$field] ?? null) !== null && ! $same($field, $before, $live[$field])) {
                $line .= ' (already changed in the app to '.$show($live[$field]).')';
            }
            if ($field === 'OpeningArrears') {
                $line .= match (true) {
                    isset($this->confirmedArrears[$customer->id]) => ' (the opening balance confirmed at go-live is '.$before.'; adjustments posted since are not counted here. Check the account statement before adding anything: the difference may be posted already)',
                    $before === 'none' => ' (go-live is not confirmed yet: enter '.$file.' on the go-live checklist if it is right)',
                    default => ' (go-live is not confirmed yet and its checklist shows '.$before.': enter '.$file.' there if it is right)',
                };
            }
            $changes[] = $line;
        }

        return $changes;
    }

    private static function sameAmount(?string $a, ?string $b): bool
    {
        try {
            return Decimal::compare(Decimal::normalize((string) $a, 4), Decimal::normalize((string) $b, 4), 4) === 0;
        } catch (\InvalidArgumentException) {
            return trim((string) $a) === trim((string) $b);
        }
    }

    /** @var list<string>|null */
    private ?array $zoneNames = null;

    /** @var array<array-key, array<array-key, true>> all-digit CustomerIDs in the file, by their value without leading zeros */
    private array $looseIds = [];

    /** @var array<string, int> the first source row for each name and phone in the file being planned */
    private array $firstRowByPerson = [];

    /** @var array<string, bool> */
    private array $firstRowPhoneKept = [];

    /** @var array<string, array{0: string, 1: int}> each zone in the file (lower case): its first spelling and how many rows use it */
    private array $fileZones = [];

    /** Fields a row that only added a connection to an existing customer applied. */
    private const SERVICE_FIELDS = ['MeterNo', 'Zone', 'Status', 'OpeningReading', 'ConnectionDate', 'Address'];

    /** @var array<int, string> opening balance confirmed at go-live, by customer id */
    private array $confirmedArrears = [];

    /** @var array<string, array<string, string>> the imported row's values for each existing legacy ID */
    private array $originals = [];

    /** @return list<string> */
    private function knownZones(): array
    {
        return $this->zoneNames ??= Zone::names();
    }

    /** A meter number as compared: all-digit numbers without leading zeros. */
    private static function meterKey(string $meter): string
    {
        // "2310 3325" is meter 23103325 and "abc123" is ABC123: compared without spaces or case.
        return Meter::key($meter);
    }

    private function namePhoneKey(string $name, ?string $phone): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($name))).'|'.self::lastNine((string) $phone);
    }

    private static function lastNine(string $phone): string
    {
        return substr((string) preg_replace('/\D/', '', $phone), -9);
    }
}
