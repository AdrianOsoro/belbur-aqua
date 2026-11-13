<?php

namespace App\Imports\Customers;

use App\Models\Connection;
use App\Models\Customer;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportResult;
use App\Models\Meter;
use App\Models\User;
use App\Services\ConnectionStatusService;
use App\Services\CustomerConnectionLifecycleService;
use App\Support\BusinessDate;
use App\Support\Staff;
use Carbon\CarbonImmutable;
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
 * @phpstan-type ServicePlan array{connectedAt:string, zone:?string, address:?string, meterNumber:string, initialReading:string, status:string, disconnectedDate:?string, disconnectedReason:?string, disconnectedNotes:?string}
 * @phpstan-type RowPlan array{source_row:int, legacy_customer_id:?string, name:?string, phone:?string, meter:?string, action:string, customer_id:?int, customer_number:?string, service:?ServicePlan, errors:list<string>, notes:list<string>}
 */
final class CustomerImporter
{
    /** Warnings that do not need a person's attention, so are not shown as notes on the plan. */
    private const QUIET_WARNINGS = ['TEXT_TRIMMED', 'STATUS_NORMALIZED', 'NUMERIC_IDENTIFIER_CONVERTED'];

    public const CREATE = 'CREATE';

    public const ADD_SERVICE = 'ADD_SERVICE';

    public const SKIP = 'SKIP';

    private const LOCK_NAMESPACE = 72540;

    public function __construct(
        private CustomerConnectionLifecycleService $lifecycle,
        private ConnectionStatusService $statuses,
        private CustomerImportNormalizer $normalizer,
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
        foreach ($batch->rows()->orderBy('source_row')->get() as $row) {
            $rows[] = [$row->source_row, $this->normalizer->normalize($row->source_values, $row->source_types)];
        }

        $idCounts = $meterCounts = $phones = [];
        foreach ($rows as [, $result]) {
            $values = $result['normalized'];
            if ($values['CustomerID'] !== null) {
                $idCounts[$values['CustomerID']] = ($idCounts[$values['CustomerID']] ?? 0) + 1;
            }
            if ($values['MeterNo'] !== null) {
                $meterCounts[$values['MeterNo']] = ($meterCounts[$values['MeterNo']] ?? 0) + 1;
            }
            if ($values['Phone'] !== null) {
                $phones[$values['Phone']] = true;
            }
        }

        $existing = [];
        foreach (array_chunk(array_map('strval', array_keys($idCounts)), 1000) as $chunk) {
            Customer::query()->whereIn('legacy_customer_id', $chunk)->withCount('connections')
                ->get(['id', 'customer_number', 'name', 'legacy_customer_id'])
                ->each(function (Customer $customer) use (&$existing): void {
                    $existing[(string) $customer->legacy_customer_id] = $customer;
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

        $existingMeters = [];
        foreach (array_chunk(array_map('strval', array_keys($meterCounts)), 1000) as $chunk) {
            foreach (Meter::query()->whereIn('meter_number', $chunk)->pluck('meter_number') as $meter) {
                $existingMeters[$meter] = true;
            }
        }

        // Customers created by hand (no import ID) that may be the same person as a source row. Phones are
        // compared on their last 9 digits: "0712 000 001" typed by hand is 0712000001 in the file.
        $unlinked = [];
        $lastNine = array_values(array_unique(array_filter(array_map(fn ($phone) => self::lastNine((string) $phone), array_keys($phones)))));
        foreach (array_chunk($lastNine, 1000) as $chunk) {
            Customer::query()->whereNull('legacy_customer_id')
                ->whereIn(DB::raw("RIGHT(REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', '', 'g'), 9)"), $chunk)
                ->get(['id', 'customer_number', 'name', 'phone'])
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
                [$outcome, $customerId, $connectionId, $messages] = $item['action'] === self::SKIP
                    ? [CustomerImportResult::SKIPPED, $item['customer_id'], null, [...$item['errors'], ...$item['notes']]]
                    : $this->executeRow($item, $actor);

                CustomerImportResult::query()->create([
                    'run_id' => $runId,
                    'batch_id' => $batch->id,
                    'source_row' => $item['source_row'],
                    'legacy_customer_id' => $item['legacy_customer_id'],
                    'outcome' => $outcome,
                    'customer_id' => $customerId,
                    'connection_id' => $connectionId,
                    'messages' => $messages,
                    'imported_by' => $actor->id,
                ]);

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
     * @param  array<string,true>  $existingMeters
     * @param  array<string,Customer>  $unlinked
     * @param  array<string,Customer>  $loose
     * @return RowPlan
     */
    private function planRow(int $sourceRow, array $result, array $idCounts, array $meterCounts, array $existing, array $existingMeters, array $unlinked, array $loose = []): array
    {
        $values = $result['normalized'];
        $legacyId = $values['CustomerID'];
        $errors = [];
        foreach ($result['issues'] as $issue) {
            if ($issue['severity'] === 'error') {
                $errors[] = $issue['field'].': '.$issue['message'];
            }
        }
        if ($legacyId !== null && mb_strlen($legacyId) > 50) {
            $errors[] = 'CustomerID: must be at most 50 characters.';
        }
        if ($values['Phone'] !== null && mb_strlen($values['Phone']) > 30) {
            $errors[] = 'Phone: must be at most 30 characters.';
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
            $match = $customer === null && $values['Phone'] !== null
                ? ($unlinked[$this->namePhoneKey((string) $values['Name'], $values['Phone'])] ?? null)
                : null;

            if ($customer !== null) {
                $customerId = $customer->id;
                $customerNumber = $customer->customer_number;
                if ($customer->connections_count > 0) {
                    $notes = ['Already imported as '.$customerNumber.' with a connection; nothing to change.'];
                } elseif ($service === null) {
                    array_unshift($notes, 'Already imported as '.$customerNumber.'; no service data to add.');
                } else {
                    $action = self::ADD_SERVICE;
                    array_unshift($notes, 'Customer '.$customerNumber.' already exists; its connection and meter will be added.');
                    if (mb_strtolower($customer->name) !== mb_strtolower((string) $values['Name'])) {
                        $notes[] = 'Name in the file differs from the existing customer; the existing name is kept.';
                    }
                }
            } elseif ($match !== null) {
                $notes = ['Possible duplicate of existing customer '.$match->customer_number.' (same name and phone, added manually). Not imported, to avoid a duplicate account.'];
            } elseif ($legacyId !== null && ctype_digit($legacyId) && ($twin = $loose[ltrim($legacyId, '0') ?: '0'] ?? null) !== null) {
                $notes = ['CustomerID '.$legacyId.' matches '.$twin->customer_number.' (imported as '.$twin->legacy_customer_id.') once leading zeros are ignored: Excel may have dropped them. Not imported, to avoid a duplicate. Fix the ID in the file.'];
            } else {
                $action = self::CREATE;
            }

            // Warnings worth a look (a phone format, a shortened reason). Routine ones are left out: on a real
            // workbook every row had an ID stored as a number by Excel, and the note on all of them hid the rest.
            foreach ($result['issues'] as $issue) {
                if ($issue['severity'] !== 'error' && ! in_array($issue['code'], self::QUIET_WARNINGS, true)) {
                    $notes[] = $issue['field'].': '.$issue['message'];
                }
            }

            if ($action !== self::SKIP && $values['OpeningArrears'] !== null && (float) $values['OpeningArrears'] !== 0.0) {
                $notes[] = 'OpeningArrears is not imported. Record the opening balance separately once reconciled.';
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
            'notes' => $notes,
        ];
    }

    /**
     * @param  array<string,?string>  $values
     * @param  array<string,int>  $meterCounts
     * @param  array<string,true>  $existingMeters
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
            ($meterCounts[$meter] ?? 0) > 1 => 'Meter '.$meter.' appears on '.$meterCounts[$meter].' rows in this file; add the connection manually to the correct customer.',
            isset($existingMeters[$meter]) => 'Meter '.$meter.' is already registered; add the connection manually.',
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
            'zone' => $values['Zone'],
            'address' => $values['Address'] === '0' ? null : $values['Address'],
            'meterNumber' => $meter,
            'initialReading' => $values['OpeningReading'],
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
                        'legacy_customer_id' => $item['legacy_customer_id'],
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
        ], $actor);

        if ($service['status'] === 'DISCONNECTED') {
            $this->statuses->disconnect(
                $connection,
                $service['disconnectedDate'] !== null ? CarbonImmutable::parse($service['disconnectedDate']) : BusinessDate::today(),
                $service['disconnectedReason'] ?? 'Disconnected before import',
                $actor,
                $service['disconnectedNotes'],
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

    private function namePhoneKey(string $name, ?string $phone): string
    {
        return mb_strtolower(trim($name)).'|'.self::lastNine((string) $phone);
    }

    private static function lastNine(string $phone): string
    {
        return substr((string) preg_replace('/\D/', '', $phone), -9);
    }
}
