<?php

use App\Health\DataHealthScanner;
use App\Imports\Customers\CustomerImporter;
use App\Imports\Customers\CustomerImportPreview;
use App\Jobs\RunCustomerImport;
use App\Models\Customer;
use App\Models\CustomerImportResult;
use App\Models\CustomerImportTask;
use App\Models\DataHealthResult;
use App\Models\DataHealthRun;
use App\Models\MeterInstallation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 10:00:00', 'Africa/Nairobi'));
    Storage::fake('customer-imports');
    Storage::fake('local');
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->stage = function (array $rows) {
        $defaults = ['CustomerID' => '', 'Name' => '', 'MeterNo' => '', 'Phone' => '', 'Zone' => '', 'Address' => '',
            'ConnectionDate' => '', 'OpeningReading' => '', 'OpeningArrears' => '', 'Status' => '',
            'DisconnectedDate' => '', 'DisconnectedReason' => '', 'ReconnectedDate' => '',
            'DisconnectedBy' => '', 'DisconnectedNote' => ''];
        $stream = fopen('php://temp', 'w+b');
        fputcsv($stream, array_keys($defaults), ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($stream, array_values(array_replace($defaults, $row)), ',', '"', '');
        }
        rewind($stream);
        $upload = UploadedFile::fake()->createWithContent('discovery-customers.csv', stream_get_contents($stream));
        fclose($stream);

        return app(CustomerImportPreview::class)->stage($upload, $this->admin);
    };
});

it('discovery claims an import task once even when two jobs read queued before either claim is stored', function () {
    $batch = ($this->stage)([['CustomerID' => 'DUP-JOB-1', 'Name' => 'One queued customer']]);
    $task = CustomerImportTask::create(['batch_id' => $batch->id, 'status' => 'QUEUED', 'total_rows' => 1, 'requested_by' => $this->admin->id]);
    $interleave = true;
    CustomerImportTask::updating(function (CustomerImportTask $updating) use (&$interleave, $task) {
        if ($interleave && $updating->id === $task->id && $updating->status === 'RUNNING') {
            $interleave = false;
            // First job has read QUEUED but has not committed its claim. Second job runs now.
            (new RunCustomerImport($task->id))->handle(app(CustomerImporter::class));
        }
    });
    (new RunCustomerImport($task->id))->handle(app(CustomerImporter::class));

    expect(CustomerImportResult::where('run_id', $task->id)->count())->toBe(1)
        ->and($task->fresh()->counts['created'])->toBe(1);
});

it('discovery keeps operational row creation atomic with its import outcome evidence', function () {
    $batch = ($this->stage)([['CustomerID' => 'AUDIT-FAIL-1', 'Name' => 'Evidence gap customer']]);
    CustomerImportResult::creating(function () {
        throw new RuntimeException('Synthetic crash after operational row commit, before outcome evidence');
    });
    $failure = null;
    try {
        app(CustomerImporter::class)->import($batch, $this->admin);
    } catch (RuntimeException $exception) {
        $failure = $exception->getMessage();
    }
    expect($failure)->toContain('Synthetic crash');
    $operationalRows = Customer::where('legacy_customer_id', 'AUDIT-FAIL-1')->count();
    $evidenceRows = CustomerImportResult::where('batch_id', $batch->id)->count();

    expect($evidenceRows)->toBe($operationalRows);
});

it('discovery allows a valid meter row when the only competing row is rejected before import', function () {
    $batch = ($this->stage)([
        ['CustomerID' => 'BAD-METER-ROW', 'Name' => 'Rejected Applicant', 'Phone' => '0712000001', 'MeterNo' => 'DISCOVERY-M-1',
            'ConnectionDate' => '2099-01-01', 'OpeningReading' => '0', 'Status' => 'active'],
        ['CustomerID' => 'GOOD-METER-ROW', 'Name' => 'Valid Applicant', 'Phone' => '0712000002', 'MeterNo' => 'DISCOVERY-M-1',
            'ConnectionDate' => '2026-01-01', 'OpeningReading' => '0', 'Status' => 'active'],
    ]);
    app(CustomerImporter::class)->import($batch, $this->admin);
    $customer = Customer::where('legacy_customer_id', 'GOOD-METER-ROW')->sole();

    expect($customer->connections()->count())->toBe(1)
        ->and(MeterInstallation::count())->toBe(1);
});

it('discovery applies leading-zero identity equivalence to two new customers in the same file', function () {
    $batch = ($this->stage)([
        ['CustomerID' => '007', 'Name' => 'First spelling', 'Phone' => '0712000001'],
        ['CustomerID' => '7', 'Name' => 'Second spelling', 'Phone' => '0712000002'],
    ]);
    app(CustomerImporter::class)->import($batch, $this->admin);

    // The importer refuses a later upload of 7 when existing identity is 007. The same rule
    // must prevent that ambiguity when both aliases occur in the very first upload.
    expect(Customer::whereIn('legacy_customer_id', ['007', '7'])->count())->toBeLessThanOrEqual(1);
});

it('discovery ignores a stale queued scan model after another worker has already finished it', function () {
    Customer::create(['name' => 'No phone customer', 'phone' => null, 'status' => 'ACTIVE']);
    $scanner = app(DataHealthScanner::class);
    $run = $scanner->request($this->admin);
    $stale = DataHealthRun::findOrFail($run->id);
    $scanner->run($run);
    $failure = null;
    try {
        // Savepoint preserves first worker's valid scan if stale execution aborts PostgreSQL.
        DB::transaction(fn () => $scanner->run($stale));
    } catch (Throwable $exception) {
        $failure = $exception::class.': '.$exception->getCode();
    }

    expect($failure)->toBeNull()
        ->and(DataHealthResult::where('run_id', $run->id)->whereNotNull('error')->count())->toBe(0);
});

it('discovery does not call an old uncaptured health issue new just because the earlier sampled issue was fixed', function () {
    config(['data-health.stored_findings_per_check' => 1]);
    $first = Customer::create(['name' => 'First no phone', 'phone' => null, 'status' => 'ACTIVE']);
    Customer::create(['name' => 'Second no phone', 'phone' => null, 'status' => 'ACTIVE']);
    $scanner = app(DataHealthScanner::class);
    $scanner->run($scanner->request($this->admin));
    $first->update(['phone' => '0712345678']);
    $next = $scanner->run($scanner->request($this->admin));
    $result = DataHealthResult::where('run_id', $next->id)->where('check_key', 'missing_phone')->sole();

    expect($result->finding_count)->toBe(1)
        ->and($result->new_count)->toBe(0);
});

it('discovery control records separate run evidence while preserving identity on an edited re-upload', function () {
    $first = ($this->stage)([['CustomerID' => 'SAME-ID-1', 'Name' => 'Original Name', 'Phone' => '0712345678']]);
    app(CustomerImporter::class)->import($first, $this->admin);
    $second = ($this->stage)([['CustomerID' => 'SAME-ID-1', 'Name' => 'Changed Name', 'Phone' => '0722000111']]);
    $result = app(CustomerImporter::class)->import($second, $this->admin);

    expect($result['skipped'])->toBe(1)
        ->and(Customer::where('legacy_customer_id', 'SAME-ID-1')->count())->toBe(1)
        ->and(Customer::where('legacy_customer_id', 'SAME-ID-1')->sole()->name)->toBe('Original Name')
        ->and(CustomerImportResult::count())->toBe(2);
});

it('discovery control does not turn a finished import into a failure when a late failure callback arrives', function () {
    $batch = ($this->stage)([['CustomerID' => 'LATE-FAIL-1', 'Name' => 'Late callback customer']]);
    $task = CustomerImportTask::create(['batch_id' => $batch->id, 'status' => 'QUEUED', 'total_rows' => 1, 'requested_by' => $this->admin->id]);
    $job = new RunCustomerImport($task->id);
    $job->handle(app(CustomerImporter::class));
    $job->failed(new RuntimeException('Late duplicate failed job notification'));

    expect($task->fresh()->status)->toBe('FINISHED')
        ->and($task->fresh()->counts['created'])->toBe(1);
});

it('discovery control recovers a never-started stale health scan and executes its replacement', function () {
    $scanner = app(DataHealthScanner::class);
    $old = $scanner->request($this->admin);
    $this->travelTo(now()->addMinutes(61));
    $replacement = $scanner->request($this->admin);
    $scanner->run($replacement);

    expect($old->fresh()->status)->toBe('FAILED')
        ->and($replacement->fresh()->status)->toBe('FINISHED');
});
