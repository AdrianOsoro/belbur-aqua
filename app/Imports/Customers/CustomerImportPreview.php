<?php

namespace App\Imports\Customers;

use App\Imports\Customers\Readers\CustomerSourceReader;
use App\Imports\Customers\Readers\ReaderLimits;
use App\Imports\Customers\Readers\ReaderMemoryBudget;
use App\Models\Customer;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportRow;
use App\Models\Meter;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * A preview is evidence, not a reservation, operational import, or authorization to bill.
 *
 * @phpstan-type Issue array{code:string,field:string,message:string,severity:string}
 * @phpstan-type PlanRow array{source_row:int,legacy_customer_id:?string,fingerprint:string,source_values:array<string,?string>,source_types:array<string,string>,normalized_values:array<string,?string>,issues:list<Issue>,deferred:bool,category:string}
 */
class CustomerImportPreview
{
    public const POLICY_VERSION = 'customer-preview-v1';

    public const CATEGORIES = ['READY', 'DEFERRED', 'CONFLICT', 'IDENTICAL_RETRY'];

    public function __construct(
        private readonly CustomerSourceReader $reader,
        private readonly CustomerImportNormalizer $normalizer,
    ) {}

    public static function assertAdministrator(?User $actor): User
    {
        $fresh = $actor?->fresh();
        if (! $fresh instanceof User || ! $fresh->active || $fresh->role !== 'ADMIN') {
            throw new AuthorizationException('Only active administrators may review customer imports.');
        }

        return $fresh;
    }

    public function stage(UploadedFile $upload, User $actor): CustomerImportBatch
    {
        $actor = self::assertAdministrator($actor);
        $extension = strtolower($upload->getClientOriginalExtension());
        $size = $upload->isValid() ? filesize($upload->getPathname()) : false;
        if (! in_array($extension, ['csv', 'xlsx'], true) || $size === false || $size < 1 || $size > (new ReaderLimits)->fileBytes) {
            throw ValidationException::withMessages(['upload' => 'Choose a nonempty CSV or XLSX file within the upload size limit.']);
        }

        $id = (string) Str::uuid();
        $path = $id.'/source.'.$extension;
        $disk = Storage::disk('customer-imports');
        $stream = fopen($upload->getPathname(), 'rb');
        if ($stream === false) {
            throw ValidationException::withMessages(['upload' => 'The upload could not be opened. Please upload it again.']);
        }
        try {
            try {
                $disk->put($path, $stream, ['visibility' => 'private']);
            } finally {
                fclose($stream);
            }
            $budget = new ReaderMemoryBudget;
            // Only the frozen private copy is parsed; temporary uploads are not trusted afterward.
            $checksum = hash_file('sha256', $disk->path($path));
            if ($checksum === false) {
                throw new RuntimeException('Unable to fingerprint the private source.');
            }
            $sheet = null;
            $header = null;
            $error = null;
            $plan = [];
            try {
                $source = $this->reader->read($disk->path($path), $extension);
                $sheet = $source['sheet'];
                $header = $source['header_row'];
                foreach ($source['rows'] as $row) {
                    $budget->assertAvailable(1024 * 1024);
                    $result = $this->normalizer->normalize($row['values'], $row['types']);
                    $legacy = $result['normalized']['CustomerID'];
                    $plan[] = [
                        'source_row' => $row['row_number'],
                        'legacy_customer_id' => $legacy !== null && mb_strlen($legacy) <= 50 ? $legacy : null,
                        'fingerprint' => hash('sha256', json_encode([self::POLICY_VERSION, $result['normalized']], JSON_THROW_ON_ERROR)),
                        'source_values' => array_replace(array_fill_keys(CustomerSourceReader::HEADERS, null), $row['values']),
                        'source_types' => array_replace(array_fill_keys(CustomerSourceReader::HEADERS, 'text'), $row['types']),
                        'normalized_values' => $result['normalized'],
                        'issues' => $result['issues'],
                        'deferred' => $result['deferred'],
                        'category' => '',
                    ];
                }
                unset($source);
                if ($plan === []) {
                    $error = 'EMPTY_SOURCE';
                }
            } catch (ValidationException) {
                // Failed attempts retain their original private evidence, never partial row plans.
                $error = 'UNREADABLE_SOURCE';
                $plan = [];
            }

            return DB::transaction(function () use ($actor, $id, $path, $upload, $extension, $checksum, $sheet, $header, $error, $plan, $budget): CustomerImportBatch {
                // Authorization must remain valid through audit commit, including FK creator locks.
                $lockedActor = User::query()->whereKey($actor->id)->sharedLock()->first();
                if (! $lockedActor instanceof User || ! $lockedActor->active || $lockedActor->role !== 'ADMIN') {
                    throw new AuthorizationException('Administrator access was revoked before staging.');
                }
                $plan = $this->classify($plan, $budget);
                $summary = ['total' => count($plan), 'ready' => 0, 'deferred' => 0, 'conflict' => 0, 'identical_retry' => 0];
                foreach ($plan as $row) {
                    $summary[strtolower($row['category'])]++;
                }
                $manifestContext = hash_init('sha256');
                hash_update($manifestContext, self::POLICY_VERSION.':'.$checksum);
                foreach ($plan as $row) {
                    hash_update($manifestContext, json_encode([$row['source_row'], $row['fingerprint'], $row['category'], $row['issues']], JSON_THROW_ON_ERROR));
                }
                $manifest = hash_final($manifestContext);
                $batch = CustomerImportBatch::query()->create([
                    'id' => $id, 'created_by' => $lockedActor->id,
                    'source_name' => $this->sourceName($upload, $extension), 'source_type' => $extension,
                    'storage_path' => $path, 'source_checksum' => $checksum,
                    'policy_version' => self::POLICY_VERSION, 'status' => $error === null ? 'PREVIEWED' : 'FAILED',
                    'sheet_name' => $sheet, 'header_row' => $header, 'manifest_hash' => $manifest,
                    'summary' => $summary, 'error_code' => $error,
                ]);

                // Bulk staging inserts are safe here: no operational model or domain writer is called.
                foreach (array_chunk($plan, 100) as $chunk) {
                    $bytes = 0;
                    foreach ($chunk as $row) {
                        foreach (['source_values', 'normalized_values'] as $field) {
                            foreach ($row[$field] as $value) {
                                $bytes += strlen($value ?? '');
                            }
                        }
                    }
                    $budget->assertAvailable($bytes * 5 + 1024 * 1024);
                    $attributes = [];
                    foreach ($chunk as $row) {
                        unset($row['deferred']);
                        $model = new CustomerImportRow($row + ['batch_id' => $id]);
                        $model->setCreatedAt(now());
                        $model->setUpdatedAt(now());
                        $attributes[] = $model->getAttributes();
                    }
                    CustomerImportRow::query()->insert($attributes);
                }

                return $batch;
            });
        } catch (Throwable $exception) {
            // Do not remove prior evidence or leave a new unaudited upload on failed persistence.
            $disk->delete($path);
            throw $exception;
        }
    }

    /**
     * @param  list<PlanRow>  $plan
     * @return list<PlanRow>
     */
    private function classify(array $plan, ReaderMemoryBudget $budget): array
    {
        if ($plan === []) {
            return [];
        }
        $budget->assertAvailable(2 * 1024 * 1024);
        $idCounts = $meterCounts = [];
        $ids = $meters = $namePhonePairs = [];
        foreach ($plan as $row) {
            $values = $row['normalized_values'];
            $id = $row['legacy_customer_id'];
            $meter = $values['MeterNo'];
            if ($id !== null) {
                $ids['id:'.$id] = $id;
                $idCounts['id:'.$id] = ($idCounts['id:'.$id] ?? 0) + 1;
            }
            if ($meter !== null) {
                $meters['meter:'.$meter] = $meter;
                $meterCounts['meter:'.$meter] = ($meterCounts['meter:'.$meter] ?? 0) + 1;
            }
            if ($values['Name'] !== null && $values['Phone'] !== null) {
                $namePhonePairs[$this->pair($values['Name'], $values['Phone'])] = [
                    'name' => mb_strtolower($values['Name']), 'phone' => $values['Phone'],
                ];
            }
        }

        $existingIds = $existingMeters = $existingPairs = $history = [];
        foreach (array_chunk(array_values($ids), 500) as $chunk) {
            $budget->assertAvailable(2 * 1024 * 1024);
            foreach (Customer::query()->whereIn('legacy_customer_id', $chunk)->pluck('legacy_customer_id') as $id) {
                $existingIds['id:'.$id] = true;
            }
            $prior = CustomerImportRow::query()
                ->join('customer_import_batches as batch', 'batch.id', '=', 'customer_import_rows.batch_id')
                ->where('batch.policy_version', self::POLICY_VERSION)->where('batch.status', 'PREVIEWED')
                ->whereIn('customer_import_rows.legacy_customer_id', $chunk)
                ->whereIn('customer_import_rows.category', ['READY', 'DEFERRED', 'IDENTICAL_RETRY'])
                ->select(['customer_import_rows.legacy_customer_id', 'customer_import_rows.fingerprint'])
                ->distinct()->limit(10001)->get();
            if ($prior->count() > 10000) {
                throw ValidationException::withMessages(['upload' => 'The preview history requires administrator review before this source can be staged.']);
            }
            foreach ($prior as $row) {
                $budget->assertAvailable(65536);
                $history['id:'.$row->legacy_customer_id][$row->fingerprint] = true;
            }
        }
        foreach (array_chunk(array_values($meters), 500) as $chunk) {
            foreach (Meter::query()->whereIn('meter_number', $chunk)->pluck('meter_number') as $meter) {
                $existingMeters['meter:'.$meter] = true;
            }
        }
        // Query actual source pairs, not their Cartesian product. DISTINCT bounds results even
        // when many existing customers share a name/phone pair; phone alone never merges identities.
        foreach (array_chunk(array_values($namePhonePairs), 250) as $chunk) {
            $budget->assertAvailable(2 * 1024 * 1024);
            $matches = Customer::query()->selectRaw('lower(name) as name, phone')
                ->where(function (Builder $query) use ($chunk): void {
                    foreach ($chunk as $pair) {
                        $query->orWhere(function (Builder $query) use ($pair): void {
                            $query->whereRaw('lower(name) = ?', [$pair['name']])->where('phone', $pair['phone']);
                        });
                    }
                })->distinct()->get();
            foreach ($matches as $customer) {
                $existingPairs[$this->pair($customer->name, $customer->phone)] = true;
            }
        }

        foreach ($plan as &$row) {
            $budget->assertAvailable(65536);
            $values = $row['normalized_values'];
            $id = $row['legacy_customer_id'];
            $meter = $values['MeterNo'];
            if ($id !== null && ($idCounts['id:'.$id] ?? 0) > 1) {
                $row['issues'][] = $this->issue('DUPLICATE_CUSTOMER_ID', 'CustomerID', 'This customer ID occurs in multiple source rows.');
            }
            if ($meter !== null && ($meterCounts['meter:'.$meter] ?? 0) > 1) {
                $row['issues'][] = $this->issue('DUPLICATE_METER', 'MeterNo', 'This meter occurs in multiple source rows; ownership must be reviewed.');
            }
            if ($id !== null && isset($existingIds['id:'.$id])) {
                $row['issues'][] = $this->issue('EXISTING_CUSTOMER_ID', 'CustomerID', 'An existing customer has this legacy ID. No record will be adopted or overwritten.');
            }
            if ($meter !== null && isset($existingMeters['meter:'.$meter])) {
                $row['issues'][] = $this->issue('EXISTING_METER', 'MeterNo', 'This meter already exists. Its ownership and installation must be reviewed; no association will change.');
            }
            if ($values['Name'] !== null && $values['Phone'] !== null && isset($existingPairs[$this->pair($values['Name'], $values['Phone'])])) {
                $row['issues'][] = $this->issue('POSSIBLE_CUSTOMER_MATCH', 'CustomerID', 'An existing customer has the same name and phone. Review the identity; no automatic merge is allowed.');
            }
            $prior = $id === null ? [] : ($history['id:'.$id] ?? []);
            $identical = isset($prior[$row['fingerprint']]);
            if ($prior !== [] && ! $identical) {
                $row['issues'][] = $this->issue('PRIOR_PREVIEW_CHANGED', 'CustomerID', 'A previous valid preview has a different payload for this ID. Review the source change; no prior preview is replaced.');
            }
            $hasErrors = array_filter($row['issues'], static fn (array $issue): bool => $issue['severity'] === 'error') !== [];
            $row['category'] = $hasErrors ? 'CONFLICT' : ($identical ? 'IDENTICAL_RETRY' : ($row['deferred'] ? 'DEFERRED' : 'READY'));
            if ($row['category'] === 'IDENTICAL_RETRY') {
                $row['issues'][] = [
                    'code' => 'IDENTICAL_PREVIEW', 'field' => 'CustomerID', 'severity' => 'warning',
                    'message' => 'An identical validated preview exists under this policy. This does not mean the customer has been imported.',
                ];
            }
        }
        unset($row);

        return $plan;
    }

    private function pair(string $name, ?string $phone): string
    {
        return json_encode([mb_strtolower($name), $phone], JSON_THROW_ON_ERROR);
    }

    /** @return Issue */
    private function issue(string $code, string $field, string $message): array
    {
        return ['code' => $code, 'field' => $field, 'message' => $message, 'severity' => 'error'];
    }

    private function sourceName(UploadedFile $upload, string $extension): string
    {
        $name = basename(str_replace('\\', '/', $upload->getClientOriginalName()));
        if (! mb_check_encoding($name, 'UTF-8')) {
            return 'customers.'.$extension;
        }
        $name = preg_replace('/[\p{Cc}\p{Cf}]/u', '', $name) ?? '';

        return $name === '' ? 'customers.'.$extension : mb_substr($name, 0, 180);
    }
}
