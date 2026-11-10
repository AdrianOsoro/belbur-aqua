<?php

namespace Tests\Feature;

use App\Imports\Customers\CustomerImportPreview;
use App\Imports\Customers\Readers\CustomerSourceReader;
use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\CustomerImportBatch;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\TariffSchedule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\CustomerImportFixture;
use Tests\TestCase;

final class CustomerImportPreviewTest extends TestCase
{
    use RefreshDatabase;

    private const DOMAIN_TABLES = [
        'users', 'customers', 'connections', 'meters', 'meter_installations',
        'meter_readings', 'meter_reading_corrections', 'tariff_schedules', 'tariff_brackets',
        'bills', 'bill_revisions', 'payments', 'payment_allocations',
        'payment_allocation_adjustments', 'payment_allocation_operations',
        'account_adjustments', 'service_fees', 'service_fee_payments',
        'connection_status_events', 'reconnection_requests', 'reconnection_approvals',
    ];

    private User $admin;

    /** @var list<string> */
    private array $temporaryPaths = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('customer-imports');
        Storage::fake('local');
        Storage::fake('public');
        $this->travelTo(CarbonImmutable::parse('2030-06-15 12:00:00', 'UTC'));
        $this->admin = User::factory()->create([
            'name' => 'Synthetic import administrator',
            'email' => 'synthetic-import-admin@example.test',
            'role' => 'ADMIN',
            'active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->temporaryPaths as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            $this->travelBack();
        } finally {
            parent::tearDown();
        }
    }

    #[DataProvider('formats')]
    public function test_staging_freezes_an_independent_private_source_and_persists_audit_metadata(string $format): void
    {
        $file = $this->source([$this->identity()], $format);
        $originalPath = $file->getPathname();
        $originalBytes = file_get_contents($originalPath);
        $checksum = hash('sha256', $originalBytes);

        $batch = $this->stage($file)->fresh();

        self::assertTrue(Str::isUuid($batch->id));
        self::assertSame($this->admin->id, $batch->created_by);
        self::assertSame($file->getClientOriginalName(), $batch->source_name);
        self::assertSame($format, $batch->source_type);
        self::assertSame($checksum, $batch->source_checksum);
        self::assertSame(CustomerImportPreview::POLICY_VERSION, $batch->policy_version);
        self::assertSame('PREVIEWED', $batch->status);
        self::assertNull($batch->error_code);
        self::assertSame('Customers', $batch->sheet_name);
        self::assertSame(1, $batch->header_row);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $batch->manifest_hash);
        $this->assertSummary($batch, ready: 1);
        self::assertEqualsCanonicalizing(['READY', 'DEFERRED', 'CONFLICT', 'IDENTICAL_RETRY'], CustomerImportPreview::CATEGORIES);

        $disk = Storage::disk('customer-imports');
        self::assertNotSame('', $batch->storage_path);
        self::assertFalse(str_starts_with($batch->storage_path, '/'));
        self::assertStringNotContainsString('..', $batch->storage_path);
        self::assertNotSame($originalPath, $disk->path($batch->storage_path));
        $disk->assertExists($batch->storage_path);
        self::assertSame('private', $disk->getVisibility($batch->storage_path));

        // Simulate expiry/deletion of the temporary upload, without touching any real workbook.
        if (is_file($originalPath)) {
            unlink($originalPath);
        }

        self::assertFileDoesNotExist($originalPath);
        self::assertSame($originalBytes, $disk->get($batch->storage_path));
        self::assertSame($checksum, hash('sha256', $disk->get($batch->storage_path)));
        self::assertSame('SYNTHETIC-001', $batch->rows()->sole()->source_values['CustomerID']);
        self::assertSame([], Storage::disk('local')->allFiles());
        self::assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_xlsx_financial_worksheets_are_staged_in_the_same_batch_as_review_only_rows(): void
    {
        $file = CustomerImportFixture::xlsx([$this->identity('SYNTHETIC-FINANCIAL-CUSTOMER')], null, [
            'Payments_Log' => [
                'headers' => ['CustomerID', 'BillMonth', 'AmountPaid', 'MpesaRef', 'PaymentDate'],
                'rows' => [['00042', '2026-09', '9007199254740993.25', 'SYNTHETIC-REF', '2026-09-30']],
            ],
        ]);

        $batch = $this->stage($file)->fresh();
        $financialRow = $batch->financialRows()->sole();

        self::assertNotNull($batch->financial_manifest_hash);
        self::assertSame(1, $batch->financial_summary['total_rows']);
        self::assertSame('Payments_Log', $financialRow->source_sheet);
        self::assertSame('REVIEW_REQUIRED', $financialRow->review_status);
        self::assertSame('00042', $financialRow->source_values['CustomerID']);
        self::assertSame('9007199254740993.25', $financialRow->normalized_values['AmountPaid']);
        self::assertSame([], $financialRow->issues);
        self::assertSame(0, Bill::query()->count());
        self::assertSame(0, Payment::query()->count());
        self::assertSame(0, AccountAdjustment::query()->count());
        self::assertSame(0, Meter::query()->count());
    }

    public function test_financial_source_corrections_append_audited_revisions_without_overwriting_source_evidence(): void
    {
        $file = CustomerImportFixture::xlsx([$this->identity('SYNTHETIC-EDIT-CUSTOMER')], null, [
            'Payments_Log' => [
                'headers' => ['CustomerID', 'BillMonth', 'AmountPaid', 'MpesaRef', 'PaymentDate'],
                'rows' => [['SYNTHETIC-EDIT-CUSTOMER', '2026-09', '10.00', 'SYNTHETIC-EDIT-REF', '2026-09-30']],
            ],
        ]);
        $batch = $this->stage($file);
        $row = $batch->financialRows()->sole();
        $this->actingAs($this->admin);

        Livewire::test('admin.customers.import-customers-legacy')
            ->call('selectExistingBatch', $batch->id)
            ->set('financialEdits.'.$row->id.'.AmountPaid', '12.50')
            ->set('financialEditReasons.'.$row->id, 'Verified against the synthetic receipt')
            ->call('saveFinancialRevision', $row->id)
            ->assertHasNoErrors()
            ->assertSeeText('Original workbook evidence remains unchanged.');

        $revision = $row->revisions()->sole();
        self::assertSame(1, $revision->revision_number);
        self::assertSame($this->admin->id, $revision->edited_by);
        self::assertSame('12.50', $revision->proposed_values['AmountPaid']);
        self::assertSame('10.00', $row->fresh()->source_values['AmountPaid']);
        self::assertSame('10.00', $row->fresh()->normalized_values['AmountPaid']);
        self::assertMatchesRegularExpression('/\\A[a-f0-9]{64}\\z/', $revision->revision_hash);
    }

    public static function formats(): iterable
    {
        yield 'CSV' => ['csv'];
        yield 'XLSX' => ['xlsx'];
    }

    public function test_source_values_and_types_are_separate_encrypted_arrays_with_canonical_normalized_headers(): void
    {
        $input = $this->identity('SYNTHETIC-ENCRYPTED', [
            'Name' => '  Synthetic encrypted name  ',
            'MeterNo' => 12345,
            'Address' => '0',
            'OpeningReading' => '12.3400',
            'OpeningArrears' => '-20.00',
            'Status' => 'active',
            'DisconnectedNote' => 'Synthetic confidential source note',
        ]);
        $batch = $this->stage($this->source([$input], 'xlsx'));
        $row = $batch->rows()->sole()->fresh();

        self::assertSame($batch->id, $row->batch_id);
        self::assertSame(2, $row->source_row);
        self::assertSame('DEFERRED', $row->category);
        self::assertSame('SYNTHETIC-ENCRYPTED', $row->legacy_customer_id);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $row->fingerprint);
        self::assertIsArray($row->source_values);
        self::assertArrayNotHasKey('values', $row->source_values);
        self::assertArrayNotHasKey('types', $row->source_values);
        self::assertSame('  Synthetic encrypted name  ', $row->source_values['Name']);
        self::assertSame('12345', $row->source_values['MeterNo']);
        self::assertSame('0', $row->source_values['Address']);
        self::assertSame('number', $row->source_types['MeterNo']);
        self::assertSame('text', $row->source_types['CustomerID']);
        self::assertSame('text', $row->source_types['Name']);
        self::assertSame('Synthetic encrypted name', $row->normalized_values['Name']);
        self::assertSame('12345', $row->normalized_values['MeterNo']);
        self::assertSame('0', $row->normalized_values['Address']);
        self::assertSame('12.3400', $row->normalized_values['OpeningReading']);
        self::assertSame('-20.00', $row->normalized_values['OpeningArrears']);
        self::assertSame('ACTIVE', $row->normalized_values['Status']);
        self::assertEqualsCanonicalizing(CustomerSourceReader::HEADERS, array_keys($row->source_values));
        self::assertEqualsCanonicalizing(CustomerSourceReader::HEADERS, array_keys($row->source_types));
        self::assertEqualsCanonicalizing(CustomerSourceReader::HEADERS, array_keys($row->normalized_values));

        foreach (['source_values', 'source_types', 'normalized_values'] as $column) {
            self::assertSame('text', Schema::getColumnType($row->getTable(), $column));
            $ciphertext = DB::table($row->getTable())->where('id', $row->id)->value($column);
            self::assertIsString($ciphertext);
            self::assertNotSame(json_encode($row->{$column}, JSON_THROW_ON_ERROR), $ciphertext);
            self::assertStringNotContainsString('Synthetic encrypted name', $ciphertext);
            self::assertStringNotContainsString('Synthetic confidential source note', $ciphertext);
            self::assertSame($row->{$column}, json_decode(Crypt::decryptString($ciphertext), true, flags: JSON_THROW_ON_ERROR));
        }

        $this->assertIssue($row, 'TEXT_TRIMMED', 'Name', 'warning');
        $this->assertIssue($row, 'NUMERIC_IDENTIFIER_CONVERTED', 'MeterNo', 'warning');
        $this->assertIssue($row, 'UNVERIFIED_OPENING_READING', 'OpeningReading', 'deferred');
        $this->assertIssue($row, 'FINANCIAL_DATA_EXCLUDED', 'OpeningArrears', 'warning');
        $rawIssues = DB::table($row->getTable())->where('id', $row->id)->value('issues');
        self::assertEquals($row->issues, json_decode($rawIssues, true, flags: JSON_THROW_ON_ERROR));
        foreach ($row->issues as $issue) {
            self::assertSame(['code', 'field', 'message', 'severity'], array_keys($issue));
            self::assertContains($issue['severity'], ['error', 'warning', 'deferred']);
        }
    }

    public function test_source_sheet_header_and_physical_row_metadata_survive_a_template_preamble(): void
    {
        $file = $this->source([$this->identity()]);
        file_put_contents($file->getPathname(), "Synthetic template title\n\n".file_get_contents($file->getPathname()));
        $checksum = hash_file('sha256', $file->getPathname());

        $batch = $this->stage($file);

        self::assertSame('Customers', $batch->sheet_name);
        self::assertSame(3, $batch->header_row);
        self::assertSame(4, $batch->rows()->sole()->source_row);
        self::assertSame($checksum, $batch->source_checksum);
        $this->assertSummary($batch, ready: 1);
    }

    public function test_classification_prioritizes_errors_then_ready_or_deferred_source_evidence(): void
    {
        $batch = $this->stage($this->source([
            $this->identity('SYNTHETIC-READY'),
            $this->identity('SYNTHETIC-DEFERRED', [
                'MeterNo' => 'SYNTHETIC-METER', 'OpeningReading' => '0', 'OpeningArrears' => '-2.50',
            ]),
            $this->identity('SYNTHETIC-CONFLICT', ['Status' => 'unknown']),
        ]));
        $rows = $batch->rows()->orderBy('source_row')->get();

        self::assertSame('PREVIEWED', $batch->status);
        self::assertSame(['READY', 'DEFERRED', 'CONFLICT'], $rows->pluck('category')->all());
        self::assertSame([2, 3, 4], $rows->pluck('source_row')->all());
        $this->assertSummary($batch, ready: 1, deferred: 1, conflict: 1);
        $this->assertIssue($rows[1], 'UNVERIFIED_OPENING_READING', 'OpeningReading', 'deferred');
        $this->assertIssue($rows[2], 'INVALID_STATUS', 'Status', 'error');
    }

    #[DataProvider('normalizerErrors')]
    public function test_any_normalizer_error_becomes_a_conflict(array $overrides, string $format, string $code, string $field): void
    {
        $batch = $this->stage($this->source([$this->identity('SYNTHETIC-INVALID', $overrides)], $format));
        $row = $batch->rows()->sole();

        self::assertSame('CONFLICT', $row->category);
        $this->assertIssue($row, $code, $field, 'error');
        $this->assertSummary($batch, conflict: 1);
        if ($field === 'CustomerID' && ($overrides['CustomerID'] ?? null) === '') {
            self::assertNull($row->legacy_customer_id);
        }
    }

    public static function normalizerErrors(): iterable
    {
        yield 'required name' => [['Name' => ''], 'csv', 'REQUIRED', 'Name'];
        yield 'required identifier' => [['CustomerID' => ''], 'csv', 'REQUIRED', 'CustomerID'];
        yield 'exact text whitespace' => [['CustomerID' => ' SYNTHETIC-INVALID'], 'csv', 'IDENTIFIER_WHITESPACE', 'CustomerID'];
        yield 'ambiguous date' => [['ConnectionDate' => '01/02/2020'], 'csv', 'INVALID_DATE', 'ConnectionDate'];
        yield 'unrounded reading' => [['OpeningReading' => '1.23456'], 'csv', 'DECIMAL_PRECISION', 'OpeningReading'];
        yield 'numeric phone' => [['Phone' => 1234567890], 'xlsx', 'NUMERIC_PHONE', 'Phone'];
        yield 'formula' => [['Name' => '=1+1'], 'csv', 'FORMULA_NOT_ALLOWED', 'Name'];
    }

    #[DataProvider('formats')]
    public function test_header_only_sources_are_failed_empty_source_audits(string $format): void
    {
        $file = $this->source([], $format);
        $checksum = hash_file('sha256', $file->getPathname());

        $batch = $this->stage($file)->fresh();

        self::assertTrue(Str::isUuid($batch->id));
        self::assertSame('FAILED', $batch->status);
        self::assertSame('EMPTY_SOURCE', $batch->error_code);
        self::assertSame($this->admin->id, $batch->created_by);
        self::assertSame(CustomerImportPreview::POLICY_VERSION, $batch->policy_version);
        self::assertSame($checksum, $batch->source_checksum);
        self::assertSame('Customers', $batch->sheet_name);
        self::assertSame(1, $batch->header_row);
        self::assertSame(0, $batch->rows()->count());
        $this->assertSummary($batch);
        Storage::disk('customer-imports')->assertExists($batch->storage_path);
    }

    #[DataProvider('formats')]
    public function test_fatal_parser_errors_return_sanitized_failed_audits_without_partial_rows(string $format): void
    {
        $file = $this->source([$this->identity()], $format);
        $marker = 'SYNTHETIC-PARSER-DETAIL-DO-NOT-EXPOSE';
        if ($format === 'csv') {
            // The parser has seen a valid row before encountering the fatal, unfinished record.
            file_put_contents($file->getPathname(), '"'.$marker."\n", FILE_APPEND);
        } else {
            file_put_contents($file->getPathname(), $marker.' is deliberately not a ZIP archive');
        }
        $checksum = hash_file('sha256', $file->getPathname());

        $batch = $this->stage($file)->fresh();

        self::assertSame('FAILED', $batch->status);
        self::assertMatchesRegularExpression('/\A[A-Z][A-Z0-9_]*\z/', $batch->error_code);
        self::assertSame($this->admin->id, $batch->created_by);
        self::assertSame(CustomerImportPreview::POLICY_VERSION, $batch->policy_version);
        self::assertSame($checksum, $batch->source_checksum);
        self::assertSame(0, $batch->rows()->count());
        self::assertSame(1, CustomerImportBatch::query()->count());
        self::assertSame(0, DB::table($this->rowTable())->count());
        $this->assertSummary($batch);
        self::assertStringNotContainsString($marker, json_encode($batch->getAttributes(), JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($file->getPathname(), json_encode($batch->getAttributes(), JSON_THROW_ON_ERROR));
        Storage::disk('customer-imports')->assertExists($batch->storage_path);
        self::assertSame($checksum, hash('sha256', Storage::disk('customer-imports')->get($batch->storage_path)));
    }

    #[DataProvider('unsupportedExtensions')]
    public function test_invalid_extensions_are_validation_errors_before_any_audit_or_private_file(string $filename): void
    {
        $file = $this->source([$this->identity()], filename: $filename);
        $this->assertUploadRejected(fn () => $this->stage($file));
        $this->assertNoAuditOrPrivateFiles();
    }

    public static function unsupportedExtensions(): iterable
    {
        yield ['synthetic-customers.txt'];
        yield ['synthetic-customers.xls'];
        yield ['synthetic-customers.xlsm'];
        yield ['synthetic-customers.csv.exe'];
    }

    public function test_oversized_files_use_the_configured_ceiling_before_audit_or_private_storage(): void
    {
        config(['customer-imports.max_file_kb' => 1]);
        $file = $this->source([$this->identity('SYNTHETIC-LARGE', ['Address' => str_repeat('X', 1800)])]);
        self::assertGreaterThan(1024, filesize($file->getPathname()));

        $this->assertUploadRejected(fn () => $this->stage($file));
        $this->assertNoAuditOrPrivateFiles();
    }

    public function test_zero_byte_uploads_are_size_validation_errors_before_audit_or_storage(): void
    {
        $file = $this->source([]);
        file_put_contents($file->getPathname(), '');
        clearstatcache(true, $file->getPathname());

        $this->assertUploadRejected(fn () => $this->stage($file));
        $this->assertNoAuditOrPrivateFiles();
    }

    public function test_rollback_refuses_to_drop_retained_preview_evidence(): void
    {
        $batch = $this->stage($this->source([$this->identity()]));
        $migration = require database_path('migrations/2026_10_19_000000_create_customer_import_previews.php');
        try {
            $migration->down();
            self::fail('Audit evidence must not be silently dropped by rollback.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('audit evidence exists', $exception->getMessage());
        }
        self::assertTrue(Schema::hasTable($batch->getTable()));
        self::assertSame(1, CustomerImportBatch::query()->count());
        self::assertSame(1, $batch->rows()->count());
        Storage::disk('customer-imports')->assertExists($batch->storage_path);
    }

    public function test_legacy_id_lookup_has_an_index_on_the_audit_row_table(): void
    {
        $indexes = Schema::getIndexes($this->rowTable());

        self::assertNotEmpty(array_filter($indexes, static fn (array $index): bool => in_array('legacy_customer_id', $index['columns'], true)));
    }

    public function test_identical_retries_create_new_audits_across_renames_reordering_and_source_formats(): void
    {
        $rows = [
            $this->identity('SYNTHETIC-RETRY-A'),
            $this->identity('SYNTHETIC-RETRY-B', ['MeterNo' => 'SYNTHETIC-RETRY-METER', 'OpeningReading' => '1.2']),
        ];
        $first = $this->stage($this->source($rows, filename: 'synthetic-original.csv'));
        $firstAttributes = $first->fresh()->getAttributes();
        $firstRows = $first->rows()->orderBy('source_row')->get();
        $firstRowAttributes = $firstRows->map(fn (Model $row): array => $row->getAttributes())->all();
        self::assertSame(['READY', 'DEFERRED'], $firstRows->pluck('category')->all());

        $secondFile = $this->source(array_reverse($rows), headers: array_reverse(CustomerSourceReader::HEADERS), filename: 'synthetic-renamed.csv');
        $second = $this->stage($secondFile);
        $third = $this->stage($this->source($rows, 'xlsx'));

        self::assertSame(3, CustomerImportBatch::query()->count());
        foreach ([$second, $third] as $retry) {
            self::assertNotSame($first->id, $retry->id);
            self::assertNotSame($first->storage_path, $retry->storage_path);
            self::assertSame('PREVIEWED', $retry->status);
            $this->assertSummary($retry, identicalRetry: 2);
            $retryRows = $retry->rows()->get()->keyBy('legacy_customer_id');
            foreach ($firstRows as $original) {
                $saved = $retryRows[$original->legacy_customer_id];
                self::assertSame('IDENTICAL_RETRY', $saved->category);
                self::assertSame($original->fingerprint, $saved->fingerprint);
                self::assertEquals($original->normalized_values, $saved->normalized_values);
            }
        }
        self::assertNotSame($first->source_checksum, $second->source_checksum);
        self::assertSame($firstAttributes, $first->fresh()->getAttributes());
        self::assertSame($firstRowAttributes, $first->rows()->orderBy('source_row')->get()->map(fn (Model $row): array => $row->getAttributes())->all());
        self::assertSame([2, 3], $second->rows()->orderBy('source_row')->pluck('source_row')->all());
        self::assertSame('SYNTHETIC-RETRY-B', $second->rows()->orderBy('source_row')->first()->legacy_customer_id);
        self::assertCount(3, Storage::disk('customer-imports')->allFiles());
    }

    public function test_retry_fingerprints_use_normalized_payload_not_raw_text_types_or_diagnostics(): void
    {
        $first = $this->stage($this->source([$this->identity('SYNTHETIC-CANONICAL', [
            'Name' => '  Synthetic canonical name  ', 'MeterNo' => 12345,
            'OpeningReading' => '001.2', 'OpeningArrears' => '-002.5', 'Status' => 'active',
        ])], 'xlsx'));
        $second = $this->stage($this->source([$this->identity('SYNTHETIC-CANONICAL', [
            'Name' => 'Synthetic canonical name', 'MeterNo' => '12345',
            'OpeningReading' => '1.2000', 'OpeningArrears' => '-2.50', 'Status' => 'ACTIVE',
        ])]));
        $original = $first->rows()->sole();
        $retry = $second->rows()->sole();

        self::assertNotSame($original->source_values, $retry->source_values);
        self::assertNotSame($original->source_types, $retry->source_types);
        self::assertNotSame($original->issues, $retry->issues);
        self::assertEquals($original->normalized_values, $retry->normalized_values);
        self::assertSame($original->fingerprint, $retry->fingerprint);
        self::assertSame('IDENTICAL_RETRY', $retry->category);
        $this->assertSummary($second, identicalRetry: 1);
    }

    public function test_changed_payload_for_a_previously_accepted_legacy_id_conflicts_without_poisoning_a_later_identical_retry(): void
    {
        $input = $this->identity('SYNTHETIC-CHANGED');
        $first = $this->stage($this->source([$input]));
        $original = $first->rows()->sole();
        $originalAttributes = $original->getAttributes();
        $changed = $this->stage($this->source([array_replace($input, ['Name' => 'Synthetic changed name'])]));
        $changedRow = $changed->rows()->sole();

        self::assertSame('CONFLICT', $changedRow->category);
        self::assertNotSame($original->fingerprint, $changedRow->fingerprint);
        self::assertSame('Synthetic changed name', $changedRow->normalized_values['Name']);
        $this->assertIssue($changedRow, 'PRIOR_PREVIEW_CHANGED', 'CustomerID', 'error');
        $this->assertSummary($changed, conflict: 1);
        self::assertSame($originalAttributes, $original->fresh()->getAttributes());

        $retry = $this->stage($this->source([$input]));
        self::assertSame('IDENTICAL_RETRY', $retry->rows()->sole()->category);
        self::assertSame($original->fingerprint, $retry->rows()->sole()->fingerprint);
        $this->assertSummary($retry, identicalRetry: 1);
    }

    public function test_invalid_prior_conflicts_do_not_turn_corrected_input_into_a_retry_or_changed_payload_conflict(): void
    {
        $bad = $this->stage($this->source([$this->identity('SYNTHETIC-CORRECTED', ['OpeningReading' => '1.23456'])]));
        $badRow = $bad->rows()->sole();
        self::assertSame('CONFLICT', $badRow->category);
        $this->assertIssue($badRow, 'DECIMAL_PRECISION', 'OpeningReading', 'error');

        $corrected = $this->stage($this->source([$this->identity('SYNTHETIC-CORRECTED')]));
        $row = $corrected->rows()->sole();

        self::assertSame('READY', $row->category);
        self::assertNotContains('PRIOR_PREVIEW_CHANGED', array_column($row->issues, 'code'));
        $this->assertSummary($corrected, ready: 1);
    }

    public function test_prior_policy_versions_do_not_supply_current_policy_retry_or_conflict_decisions(): void
    {
        $input = $this->identity('SYNTHETIC-POLICY');
        $old = $this->stage($this->source([$input]));
        // Synthetic history representing evidence produced under another policy implementation.
        $old->forceFill(['policy_version' => CustomerImportPreview::POLICY_VERSION.'-synthetic-older'])->save();
        $old->rows()->sole()->forceFill(['fingerprint' => hash('sha256', 'synthetic-older-policy-payload')])->save();

        $current = $this->stage($this->source([$input]));

        self::assertSame(CustomerImportPreview::POLICY_VERSION, $current->policy_version);
        self::assertSame('READY', $current->rows()->sole()->category);
        $this->assertSummary($current, ready: 1);
    }

    public function test_existing_legacy_customer_ids_are_conflicts_not_adoption_or_updates(): void
    {
        $customer = $this->customer([
            'legacy_customer_id' => 'SYNTHETIC-EXISTING', 'name' => 'Synthetic existing name', 'status' => 'INACTIVE',
        ]);
        $before = $customer->fresh()->getAttributes();
        $batch = $this->stage($this->source([$this->identity('SYNTHETIC-EXISTING', ['Name' => 'Synthetic incoming name'])]));
        $row = $batch->rows()->sole();

        self::assertSame('CONFLICT', $row->category);
        $this->assertIssue($row, 'EXISTING_CUSTOMER_ID', 'CustomerID', 'error');
        self::assertSame($before, $customer->fresh()->getAttributes());
        self::assertSame(1, Customer::query()->count());
    }

    public function test_case_insensitive_exact_name_and_same_phone_with_another_legacy_id_is_a_possible_match(): void
    {
        $customer = $this->customer([
            'name' => 'SYNTHETIC POSSIBLE MATCH', 'phone' => '0001234567', 'legacy_customer_id' => 'SYNTHETIC-OTHER-ID',
        ]);
        $before = $customer->fresh()->getAttributes();
        $batch = $this->stage($this->source([$this->identity('SYNTHETIC-INCOMING-ID', [
            'Name' => 'synthetic possible match', 'Phone' => '0001234567',
        ])]));

        self::assertSame('CONFLICT', $batch->rows()->sole()->category);
        $this->assertIssue($batch->rows()->sole(), 'POSSIBLE_CUSTOMER_MATCH', null, 'error');
        self::assertSame($before, $customer->fresh()->getAttributes());
        self::assertSame(1, Customer::query()->count());
    }

    public function test_name_phone_matching_hydrates_one_distinct_pair_not_every_matching_customer(): void
    {
        $customers = [];
        foreach (range(1, 500) as $number) {
            $customers[] = [
                'customer_number' => 'SYNTHETIC-PAIR-'.$number,
                'name' => 'Synthetic shared pair', 'phone' => '0001234567', 'status' => 'ACTIVE',
            ];
        }
        DB::table('customers')->insert($customers);
        $hydrated = 0;
        $armed = true;
        Customer::retrieved(static function (Customer $customer) use (&$hydrated, &$armed): void {
            if ($armed) {
                $hydrated++;
            }
        });
        try {
            $batch = $this->stage($this->source([$this->identity('SYNTHETIC-PAIR-INCOMING', [
                'Name' => 'synthetic shared pair', 'Phone' => '0001234567',
            ])]));
        } finally {
            $armed = false;
        }
        self::assertSame(1, $hydrated);
        self::assertSame(500, Customer::query()->count());
        self::assertSame('CONFLICT', $batch->rows()->sole()->category);
        $this->assertIssue($batch->rows()->sole(), 'POSSIBLE_CUSTOMER_MATCH', null, 'error');
    }

    public function test_phone_alone_name_alone_and_operational_customer_numbers_do_not_merge_identity(): void
    {
        $this->customer(['name' => 'Synthetic different name', 'phone' => '0001234567']);
        $this->customer(['name' => 'Synthetic same name', 'phone' => '0007654321']);
        $this->customer(['customer_number' => 'SYNTHETIC-NUMBER', 'name' => 'Synthetic number owner', 'phone' => null]);
        $before = $this->domainSnapshot();

        $batch = $this->stage($this->source([
            $this->identity('SYNTHETIC-PHONE-ONLY', ['Name' => 'Synthetic incoming name', 'Phone' => '0001234567']),
            $this->identity('SYNTHETIC-NAME-ONLY', ['Name' => 'Synthetic same name', 'Phone' => '0001111111']),
            $this->identity('SYNTHETIC-NUMBER', ['Name' => 'Synthetic incoming number', 'Phone' => '0002222222']),
        ]));

        self::assertSame(['READY', 'READY', 'READY'], $batch->rows()->orderBy('source_row')->pluck('category')->all());
        $this->assertSummary($batch, ready: 3);
        self::assertSame($before, $this->domainSnapshot());
    }

    #[DataProvider('meterStatuses')]
    public function test_any_existing_meter_is_a_conflict_regardless_of_operational_status(string $status): void
    {
        $meter = Meter::query()->create(['meter_number' => 'SYNTHETIC-EXISTING-METER', 'status' => $status]);
        $before = $meter->fresh()->getAttributes();
        $batch = $this->stage($this->source([$this->identity('SYNTHETIC-METER-OWNER', ['MeterNo' => $meter->meter_number])]));

        self::assertSame('CONFLICT', $batch->rows()->sole()->category);
        $this->assertIssue($batch->rows()->sole(), 'EXISTING_METER', 'MeterNo', 'error');
        self::assertSame($before, $meter->fresh()->getAttributes());
        self::assertSame(0, MeterInstallation::query()->count());
    }

    public static function meterStatuses(): iterable
    {
        foreach (['AVAILABLE', 'INSTALLED', 'RETIRED', 'FAULTY', 'LOST'] as $status) {
            yield $status => [$status];
        }
    }

    #[DataProvider('currentDatabaseClashes')]
    public function test_current_database_clashes_are_rechecked_before_accepting_a_prior_identical_retry(string $kind, string $code, ?string $field): void
    {
        $input = $this->identity('SYNTHETIC-STALE-RETRY', ['Name' => 'Synthetic stale retry', 'Phone' => '0001234567']);
        if ($kind === 'meter') {
            $input['MeterNo'] = 'SYNTHETIC-LATE-METER';
        }
        $first = $this->stage($this->source([$input]));
        self::assertContains($first->rows()->sole()->category, ['READY', 'DEFERRED']);

        if ($kind === 'meter') {
            Meter::query()->create(['meter_number' => $input['MeterNo'], 'status' => 'AVAILABLE']);
        } else {
            $this->customer([
                'legacy_customer_id' => $kind === 'legacy' ? $input['CustomerID'] : 'SYNTHETIC-LATE-OTHER-ID',
                'name' => $kind === 'legacy' ? 'Synthetic other existing name' : strtoupper($input['Name']),
                'phone' => $input['Phone'],
            ]);
        }
        $before = $this->domainSnapshot();

        $retry = $this->stage($this->source([$input]));
        $row = $retry->rows()->sole();

        self::assertSame('CONFLICT', $row->category);
        $this->assertIssue($row, $code, $field, 'error');
        $this->assertSummary($retry, conflict: 1);
        self::assertSame($before, $this->domainSnapshot());
    }

    public static function currentDatabaseClashes(): iterable
    {
        yield 'new legacy collision' => ['legacy', 'EXISTING_CUSTOMER_ID', 'CustomerID'];
        yield 'new possible customer match' => ['possible', 'POSSIBLE_CUSTOMER_MATCH', null];
        yield 'new meter collision' => ['meter', 'EXISTING_METER', 'MeterNo'];
    }

    #[DataProvider('sourceDuplicateFields')]
    public function test_source_duplicates_mark_every_member_including_numeric_and_text_equivalents(string $field, string $code): void
    {
        $inputs = [];
        foreach ([12345, '12345', '12345'] as $index => $value) {
            $inputs[] = $this->identity('SYNTHETIC-DUPLICATE-'.$index, [$field => $value]);
        }
        $inputs[] = $this->identity('SYNTHETIC-UNRELATED');
        $batch = $this->stage($this->source($inputs, 'xlsx'));
        $rows = $batch->rows()->orderBy('source_row')->get();

        foreach ([0, 1, 2] as $index) {
            self::assertSame('CONFLICT', $rows[$index]->category);
            self::assertSame('12345', $rows[$index]->normalized_values[$field]);
            $this->assertIssue($rows[$index], $code, $field, 'error');
        }
        self::assertSame('number', $rows[0]->source_types[$field]);
        self::assertSame('text', $rows[1]->source_types[$field]);
        self::assertSame('READY', $rows[3]->category);
        $this->assertSummary($batch, ready: 1, conflict: 3);
    }

    public static function sourceDuplicateFields(): iterable
    {
        yield 'customer IDs' => ['CustomerID', 'DUPLICATE_CUSTOMER_ID'];
        yield 'meters' => ['MeterNo', 'DUPLICATE_METER'];
    }

    public function test_duplicate_diagnostics_accumulate_and_take_precedence_over_prior_retry_history(): void
    {
        $input = $this->identity('SYNTHETIC-DUPLICATE-RETRY', ['MeterNo' => 'SYNTHETIC-DUPLICATE-METER']);
        $this->stage($this->source([$input]));

        $batch = $this->stage($this->source([$input, $input]));

        foreach ($batch->rows()->get() as $row) {
            self::assertSame('CONFLICT', $row->category);
            $this->assertIssue($row, 'DUPLICATE_CUSTOMER_ID', 'CustomerID', 'error');
            $this->assertIssue($row, 'DUPLICATE_METER', 'MeterNo', 'error');
        }
        $this->assertSummary($batch, conflict: 2);
    }

    public function test_shared_source_phones_and_text_leading_zero_identifiers_are_not_duplicates(): void
    {
        $batch = $this->stage($this->source([
            $this->identity('7', ['Name' => 'Synthetic numeric identity', 'CustomerID' => 7, 'Phone' => '0001234567']),
            $this->identity('0007', ['Name' => 'Synthetic text identity', 'Phone' => '0001234567']),
            $this->identity('SYNTHETIC-PHONE-SHARED', ['Phone' => '0001234567']),
        ], 'xlsx'));
        $rows = $batch->rows()->orderBy('source_row')->get();

        self::assertSame(['7', '0007', 'SYNTHETIC-PHONE-SHARED'], $rows->pluck('legacy_customer_id')->all());
        self::assertSame(['READY', 'READY', 'READY'], $rows->pluck('category')->all());
        foreach ($rows as $row) {
            self::assertNotContains('DUPLICATE_CUSTOMER_ID', array_column($row->issues, 'code'));
            self::assertNotContains('DUPLICATE_METER', array_column($row->issues, 'code'));
        }
        $this->assertSummary($batch, ready: 3);
    }

    #[DataProvider('unauthorizedActors')]
    public function test_only_a_fresh_active_administrator_can_stage_before_any_audit_or_file(string $role, bool $active): void
    {
        $actor = User::factory()->create(['role' => $role, 'active' => $active]);
        // A forged in-memory object must not grant privileges absent from the stored account.
        $actor->role = 'ADMIN';
        $actor->active = true;

        $this->assertForbidden(fn () => $this->stage($this->source([$this->identity()]), $actor));
        $this->assertNoAuditOrPrivateFiles();
    }

    public static function unauthorizedActors(): iterable
    {
        yield 'active meter agent' => ['METER_AGENT', true];
        yield 'inactive administrator' => ['ADMIN', false];
        yield 'inactive meter agent' => ['METER_AGENT', false];
    }

    public function test_a_deleted_actor_cannot_stage_using_a_stale_administrator_object(): void
    {
        $actor = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
        $actor->delete();

        $this->assertForbidden(fn () => $this->stage($this->source([$this->identity()]), $actor));
        $this->assertNoAuditOrPrivateFiles();
    }

    public function test_the_stored_actor_is_authoritative_even_when_the_caller_object_has_stale_restrictions(): void
    {
        $this->admin->role = 'METER_AGENT';
        $this->admin->active = false;

        $batch = $this->stage($this->source([$this->identity()]));

        self::assertSame($this->admin->id, $batch->created_by);
        $this->assertSummary($batch, ready: 1);
        self::assertSame('ADMIN', $this->admin->fresh()->role);
        self::assertTrue($this->admin->fresh()->active);
    }

    #[DataProvider('authorizationRevocations')]
    public function test_authorization_is_rechecked_if_revoked_after_the_initial_fresh_actor_read(array $revocation): void
    {
        $file = $this->source([$this->identity()]);
        $baseLevel = DB::connection()->transactionLevel();
        $armed = true;
        $revoked = false;
        DB::listen(function (QueryExecuted $query) use (&$armed, &$revoked, $baseLevel, $revocation): void {
            if ($armed && ! $revoked && $this->readsTable($query->sql, 'users')
                && $query->connection->transactionLevel() === $baseLevel) {
                // QueryExecuted fires after fetching the initial ADMIN result, before its caller continues.
                $revoked = true;
                User::query()->whereKey($this->admin->id)->update($revocation);
            }
        });

        try {
            $this->assertForbidden(fn () => $this->stage($file));
        } finally {
            $armed = false;
        }

        self::assertTrue($revoked, 'The initial fresh actor check must precede the audit transaction.');
        self::assertSame($baseLevel, DB::connection()->transactionLevel());
        self::assertSame(0, CustomerImportBatch::query()->count());
        self::assertSame(0, DB::table($this->rowTable())->count());
        foreach ($revocation as $field => $value) {
            self::assertSame($value, $this->admin->fresh()->{$field});
        }
    }

    public static function authorizationRevocations(): iterable
    {
        yield 'role revoked' => [['role' => 'METER_AGENT']];
        yield 'deactivated' => [['active' => false]];
    }

    public function test_final_actor_share_lock_and_all_audit_inserts_are_inside_the_same_short_transaction(): void
    {
        $file = $this->source([$this->identity()]);
        $baseLevel = DB::connection()->transactionLevel();
        [$batch, $queries] = $this->captureQueries(fn () => $this->stage($file));
        $batchTable = $batch->getTable();
        $rowTable = $this->rowTable();
        $firstWrite = null;
        $shareLocks = [];

        foreach ($queries as $index => $query) {
            if ($this->readsTable($query['sql'], 'users') && str_contains(strtolower($query['sql']), 'for share')) {
                $shareLocks[$index] = $query;
            }
            if ($this->isMutation($query['sql']) && ($this->touchesTable($query['sql'], $batchTable) || $this->touchesTable($query['sql'], $rowTable))) {
                $firstWrite ??= $index;
                self::assertGreaterThan($baseLevel, $query['level']);
            }
        }

        self::assertNotNull($firstWrite);
        self::assertNotEmpty($shareLocks, 'The fresh final administrator check must hold FOR SHARE during audit persistence.');
        $lastShare = array_key_last($shareLocks);
        self::assertLessThan($firstWrite, $lastShare);
        self::assertGreaterThan($baseLevel, $shareLocks[$lastShare]['level']);
        self::assertSame($baseLevel, DB::connection()->transactionLevel());
        $this->assertOnlyAuditMutations($queries);
    }

    public function test_previewing_positive_and_negative_arrears_never_writes_operational_or_financial_records(): void
    {
        $this->seedFinancialHistory();
        $before = $this->domainSnapshot();
        self::assertNotEmpty($before['payment_allocations']);
        self::assertNotEmpty($before['account_adjustments']);
        $file = $this->source([
            $this->identity('SYNTHETIC-POSITIVE', [
                'MeterNo' => 'SYNTHETIC-UNVERIFIED-POSITIVE', 'ConnectionDate' => '2020-01-01',
                'OpeningReading' => '41.4256', 'OpeningArrears' => '250.00', 'Status' => 'ACTIVE',
                'DisconnectedDate' => '2021-01-01', 'ReconnectedDate' => '2022-01-01',
            ]),
            $this->identity('SYNTHETIC-NEGATIVE', [
                'MeterNo' => 'SYNTHETIC-UNVERIFIED-NEGATIVE', 'OpeningReading' => '0',
                'OpeningArrears' => '-20.00', 'Status' => 'DISCONNECTED',
            ]),
        ]);

        [$batch, $queries] = $this->captureQueries(fn () => $this->stage($file));

        $this->assertSummary($batch, deferred: 2);
        foreach ($batch->rows()->get() as $row) {
            $this->assertIssue($row, 'FINANCIAL_DATA_EXCLUDED', 'OpeningArrears', 'warning');
            $this->assertIssue($row, 'UNVERIFIED_OPENING_READING', 'OpeningReading', 'deferred');
            self::assertEqualsCanonicalizing(CustomerSourceReader::HEADERS, array_keys($row->normalized_values));
        }
        self::assertSame($before, $this->domainSnapshot());
        $this->assertOnlyAuditMutations($queries);
    }

    public function test_database_failure_rolls_back_the_entire_new_audit_and_removes_its_unaudited_file(): void
    {
        $this->seedFinancialHistory();
        $existing = $this->stage($this->source([$this->identity('SYNTHETIC-PRIOR-AUDIT')]));
        $beforeBatch = $existing->fresh()->getAttributes();
        $beforeRows = DB::table($this->rowTable())->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
        $beforeFiles = Storage::disk('customer-imports')->allFiles();
        $beforeDomain = $this->domainSnapshot();
        $baseLevel = DB::connection()->transactionLevel();
        $rowTable = $this->rowTable();
        $armed = true;
        $injected = false;
        DB::listen(function (QueryExecuted $query) use (&$armed, &$injected, $rowTable): void {
            if ($armed && ! $injected && preg_match('/\A\s*insert\s+into\b/i', $query->sql) === 1
                && $this->touchesTable($query->sql, $rowTable)) {
                // Throw after a real row insert so both its batch and any partial rows must roll back.
                $injected = true;
                throw new QueryException($query->connectionName, $query->sql, $query->bindings, new RuntimeException('Synthetic audit persistence failure'));
            }
        });

        try {
            $file = $this->source([$this->identity('SYNTHETIC-ROLLBACK-A'), $this->identity('SYNTHETIC-ROLLBACK-B')]);
            try {
                $this->stage($file);
                self::fail('An audit database failure must not be reported as a successful preview.');
            } catch (QueryException) {
                self::assertTrue($injected);
            }
        } finally {
            $armed = false;
        }

        self::assertTrue($injected);
        self::assertSame($baseLevel, DB::connection()->transactionLevel());
        self::assertSame(1, CustomerImportBatch::query()->count());
        self::assertSame($beforeBatch, $existing->fresh()->getAttributes());
        self::assertSame($beforeRows, DB::table($rowTable)->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all());
        self::assertEqualsCanonicalizing($beforeFiles, Storage::disk('customer-imports')->allFiles());
        self::assertSame($beforeDomain, $this->domainSnapshot());
    }

    public function test_customer_meter_and_prior_preview_lookups_remain_bounded_between_ten_and_five_hundred_rows(): void
    {
        config(['customer-imports.max_rows' => 1000]);
        $inputs = [];
        foreach (range(1, 500) as $number) {
            $inputs[] = $this->identity('SYNTHETIC-SCALE-'.$number, ['MeterNo' => 'SYNTHETIC-SCALE-METER-'.$number]);
        }
        $this->stage($this->source($inputs));
        $tables = ['users', 'customers', 'meters', (new CustomerImportBatch)->getTable(), $this->rowTable()];
        $counts = [];

        foreach ([10, 500] as $size) {
            $file = $this->source(array_slice($inputs, 0, $size));
            [$batch, $queries] = $this->captureQueries(fn () => $this->stage($file));
            $relevant = array_values(array_filter($queries, function (array $query) use ($tables): bool {
                foreach ($tables as $table) {
                    if ($this->readsTable($query['sql'], $table)) {
                        return true;
                    }
                }

                return false;
            }));
            $counts[$size] = count($relevant);
            $this->assertSummary($batch, identicalRetry: $size);
            self::assertSame($size, $batch->rows()->where('category', 'IDENTICAL_RETRY')->count());
            foreach (['customers', 'meters', $this->rowTable()] as $table) {
                self::assertNotEmpty(array_filter($relevant, fn (array $query): bool => $this->readsTable($query['sql'], $table)), 'Expected a batched lookup of '.$table.'.');
            }
        }

        self::assertLessThanOrEqual(24, $counts[500], 'Relevant lookup queries must be bounded, not one query per source row.');
        self::assertLessThanOrEqual($counts[10] + 8, $counts[500], 'Growing 10 rows to 500 must not introduce N+1 customer, meter, or retry-history reads.');
    }

    private function identity(string $id = 'SYNTHETIC-001', array $overrides = []): array
    {
        return array_replace(['CustomerID' => $id, 'Name' => 'Synthetic customer '.$id, 'Phone' => '0000000000'], $overrides);
    }

    private function source(array $rows, string $format = 'csv', ?array $headers = null, ?string $filename = null): UploadedFile
    {
        $file = match ($format) {
            'csv' => CustomerImportFixture::csv($rows, $headers),
            'xlsx' => CustomerImportFixture::xlsx($rows, $headers),
        };
        $this->temporaryPaths[] = $file->getPathname();

        return $filename === null ? $file : new UploadedFile($file->getPathname(), $filename, $file->getClientMimeType(), null, true);
    }

    private function stage(UploadedFile $file, ?User $actor = null): CustomerImportBatch
    {
        return app(CustomerImportPreview::class)->stage($file, $actor ?? $this->admin);
    }

    private function customer(array $overrides = []): Customer
    {
        return Customer::query()->create(array_replace([
            'customer_number' => 'SYN-'.Str::upper(Str::random(12)),
            'name' => 'Synthetic existing customer', 'phone' => null,
            'legacy_customer_id' => null, 'status' => 'ACTIVE',
        ], $overrides));
    }

    private function rowTable(): string
    {
        return (new CustomerImportBatch)->rows()->getRelated()->getTable();
    }

    private function assertSummary(CustomerImportBatch $batch, int $ready = 0, int $deferred = 0, int $conflict = 0, int $identicalRetry = 0): void
    {
        self::assertEquals([
            'total' => $ready + $deferred + $conflict + $identicalRetry,
            'ready' => $ready, 'deferred' => $deferred, 'conflict' => $conflict, 'identical_retry' => $identicalRetry,
        ], $batch->fresh()->summary);
    }

    private function assertIssue(Model $row, string $code, ?string $field, string $severity): void
    {
        self::assertNotEmpty(array_filter($row->issues, static fn (array $issue): bool => $issue['code'] === $code
            && ($field === null || $issue['field'] === $field) && $issue['severity'] === $severity), 'Expected '.$code.' for '.($field ?? 'the source row').'.');
    }

    private function assertUploadRejected(Closure $action): void
    {
        try {
            $action();
            self::fail('The invalid upload must be rejected before audit persistence.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('upload', $exception->errors());
        }
    }

    private function assertForbidden(Closure $action): void
    {
        try {
            $action();
            self::fail('An unauthorized actor must not stage a preview.');
        } catch (AuthorizationException $exception) {
            self::assertSame(403, $exception->status() ?? 403);
        } catch (HttpExceptionInterface $exception) {
            self::assertSame(403, $exception->getStatusCode());
        }
    }

    private function assertNoAuditOrPrivateFiles(): void
    {
        self::assertSame(0, CustomerImportBatch::query()->count());
        self::assertSame(0, DB::table($this->rowTable())->count());
        self::assertSame([], Storage::disk('customer-imports')->allFiles());
    }

    private function domainSnapshot(): array
    {
        $snapshot = [];
        foreach (self::DOMAIN_TABLES as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
        }

        return $snapshot;
    }

    /** @return array{mixed, list<array{sql: string, level: int}>} */
    private function captureQueries(Closure $action): array
    {
        $queries = [];
        $armed = true;
        DB::listen(function (QueryExecuted $query) use (&$queries, &$armed): void {
            if ($armed) {
                $queries[] = ['sql' => $query->sql, 'level' => $query->connection->transactionLevel()];
            }
        });

        try {
            $result = $action();
        } finally {
            $armed = false;
        }

        return [$result, $queries];
    }

    private function readsTable(string $sql, string $table): bool
    {
        return preg_match('/\A\s*(?:select|with)\b/i', $sql) === 1 && $this->touchesTable($sql, $table);
    }

    private function touchesTable(string $sql, string $table): bool
    {
        $sql = str_replace(['"', '`'], '', strtolower($sql));

        return preg_match('/\b(?:from|join|into|update|truncate(?:\s+table)?)\s+(?:[a-z_][a-z0-9_]*\.)?'.preg_quote($table, '/').'\b/', $sql) === 1;
    }

    private function isMutation(string $sql): bool
    {
        return preg_match('/\b(?:insert\s+into|update|delete\s+from|truncate(?:\s+table)?)\s+/i', $sql) === 1;
    }

    private function assertOnlyAuditMutations(array $queries): void
    {
        $auditTables = [(new CustomerImportBatch)->getTable(), $this->rowTable()];
        foreach ($queries as $query) {
            if (! $this->isMutation($query['sql'])) {
                continue;
            }
            self::assertTrue($this->touchesTable($query['sql'], $auditTables[0]) || $this->touchesTable($query['sql'], $auditTables[1]), 'Only batch/row audit writes are allowed during preview.');
            foreach (self::DOMAIN_TABLES as $table) {
                self::assertFalse($this->touchesTable($query['sql'], $table), 'Preview must not mutate '.$table.'.');
            }
        }
    }

    private function seedFinancialHistory(): void
    {
        $customer = $this->customer(['customer_number' => 'SYNTHETIC-HISTORY', 'legacy_customer_id' => 'SYNTHETIC-HISTORY-LEGACY']);
        $connection = $customer->connections()->create([
            'connection_number' => 'SYNTHETIC-HISTORY-CON', 'status' => 'ACTIVE', 'connected_at' => '2020-01-01',
        ]);
        $meter = Meter::query()->create(['meter_number' => 'SYNTHETIC-HISTORY-METER', 'status' => 'INSTALLED']);
        $installation = MeterInstallation::query()->create([
            'connection_id' => $connection->id, 'meter_id' => $meter->id,
            'installed_at' => '2020-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
        ]);
        $reading = $installation->readings()->create([
            'reading_value' => '1.0000', 'reading_purpose' => 'BILLING', 'billing_period' => '2020-02-01',
            'reading_date' => '2020-02-28', 'recorded_by' => $this->admin->id,
        ]);
        $tariff = TariffSchedule::query()->create([
            'name' => 'Synthetic history tariff', 'effective_from' => '2020-01-01',
            'standing_fee' => '0.00', 'due_days' => 15, 'created_by' => $this->admin->id,
        ]);
        $tariff->brackets()->create(['min_consumption' => '0', 'max_consumption' => null, 'rate_per_m3' => '10.00']);
        $bill = Bill::query()->create([
            'bill_number' => 'SYNTHETIC-HISTORY-BILL', 'connection_id' => $connection->id,
            'meter_reading_id' => $reading->id, 'tariff_schedule_id' => $tariff->id, 'billing_period' => '2020-02-01',
            'previous_reading' => '0.0000', 'current_reading' => '1.0000', 'consumption' => '1.0000',
            'rate_per_m3' => '10.0000', 'consumption_charge' => '10.00', 'standing_fee' => '0.00',
            'total_charges' => '10.00', 'due_date' => '2020-03-15', 'status' => 'PARTIALLY_PAID',
        ]);
        $payment = Payment::query()->create([
            'payment_number' => 'SYNTHETIC-HISTORY-PAYMENT', 'customer_id' => $customer->id,
            'connection_id' => $connection->id, 'amount' => '5.00', 'method' => 'CASH',
            'paid_at' => '2020-03-01 12:00:00+00:00', 'recorded_by' => $this->admin->id,
        ]);
        PaymentAllocation::query()->create(['payment_id' => $payment->id, 'bill_id' => $bill->id, 'amount' => '5.00']);
        AccountAdjustment::query()->create([
            'customer_id' => $customer->id, 'connection_id' => $connection->id,
            'type' => 'DEBIT_ADJUSTMENT', 'amount' => '2.00', 'adjustment_date' => '2020-03-01',
            'reason' => 'Synthetic preexisting ledger evidence', 'created_by' => $this->admin->id,
        ]);
    }
}
