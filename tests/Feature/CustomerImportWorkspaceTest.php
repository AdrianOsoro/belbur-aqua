<?php

use App\Imports\Customers\CustomerImportPreview;
use App\Imports\Customers\Readers\CustomerSourceReader;
use App\Models\Customer;
use App\Models\CustomerImportBatch;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Symfony\Component\HttpKernel\Exception\HttpException;

function customerImportWorkspaceCsv(array $rows, string $filename = 'synthetic-customers.csv'): UploadedFile
{
    $defaults = [
        'CustomerID' => '9100000000001', 'Name' => 'Synthetic preview customer',
        'MeterNo' => '', 'Phone' => '0700000000', 'Zone' => '', 'Address' => '',
        'ConnectionDate' => '', 'OpeningReading' => '', 'OpeningArrears' => '',
        'Status' => '', 'DisconnectedDate' => '', 'DisconnectedReason' => '',
        'ReconnectedDate' => '', 'DisconnectedBy' => '', 'DisconnectedNote' => '',
    ];
    $output = fopen('php://temp', 'w+b');
    fputcsv($output, array_keys($defaults), ',', '"', '');
    foreach ($rows as $row) {
        $values = array_replace($defaults, $row);
        fputcsv($output, array_map(fn ($field) => $values[$field], array_keys($defaults)), ',', '"', '');
    }
    rewind($output);
    $content = stream_get_contents($output);
    fclose($output);

    return UploadedFile::fake()->createWithContent($filename, $content);
}

function customerImportWorkspaceUseConfiguredTemporaryDisk(): void
{
    // Livewire hard-codes tmp-for-tests in the testing environment; exercise real disk selection and middleware.
    app()->instance('env', 'local');
    config(['filesystems.default' => 'public']);
}

function customerImportWorkspaceReplicateBatch(CustomerImportBatch $seed, array $attributes): CustomerImportBatch
{
    $id = (string) Str::uuid();
    $path = $id.'/source.'.$seed->source_type;

    // Each audit batch owns a separate source artifact, even for identical fixture bytes.
    expect(Storage::disk('customer-imports')->copy($seed->storage_path, $path))->toBeTrue();

    $batch = $seed->replicate();
    $batch->forceFill(array_replace($attributes, ['id' => $id, 'storage_path' => $path]))->save();

    return $batch;
}

function customerImportWorkspaceSavedBatch(User $actor, array $categories, array $overrides = []): CustomerImportBatch
{
    $seed = app(CustomerImportPreview::class)->stage(customerImportWorkspaceCsv([[]]), $actor);
    $summary = array_fill_keys(['total', 'ready', 'deferred', 'conflict', 'identical_retry'], 0);
    foreach ($categories as $category) {
        $summary['total']++;
        $summary[strtolower($category)]++;
    }

    // Presentation fixtures reuse real service metadata without depending on classifier policy.
    $batch = customerImportWorkspaceReplicateBatch($seed, array_replace([
        'source_name' => 'synthetic-saved-preview.csv',
        'status' => 'PREVIEWED', 'error_code' => null, 'summary' => $summary,
    ], $overrides));
    foreach ($categories as $index => $category) {
        $source = array_replace(array_fill_keys(CustomerSourceReader::HEADERS, null), [
            'CustomerID' => (string) (9200000000000 + $index),
            'Name' => '<script>synthetic-row-'.$index.'</script>',
            'Phone' => '0700000000', 'MeterNo' => '000009001',
            'OpeningReading' => '41.4256', 'OpeningArrears' => '-20.00',
            'DisconnectedNote' => '<b>synthetic retained note</b>',
        ]);
        $batch->rows()->forceCreate([
            'source_row' => $index + 2, 'category' => $category,
            'fingerprint' => hash('sha256', 'synthetic-workspace-row-'.$index),
            'source_values' => $source,
            'source_types' => array_fill_keys(CustomerSourceReader::HEADERS, 'text'),
            'normalized_values' => $source,
            'issues' => [
                ['code' => 'SYNTHETIC_FIRST', 'field' => 'OpeningReading', 'message' => 'First diagnostic <script>untrusted-message</script>', 'severity' => 'warning'],
                ['code' => 'SYNTHETIC_SECOND', 'field' => 'OpeningArrears', 'message' => 'Second diagnostic: financial evidence only.', 'severity' => 'warning'],
                ['code' => 'SYNTHETIC_THIRD', 'field' => 'DisconnectedNote', 'message' => 'Third diagnostic: retain all evidence.', 'severity' => 'notice'],
            ],
        ]);
    }

    return $batch;
}

beforeEach(function () {
    Storage::fake('customer-imports', config('filesystems.disks.customer-imports'));
    Storage::fake('public');
    Storage::fake('local');
    Storage::fake('tmp-for-tests');
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
});

it('pins temporary uploads to the private disk independently of the default disk', function () {
    customerImportWorkspaceUseConfiguredTemporaryDisk();

    expect(config('filesystems.default'))->toBe('public')
        ->and(FileUploadConfiguration::disk())->toBe('customer-imports')
        ->and(FileUploadConfiguration::directory())->toBe('livewire-tmp')
        ->and(FileUploadConfiguration::rules())->toBe(['required', 'file', 'extensions:csv,xlsx', 'max:5120'])
        ->and(FileUploadConfiguration::middleware())->toBe(['web', 'auth', 'role:ADMIN', 'throttle:30,1'])
        ->and(FileUploadConfiguration::maxUploadTime())->toBe(5)
        ->and(FileUploadConfiguration::shouldCleanupOldUploads())->toBeTrue()
        ->and(config('livewire.temporary_file_upload.preview_mimes'))->toBe([]);
});

it('rejects signed temporary upload POSTs from guests agents and inactive administrators', function (string $identity) {
    customerImportWorkspaceUseConfiguredTemporaryDisk();
    if ($identity !== 'guest') {
        $this->actingAs(User::factory()->create([
            'role' => $identity === 'agent' ? 'METER_AGENT' : 'ADMIN',
            'active' => $identity !== 'inactive',
        ]));
    }
    $url = URL::temporarySignedRoute('livewire.upload-file', now()->addMinutes(5), absolute: false);
    $token = Str::random(40);

    $this->withSession(['_token' => $token])->post($url, [
        '_token' => $token, 'files' => [customerImportWorkspaceCsv([[]])],
    ], ['Accept' => 'application/json'])
        ->assertStatus($identity === 'guest' ? 401 : 403)->assertJsonMissingPath('paths');

    foreach (['customer-imports', 'public', 'local', 'tmp-for-tests'] as $disk) {
        expect(Storage::disk($disk)->allFiles())->toBe([]);
    }
    expect(CustomerImportBatch::count())->toBe(0);
})->with(['guest', 'agent', 'inactive']);

it('rejects a previously signed temporary upload URL after administrator access is revoked', function (array $revocation) {
    customerImportWorkspaceUseConfiguredTemporaryDisk();
    $this->actingAs($this->admin);
    $url = URL::temporarySignedRoute('livewire.upload-file', now()->addMinutes(5), absolute: false);
    $token = Str::random(40);
    User::query()->whereKey($this->admin->id)->update($revocation);

    $this->withSession(['_token' => $token])->post($url, [
        '_token' => $token, 'files' => [customerImportWorkspaceCsv([[]])],
    ], ['Accept' => 'application/json'])->assertForbidden()->assertJsonMissingPath('paths');

    foreach (['customer-imports', 'public', 'local', 'tmp-for-tests'] as $disk) {
        expect(Storage::disk($disk)->allFiles())->toBe([]);
    }
    expect(CustomerImportBatch::count())->toBe(0);
})->with([
    'role revoked' => [['role' => 'METER_AGENT']],
    'account deactivated' => [['active' => false]],
]);

it('stores signed temporary uploads and filename metadata privately even with a public default disk', function () {
    customerImportWorkspaceUseConfiguredTemporaryDisk();
    $this->actingAs($this->admin);
    $upload = customerImportWorkspaceCsv([['Name' => 'Synthetic private upload customer']], 'synthetic-private-customers.csv');
    $contents = file_get_contents($upload->getRealPath());
    $mime = $upload->getMimeType();
    $hash = $upload->hashName();
    $url = URL::temporarySignedRoute('livewire.upload-file', now()->addMinutes(5), absolute: false);
    $token = Str::random(40);

    $response = $this->withSession(['_token' => $token])->post($url, [
        '_token' => $token, 'files' => [$upload],
    ], ['Accept' => 'application/json'])->assertOk()->assertJsonCount(1, 'paths');
    $filename = TemporaryUploadedFile::extractPathFromSignedPath($response->json('paths.0'));
    expect($filename)->toBeString();
    $path = FileUploadConfiguration::path($filename);
    $metadataPath = $path.'.json';
    $disk = Storage::disk('customer-imports');
    $disk->assertExists([$path, $metadataPath]);
    $metadata = json_decode($disk->get($metadataPath), true, flags: JSON_THROW_ON_ERROR);

    expect(FileUploadConfiguration::disk())->toBe('customer-imports')
        ->and($disk->allFiles())->toHaveCount(2)
        ->and($disk->get($path))->toBe($contents)
        ->and($disk->getVisibility($path))->toBe('private')
        ->and($disk->getVisibility($metadataPath))->toBe('private')
        ->and(fileperms($disk->path($path)) & 0777)->toBe(0600)
        ->and(fileperms($disk->path($metadataPath)) & 0777)->toBe(0600)
        ->and(fileperms(dirname($disk->path($path))) & 0777)->toBe(0700)
        ->and($metadata)->toBe([
            'name' => 'synthetic-private-customers.csv', 'type' => $mime,
            'size' => strlen($contents), 'hash' => $hash,
        ]);
    expect(array_keys($response->json()))->toBe(['paths']);
    $response->assertDontSee('synthetic-private-customers.csv', false)
        ->assertDontSee('Synthetic private upload customer', false)
        ->assertDontSee('livewire-tmp', false)->assertDontSee($disk->path(''), false);
    foreach (['public', 'local', 'tmp-for-tests'] as $otherDisk) {
        expect(Storage::disk($otherDisk)->allFiles())->toBe([]);
    }
    expect(CustomerImportBatch::count())->toBe(0);
});

it('rejects expired or tampered signed temporary upload POSTs without storing files', function (string $signature) {
    customerImportWorkspaceUseConfiguredTemporaryDisk();
    $this->actingAs($this->admin);
    $url = URL::temporarySignedRoute('livewire.upload-file', $signature === 'expired' ? now()->subMinute() : now()->addMinutes(5), absolute: false);
    if ($signature === 'tampered') {
        $url .= '&unexpected=1';
    }
    $token = Str::random(40);

    $this->withSession(['_token' => $token])->post($url, [
        '_token' => $token, 'files' => [customerImportWorkspaceCsv([[]])],
    ], ['Accept' => 'application/json'])->assertUnauthorized()->assertJsonMissingPath('paths');

    foreach (['customer-imports', 'public', 'local', 'tmp-for-tests'] as $disk) {
        expect(Storage::disk($disk)->allFiles())->toBe([]);
    }
})->with(['expired', 'tampered']);

it('enforces the five MiB ceiling at the signed temporary upload endpoint', function () {
    customerImportWorkspaceUseConfiguredTemporaryDisk();
    $this->actingAs($this->admin);
    $url = URL::temporarySignedRoute('livewire.upload-file', now()->addMinutes(5), absolute: false);
    $token = Str::random(40);

    $this->withSession(['_token' => $token])->post($url, [
        '_token' => $token, 'files' => [UploadedFile::fake()->create('synthetic-oversized.csv', 5121, 'text/csv')],
    ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('files.0');

    foreach (['customer-imports', 'public', 'local', 'tmp-for-tests'] as $disk) {
        expect(Storage::disk($disk)->allFiles())->toBe([]);
    }
});

it('rejects unsupported temporary upload extensions before storing a payload or metadata', function () {
    customerImportWorkspaceUseConfiguredTemporaryDisk();
    $this->actingAs($this->admin);
    $url = URL::temporarySignedRoute('livewire.upload-file', now()->addMinutes(5), absolute: false);
    $token = Str::random(40);
    $this->withSession(['_token' => $token])->post($url, [
        '_token' => $token,
        'files' => [UploadedFile::fake()->createWithContent('synthetic.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')],
    ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('files.0');
    expect(Storage::disk('customer-imports')->allFiles())->toBe([]);
});

it('deletes temporary payload and metadata only after retaining an independent audit source', function (bool $readable) {
    $this->actingAs($this->admin);
    $upload = $readable ? customerImportWorkspaceCsv([[]])
        : UploadedFile::fake()->createWithContent('synthetic-invalid.csv', "Unknown\nSynthetic invalid source\n");
    $contents = file_get_contents($upload->getRealPath());
    $component = Livewire::test('admin.customers.import-customers')->set('upload', $upload);
    $temporary = $component->get('upload');
    expect($temporary)->toBeInstanceOf(TemporaryUploadedFile::class);
    $path = FileUploadConfiguration::path($temporary->getFilename());
    $temporaryDisk = FileUploadConfiguration::storage();
    $temporaryDisk->assertExists([$path, $path.'.json']);

    $component->call('stage')->assertHasNoErrors()->assertSet('upload', null);
    $batch = CustomerImportBatch::query()->findOrFail($component->get('batchId'));
    $temporaryDisk->assertMissing([$path, $path.'.json']);
    $disk = Storage::disk('customer-imports');
    $disk->assertExists($batch->storage_path);
    expect($batch->status)->toBe($readable ? 'PREVIEWED' : 'FAILED')
        ->and($disk->get($batch->storage_path))->toBe($contents)
        ->and($batch->source_checksum)->toBe(hash('sha256', $contents));
    expect(Storage::disk('public')->allFiles())->toBe([])
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with(['previewed' => [true], 'failed audit' => [false]]);

it('registers the preview GET before the customer directory and redirects guests', function () {
    expect(route('admin.customers.import', absolute: false))->toBe('/admin/customers/import');
    $route = Route::getRoutes()->getByName('admin.customers.import');
    expect($route->methods())->toContain('GET');
    $names = collect(Route::getRoutes()->getRoutes())->map(fn ($route) => $route->getName())->values()->all();
    expect(array_search('admin.customers.import', $names, true))
        ->toBeLessThan(array_search('admin.customers.index', $names, true));
    $this->get(route('admin.customers.import'))->assertRedirect(route('login'));
});

it('links the directory and overview to the active administrator preview workspace', function () {
    $this->actingAs($this->admin);
    $url = route('admin.customers.import');
    $this->get(route('admin.customers.index'))->assertOk()->assertSee($url, false)->assertSeeText('Import customers');
    $this->get(route('dashboard'))->assertOk()->assertSee($url, false)->assertSeeText('Manage customers');
    $this->get($url)->assertOk()->assertSeeText('Import customers')->assertSeeText('Manage customers')
        ->assertSeeText('Identity-only customer import')
        ->assertSeeText('Only customer identities can be imported. Service and financial records are excluded.')
        ->assertSeeText('Imported customers remain on migration hold with billing locked; holds cannot be released here.')
        ->assertSeeText('Customer import is not enabled for this environment.')
        ->assertDontSeeText('Phase 1')->assertDontSeeText('Stage A.1')->assertDontSeeText('Stage A.2a')
        ->assertDontSeeText('testing-only')->assertDontSeeText('testing only');
});

it('forbids agents and inactive users at the import route', function (string $role, bool $active) {
    $this->actingAs(User::factory()->create(['role' => $role, 'active' => $active]))
        ->get(route('admin.customers.import'))->assertForbidden();
})->with([
    'active agent' => ['METER_AGENT', true],
    'inactive admin' => ['ADMIN', false],
    'inactive agent' => ['METER_AGENT', false],
]);

it('forbids unauthorized direct component mounts without relying on route middleware', function (string $identity) {
    if ($identity !== 'guest') {
        $this->actingAs(User::factory()->create([
            'role' => $identity === 'agent' ? 'METER_AGENT' : 'ADMIN',
            'active' => $identity !== 'inactive',
        ]));
    }

    Livewire::test('admin.customers.import-customers')->assertForbidden();
})->with(['guest', 'agent', 'inactive']);

it('loads fresh authorization on direct mounts instead of trusting the authenticated user object', function (array $revocation) {
    $this->actingAs($this->admin);
    User::query()->whereKey($this->admin->id)->update($revocation);

    Livewire::test('admin.customers.import-customers')->assertForbidden();
})->with([
    'role revoked' => [['role' => 'METER_AGENT']],
    'account deactivated' => [['active' => false]],
]);

it('rechecks fresh administrator authorization on direct component actions', function (array $revocation, string $method) {
    $batch = app(CustomerImportPreview::class)->stage(customerImportWorkspaceCsv([[]]), $this->admin);
    $this->actingAs($this->admin);
    $component = Livewire::test('admin.customers.import-customers')->call('selectExistingBatch', $batch->id);
    $before = CustomerImportBatch::count();
    User::query()->whereKey($this->admin->id)->update($revocation);

    $arguments = $method === 'selectExistingBatch' ? [$batch->id] : [];
    $component->call($method, ...$arguments)->assertForbidden();
    expect(CustomerImportBatch::count())->toBe($before);
})->with([
    'role revoked' => [['role' => 'METER_AGENT']],
    'account deactivated' => [['active' => false]],
])->with(['stage', 'selectExistingBatch', 'downloadTemplate', '$refresh']);

it('rejects real Livewire HTTP updates after authorization is revoked', function (array $revocation, string $method) {
    $page = $this->actingAs($this->admin)->get(route('admin.customers.import'))->assertOk();
    preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
    expect($matches)->toHaveKey(1);
    $snapshot = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $before = CustomerImportBatch::count();
    User::query()->whereKey($this->admin->id)->update($revocation);
    app('livewire')->flushState();

    $this->withHeader('X-Livewire', 'true')->postJson(app(HandleRequests::class)->getUpdateUri(), [
        'components' => [[
            'snapshot' => $snapshot, 'updates' => [],
            'calls' => [['path' => '', 'method' => $method, 'params' => []]],
        ]],
    ])->assertForbidden();
    expect(CustomerImportBatch::count())->toBe($before);
})->with([
    'role revoked' => [['role' => 'METER_AGENT']],
    'account deactivated' => [['active' => false]],
])->with(['stage', 'downloadTemplate']);

it('stages a synthetic CSV through the real service and retains only its immutable UUID as selection', function () {
    $upload = customerImportWorkspaceCsv([['Name' => 'Synthetic staged customer']]);
    $checksum = hash_file('sha256', $upload->getRealPath());
    $this->actingAs($this->admin);
    $component = Livewire::test('admin.customers.import-customers')
        ->set('categoryFilter', 'CONFLICT')->call('gotoPage', 3)
        ->set('upload', $upload)->call('stage')->assertHasNoErrors()
        ->assertSet('upload', null)->assertSet('categoryFilter', '')
        ->assertSeeText('Synthetic staged customer')
        ->assertViewHas('rows', fn ($rows) => $rows instanceof LengthAwarePaginator
            && $rows->total() === 1 && $rows->perPage() === 25 && $rows->currentPage() === 1);
    $batch = CustomerImportBatch::query()->findOrFail($component->get('batchId'));

    expect(Str::isUuid($batch->id))->toBeTrue()
        ->and($batch->created_by)->toBe($this->admin->id)
        ->and($batch->status)->toBe('PREVIEWED')
        ->and($batch->source_checksum)->toBe($checksum)
        ->and($batch->policy_version)->toBe(CustomerImportPreview::POLICY_VERSION)
        ->and($batch->summary['total'])->toBe(1);
    expect(array_keys(get_object_vars($component->instance())))
        ->not->toContain('batch', 'rows', 'recentBatches', 'summary', 'source_values', 'normalized_values');
});

it('requires an upload and displays errors on the upload field', function () {
    $this->actingAs($this->admin);
    Livewire::test('admin.customers.import-customers')->call('stage')
        ->assertHasErrors(['upload' => 'required'])->assertSet('batchId', null);
    expect(CustomerImportBatch::count())->toBe(0);
});

it('renders every category all diagnostics and escaped source versus normalized evidence', function () {
    $filename = '<script>synthetic-filename</script>.csv';
    $batch = customerImportWorkspaceSavedBatch($this->admin, CustomerImportPreview::CATEGORIES, ['source_name' => $filename]);
    $this->actingAs($this->admin);
    $component = Livewire::test('admin.customers.import-customers')->call('selectExistingBatch', $batch->id)
        ->assertSeeText('Ready — preview only')->assertSeeText('Deferred — verification required')
        ->assertSeeText('Conflict — review required')->assertSeeText('Identical retry — previous identical preview')
        ->assertSeeText('An identical preview does not mean customers were imported.')
        ->assertSeeText('Service and financial records are excluded.')
        ->assertSeeText('Source OpeningReading and OpeningArrears are unverified.')
        ->assertSeeText('They are not approved meter baselines or opening balances.')
        ->assertSeeText('Source vs normalized · all fields')->assertSeeText('Technical details')
        ->assertSeeText('Source values (unverified)')->assertSeeText('Normalized preview values (not applied)')
        ->assertSeeText('SYNTHETIC_FIRST')->assertSeeText('SYNTHETIC_SECOND')->assertSeeText('SYNTHETIC_THIRD')
        ->assertSeeText('41.4256')->assertSeeText('-20.00')->assertSeeText('DisconnectedNote')
        ->assertSeeText($batch->source_checksum)->assertSeeText($batch->policy_version)
        ->assertSeeHtml(e($filename))->assertDontSeeHtml($filename)
        ->assertSeeHtml(e('<script>synthetic-row-0</script>'))
        ->assertDontSeeHtml('<script>synthetic-row-0</script>')
        ->assertSeeHtml(e('<script>untrusted-message</script>'))
        ->assertDontSeeHtml('<script>untrusted-message</script>')
        ->assertDontSeeHtml('<b>synthetic retained note</b>');

    expect(substr_count($component->html(), '<details'))->toBe(5);
    foreach (['ready', 'deferred', 'conflict', 'identical_retry'] as $category) {
        expect($batch->summary[$category])->toBe(1);
    }
});

it('paginates saved rows at a fixed 25 and resets pagination when filtering or selecting a batch', function () {
    $categories = [...array_fill(0, 26, 'READY'), 'DEFERRED', 'DEFERRED', 'CONFLICT', 'IDENTICAL_RETRY'];
    $batch = customerImportWorkspaceSavedBatch($this->admin, $categories);
    $other = app(CustomerImportPreview::class)->stage(customerImportWorkspaceCsv([
        ['CustomerID' => '9300000000001', 'Name' => 'Another synthetic preview'],
    ]), $this->admin);
    $otherRowIds = $other->rows()->pluck('id')->all();
    $this->actingAs($this->admin);
    Livewire::test('admin.customers.import-customers')->call('selectExistingBatch', $batch->id)
        ->assertViewHas('rows', fn ($rows) => $rows->total() === 30 && $rows->count() === 25 && $rows->perPage() === 25)
        ->call('gotoPage', 2)->assertViewHas('rows', fn ($rows) => $rows->currentPage() === 2 && $rows->count() === 5)
        ->set('categoryFilter', 'READY')
        ->assertViewHas('rows', fn ($rows) => $rows->currentPage() === 1 && $rows->total() === 26 && $rows->count() === 25)
        ->call('gotoPage', 2)->assertViewHas('rows', fn ($rows) => $rows->count() === 1)
        ->set('categoryFilter', 'DEFERRED')
        ->assertViewHas('rows', fn ($rows) => $rows->currentPage() === 1 && $rows->total() === 2
            && $rows->every(fn ($row) => $row->category === 'DEFERRED'))
        ->call('selectExistingBatch', $other->id)->assertSet('batchId', (string) $other->id)->assertSet('categoryFilter', '')
        ->assertViewHas('rows', fn ($rows) => $rows->currentPage() === 1 && $rows->total() === 1
            && $rows->pluck('id')->all() === $otherRowIds);
});

it('rejects unsupported category filters without passing them into row queries', function (string $filter) {
    $batch = customerImportWorkspaceSavedBatch($this->admin, ['READY', 'DEFERRED']);
    $this->actingAs($this->admin);
    Livewire::test('admin.customers.import-customers')->call('selectExistingBatch', $batch->id)
        ->call('gotoPage', 2)->set('categoryFilter', $filter)
        ->assertHasErrors('categoryFilter')->assertSet('categoryFilter', '')
        ->assertViewHas('rows', fn ($rows) => $rows->currentPage() === 1 && $rows->total() === 2)
        ->set('categoryFilter', 'CONFLICT')->assertHasNoErrors('categoryFilter')
        ->assertViewHas('rows', fn ($rows) => $rows->total() === 0);
})->with(['UNSUPPORTED', 'ready', "READY' OR 1=1 --"]);

it('locks the selected batch UUID against browser tampering', function () {
    $this->actingAs($this->admin);
    $component = Livewire::test('admin.customers.import-customers');

    expect(fn () => $component->set('batchId', (string) Str::uuid()))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('rejects malformed and missing batch selections', function (string $uuid) {
    $this->actingAs($this->admin);
    Livewire::test('admin.customers.import-customers')->call('selectExistingBatch', $uuid)->assertNotFound();
})->with(['not-a-uuid', '00000000-0000-4000-8000-000000000000']);

it('bounds recent batch metadata to ten and lets another active admin review an older batch', function () {
    $creator = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $oldest = app(CustomerImportPreview::class)->stage(customerImportWorkspaceCsv([
        ['Name' => 'Synthetic cross-admin preview'],
    ]), $creator);
    for ($index = 1; $index <= 11; $index++) {
        customerImportWorkspaceReplicateBatch($oldest, [
            'source_name' => 'synthetic-recent-'.$index.'.csv',
            'created_at' => now()->addSeconds($index),
        ]);
    }
    $this->actingAs($this->admin);
    Livewire::test('admin.customers.import-customers')
        ->assertViewHas('recentBatches', fn ($batches) => $batches->count() === 10
            && ! $batches->contains('id', $oldest->id)
            && $batches->first()->source_name === 'synthetic-recent-11.csv')
        ->assertViewHas('rows', null)
        ->call('selectExistingBatch', $oldest->id)->assertSet('batchId', (string) $oldest->id)
        ->assertSeeText('Synthetic cross-admin preview');
});

it('shows failed batch records without presenting them as successful previews', function () {
    $batch = customerImportWorkspaceSavedBatch($this->admin, [], ['status' => 'FAILED', 'error_code' => 'PREVIEW_FAILED']);
    $this->actingAs($this->admin);
    Livewire::test('admin.customers.import-customers')->call('selectExistingBatch', $batch->id)
        ->assertSeeText('Preview failed. No operational or financial records were imported.')
        ->assertSeeText('PREVIEW_FAILED')->assertSeeHtml('role="alert"')
        ->assertSeeText('Check the upload format and prepare a new preview.')
        ->assertViewHas('rows', fn ($rows) => $rows->total() === 0);
});

it('logs only an exception class and displays a generic upload error on unexpected failures', function (string $kind) {
    $message = 'SELECT secret_column FROM private_customers; synthetic-source-name.csv';
    $exception = match ($kind) {
        'query' => new QueryException('pgsql', $message, ['synthetic-private-binding'], new RuntimeException($message)),
        'http' => new HttpException(500, $message),
        default => new RuntimeException($message),
    };
    $this->mock(CustomerImportPreview::class)->shouldReceive('stage')->once()->andThrow($exception);
    Log::spy();
    $this->actingAs($this->admin);
    Livewire::test('admin.customers.import-customers')
        ->set('upload', customerImportWorkspaceCsv([[]]))->call('stage')
        ->assertHasErrors('upload')->assertSet('batchId', null)
        ->assertSeeText('Unable to prepare this preview. Please try again or contact support.')
        ->assertDontSeeText('secret_column')->assertDontSeeText('private_customers')
        ->assertDontSeeText('synthetic-source-name.csv')->assertDontSeeText('synthetic-private-binding');

    Log::shouldHaveReceived('warning')->once()->with('Customer import preview could not be staged.', [
        'exception_class' => $exception::class,
    ]);
    Log::shouldNotHaveReceived('error');
})->with(['runtime', 'query', 'http']);

it('provides an accessible bounded-preview form and only a blank fifteen-column template download', function () {
    $this->actingAs($this->admin);
    $component = Livewire::test('admin.customers.import-customers')
        ->assertSeeHtml('wire:submit="stage"')->assertSeeHtml('accept=".xlsx,.csv"')
        ->assertSeeHtml('x-on:livewire-upload-start')->assertSeeHtml('x-bind:disabled="uploading"')
        ->assertSeeHtml('wire:loading.attr="disabled"')->assertSeeHtml('role="status"')
        ->assertSeeText('Maximum upload: 5 MiB')->assertSeeText('Previewing does not import customers.')
        ->assertSeeText('Source files contain personal data. Share them only with authorized administrators.')
        ->assertSeeText('Source readings and arrears are unverified, not approved meter baselines or opening balances.');
    expect(substr_count($component->html(), 'wire:submit='))->toBe(1);
    expect($component->html())->not->toContain('wire:click="execute', 'wire:submit="execute', 'wire:click="import', 'wire:submit="import');
    $component->call('downloadTemplate')->assertFileDownloaded('customer-import-template.csv');
    $csv = base64_decode($component->effects['download']['content'], true);

    expect(str_getcsv(trim($csv), ',', '"', ''))->toBe([
        'CustomerID', 'Name', 'MeterNo', 'Phone', 'Zone', 'Address', 'ConnectionDate',
        'OpeningReading', 'OpeningArrears', 'Status', 'DisconnectedDate', 'DisconnectedReason',
        'ReconnectedDate', 'DisconnectedBy', 'DisconnectedNote',
    ])->and(substr_count(trim($csv), "\n"))->toBe(0)
        ->and($csv)->not->toContain('Synthetic preview customer', '0700000000');
});

it('reflects the configured upload ceiling while leaving enforcement to the preview service', function () {
    config(['customer-imports.max_file_kb' => 1024]);
    $this->actingAs($this->admin);
    Livewire::test('admin.customers.import-customers')->assertSeeText('Maximum upload: 1 MiB');
});

it('never mutates operational or financial models while staging rendering selecting filtering paging or downloading', function () {
    Customer::factory()->create(['customer_number' => 'IMPORT-UI-EXISTING', 'name' => 'Synthetic existing customer']);
    $this->actingAs($this->admin);
    $importBatch = new CustomerImportBatch;
    $tables = array_values(array_diff(Schema::getTableListing(schemaQualified: false), [
        $importBatch->getTable(), $importBatch->rows()->getRelated()->getTable(),
        'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'migrations',
    ]));
    $tables = array_values(array_filter($tables, fn ($table) => Schema::hasColumn($table, 'id')));
    $snapshot = fn () => collect($tables)->mapWithKeys(fn ($table) => [
        $table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
    ])->all();
    $before = $snapshot();
    $mutations = [];
    DB::listen(function (QueryExecuted $query) use (&$mutations, $tables) {
        if (preg_match('/^\s*(?:insert\s+into|update|delete\s+from)\s+"?([a-z_]+)"?/i', $query->sql, $match)
            && in_array($match[1], $tables, true)) {
            $mutations[] = $query->sql;
        }
    });

    $this->get(route('admin.customers.import'))->assertOk();
    $component = Livewire::test('admin.customers.import-customers')
        ->set('upload', customerImportWorkspaceCsv([[
            'CustomerID' => '9400000000001', 'Name' => 'Synthetic finance hold',
            'MeterNo' => '000009401', 'OpeningReading' => '41.4256', 'OpeningArrears' => '-20.00',
            'Status' => 'active', 'ConnectionDate' => '2024-08-09',
        ]]))->call('stage')->assertHasNoErrors()
        ->assertViewHas('batch', fn ($batch) => $batch->summary['deferred'] === 1)
        ->assertSeeText('OpeningArrears')->assertSeeText('unverified');
    $component->call('selectExistingBatch', $component->get('batchId'))
        ->set('categoryFilter', 'DEFERRED')->call('gotoPage', 2)->call('$refresh')
        ->set('categoryFilter', '')->call('downloadTemplate')->assertFileDownloaded('customer-import-template.csv');

    expect($mutations)->toBe([])->and($snapshot())->toBe($before);
});
