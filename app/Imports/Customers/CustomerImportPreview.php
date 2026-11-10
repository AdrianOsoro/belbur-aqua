<?php

namespace App\Imports\Customers;

use App\Imports\Customers\Readers\CustomerSourceReader;
use App\Imports\Customers\Readers\ReaderLimits;
use App\Imports\Customers\Readers\ReaderMemoryBudget;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportRow;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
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
 * @phpstan-type PlanRow array{source_row:int,legacy_customer_id:?string,fingerprint:string,source_values:array<string,?string>,source_types:array<string,string>,normalized_values:array<string,?string>,issues:list<Issue>,category:string}
 */
class CustomerImportPreview
{
    public const POLICY_VERSION = 'customer-preview-v1';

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
                        // Database-dependent decisions are made live by CustomerImporter, not frozen here.
                        'category' => self::hasErrors($result['issues']) ? 'CONFLICT' : 'READY',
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

    /** @param list<Issue> $issues */
    private static function hasErrors(array $issues): bool
    {
        foreach ($issues as $issue) {
            if ($issue['severity'] === 'error') {
                return true;
            }
        }

        return false;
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
