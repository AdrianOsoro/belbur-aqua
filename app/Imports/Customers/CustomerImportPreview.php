<?php

namespace App\Imports\Customers;

use App\Imports\Customers\Readers\CustomerSourceReader;
use App\Imports\Customers\Readers\ReaderLimits;
use App\Imports\Customers\Readers\ReaderMemoryBudget;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportRow;
use App\Models\User;
use App\Support\Csv;
use App\Support\Staff;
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
        private readonly NormalizesImportRows $normalizer,
        private readonly GoLivePreparation $preparation,
    ) {}

    public function stage(UploadedFile $upload, User $actor): CustomerImportBatch
    {
        $actor = Staff::admin($actor);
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
            // The live billing workbook (a Readings_Bills sheet beside Customers): its Arrears column goes stale, so
            // each customer's opening balance is worked out from their bills and payments (go-live:prepare), and
            // the per-customer reconciliation is kept beside the upload. Any other file is read as it is.
            $prepared = null;
            if ($extension === 'xlsx') {
                try {
                    $prepared = $this->preparation->fromWorkbook($disk->path($path));
                } catch (\Exception) {
                    // Not the billing workbook, or not a readable workbook at all: the ordinary reader decides
                    // (and reports a broken file as it always has).
                    $prepared = null;
                }
            }
            try {
                $source = $prepared !== null ? $this->preparedSource($prepared['import']) : $this->reader->read($disk->path($path), $extension);
                if ($prepared !== null) {
                    $disk->put($id.'/reconciliation.csv', $this->csv(GoLivePreparation::REPORT_HEADERS, $prepared['report']), ['visibility' => 'private']);
                }
                $sheet = $source['sheet'];
                $header = $source['header_row'];
                // All rows checked in one go (one run of the Rust normalizer when it is switched on).
                // The rows are a list, and results come back as one: paired by position.
                $results = $this->normalizer->normalizeAll(array_map(fn (array $row): array => ['values' => $row['values'], 'types' => $row['types']], $source['rows']));
                foreach ($source['rows'] as $index => $row) {
                    $budget->assertAvailable(1024 * 1024);
                    $result = $results[$index];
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

            return DB::transaction(function () use ($actor, $id, $path, $upload, $extension, $checksum, $sheet, $header, $error, $plan, $budget, $prepared): CustomerImportBatch {
                // Authorization must remain valid through audit commit, including FK creator locks.
                $lockedActor = Staff::admin($actor);
                $summary = ['total' => count($plan), 'ready' => 0, 'deferred' => 0, 'conflict' => 0, 'identical_retry' => 0];
                foreach ($plan as $row) {
                    $summary[strtolower($row['category'])]++;
                }
                if ($prepared !== null && $error === null) {
                    $summary['prepared'] = [
                        'agreed' => (int) $prepared['summary']['balances_agreed'],
                        'to_decide' => (int) $prepared['summary']['balances_to_decide'],
                        'arrears_total' => (string) $prepared['summary']['arrears_total'],
                        'to_check' => (int) $prepared['summary']['to_check'],
                    ];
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

    /**
     * The prepared rows in the shape the readers return (every value text, rows numbered from 2 under a header).
     *
     * @param  list<array<string, string>>  $rows
     * @return array{sheet: string, header_row: int, rows: list<array{row_number: int, values: array<string, ?string>, types: array<string, string>}>}
     */
    private function preparedSource(array $rows): array
    {
        $out = [];
        foreach ($rows as $index => $row) {
            $values = [];
            $types = [];
            foreach ($row as $header => $value) {
                if (in_array($header, CustomerSourceReader::HEADERS, true)) {
                    $values[$header] = trim((string) $value) === '' ? null : (string) $value;
                    $types[$header] = 'text';
                }
            }
            $out[] = ['row_number' => $index + 2, 'values' => $values, 'types' => $types];
        }

        return ['sheet' => 'Customers (balances from bills and payments)', 'header_row' => 1, 'rows' => $out];
    }

    /**
     * @param  list<string>  $headers
     * @param  list<array<string, string>>  $rows
     */
    private function csv(array $headers, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new RuntimeException('Could not write the reconciliation report.');
        }
        Csv::row($handle, $headers);
        foreach ($rows as $row) {
            Csv::row($handle, array_map(fn (string $header): string => (string) ($row[$header] ?? ''), $headers));
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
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
