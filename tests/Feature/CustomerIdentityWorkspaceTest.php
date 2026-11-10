<?php

use App\Imports\Customers\CustomerIdentityPlanning;
use App\Imports\Customers\CustomerImportPreview;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportEvent;
use App\Models\CustomerImportRun;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\CustomerImportFixture;

function customerIdentityWorkspaceUpload(array $rows): UploadedFile
{
    $source = CustomerImportFixture::csv($rows);
    try {
        return UploadedFile::fake()->createWithContent('synthetic-identity-preview.csv', file_get_contents($source->getPathname()));
    } finally {
        unlink($source->getPathname());
    }
}

function customerIdentityWorkspaceStage(User $actor, array $rows = [[]]): CustomerImportBatch
{
    $source = [];
    foreach ($rows as $index => $row) {
        $source[] = array_replace([
            'CustomerID' => 'SYNTHETIC-A1-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
            'Name' => 'Synthetic identity '.($index + 1),
            'Phone' => '07'.str_pad((string) ($index + 1), 8, '0', STR_PAD_LEFT),
        ], $row);
    }

    return app(CustomerImportPreview::class)->stage(customerIdentityWorkspaceUpload($source), $actor);
}

function customerIdentityWorkspacePrepare(CustomerImportBatch $batch, User $actor, string $status = 'ACTIVE'): CustomerImportRun
{
    return app(CustomerIdentityPlanning::class)->prepare($batch, $actor, $status);
}

function customerIdentityWorkspaceCopyPlan(CustomerImportRun $seed, array $attributes = []): CustomerImportRun
{
    // Presentation fixtures insert new immutable records; they never update an existing plan.
    $plan = $seed->replicate();
    $plan->forceFill(array_replace([
        'id' => (string) Str::uuid(),
        'plan_hash' => hash('sha256', (string) Str::uuid()),
        'created_at' => now(),
    ], $attributes))->save();

    return $plan;
}

it('shows a compact four-tab import workspace with no source rows until a batch is selected', function () {
    $this->actingAs($this->admin);

    Livewire::test('admin.customers.import-customers-legacy')
        ->assertSeeHtml('aria-label="Import workspace sections"')
        ->assertSeeHtml('id="customer-import-tab-batches"')
        ->assertSeeHtml('id="customer-import-tab-preview"')
        ->assertSeeHtml('id="customer-import-tab-plan"')
        ->assertSeeHtml('id="customer-import-tab-approval"')
        ->assertSeeHtml('id="customer-import-panel-batches"')
        ->assertDontSeeHtml('id="customer-import-panel-preview"')
        ->assertDontSeeHtml('id="customer-import-panel-plan"')
        ->assertDontSeeHtml('id="customer-import-panel-approval"');
});

beforeEach(function () {
    Storage::fake('customer-imports', config('filesystems.disks.customer-imports'));
    Storage::fake('public');
    Storage::fake('local');
    Storage::fake('tmp-for-tests');
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
});

it('keeps preview and identity records paginated in separate workspace tabs', function () {
    $batch = customerIdentityWorkspaceStage($this->admin, array_fill(0, 55, []));
    $plan = customerIdentityWorkspacePrepare($batch, $this->admin);
    $this->actingAs($this->admin);

    Livewire::test('admin.customers.import-customers-legacy')
        ->call('selectExistingBatch', $batch->id)->assertDispatched('customer-import-tab', tab: 'preview')
        ->call('selectIdentityPlan', $plan->id)->assertDispatched('customer-import-tab', tab: 'plan')
        ->assertSeeHtml('id="customer-import-panel-preview"')
        ->assertSeeHtml('id="customer-import-panel-plan"')
        ->assertSeeHtml('id="customer-import-panel-approval"')
        ->assertViewHas('rows', fn ($rows) => $rows->count() === 25 && $rows->total() === 55)
        ->assertViewHas('identityItems', fn ($items) => $items->count() === 25 && $items->total() === 55)
        ->assertSeeText('55 source rows')
        ->assertSeeText('55 ready');
});

it('reopens an existing selected plan from a validated read-only URL', function () {
    $batch = customerIdentityWorkspaceStage($this->admin);
    $plan = customerIdentityWorkspacePrepare($batch, $this->admin);
    $this->actingAs($this->admin)
        ->get(route('admin.customers.import', ['batch' => $batch->id, 'plan' => $plan->id, 'tab' => 'approval']))
        ->assertOk()->assertSee($plan->plan_hash)->assertSee('Approval &amp; progress', false);

    expect(CustomerImportRun::query()->count())->toBe(1);
})->skip('Legacy staged workspace is no longer routed; see CustomerImporterTest.');

it('rejects URL plan selections belonging to a different preview batch', function () {
    $batch = customerIdentityWorkspaceStage($this->admin);
    $foreign = customerIdentityWorkspaceStage($this->admin, [[
        'CustomerID' => 'SYNTHETIC-A1-FOREIGN-URL', 'Name' => 'Synthetic foreign identity', 'Phone' => '0700000099',
    ]]);
    $plan = customerIdentityWorkspacePrepare($foreign, $this->admin);
    $this->actingAs($this->admin)
        ->get(route('admin.customers.import', ['batch' => $batch->id, 'plan' => $plan->id]))
        ->assertNotFound();
})->skip('Legacy staged workspace is no longer routed; see CustomerImporterTest.');

it('plans distinct identities despite duplicate meter conflicts without changing any Phase 1 evidence', function () {
    $batch = customerIdentityWorkspaceStage($this->admin, [
        ['MeterNo' => '000009801', 'Status' => 'ACTIVE', 'OpeningReading' => '41.4256', 'OpeningArrears' => '-20.00'],
        ['MeterNo' => '000009801', 'Status' => 'DISCONNECTED'],
    ]);
    $batchBefore = $batch->fresh()->getRawOriginal();
    $rowsBefore = $batch->rows()->orderBy('id')->get()->map(fn ($row) => $row->getRawOriginal())->all();
    $sourceBefore = Storage::disk('customer-imports')->get($batch->storage_path);
    expect($batch->summary['conflict'])->toBe(2);

    $this->actingAs($this->admin);
    $component = Livewire::test('admin.customers.import-customers-legacy')
        ->call('selectExistingBatch', $batch->id)->assertSet('proposedCustomerStatus', '')
        ->set('proposedCustomerStatus', 'INACTIVE')->call('prepareIdentityPlan')->assertHasNoErrors()
        ->assertSeeText('Preparing or reviewing a plan creates no customers.')
        ->assertSeeText('Ready means eligible for review, not approved.')
        ->assertSeeText('Ready — eligible for review, not approved')
        ->assertSeeText('Snapshot captured — not a reservation')
        ->assertSeeText('Identity readiness')->assertSeeText('Service assessment')->assertSeeText('Billing after import')
        ->assertSeeText('Service assessments are unchanged and separate from identity readiness.')
        ->assertSeeText('CONFLICT')->assertSeeText('Conflict — review required')->assertSeeText('DUPLICATE_METER')
        ->assertSeeText('Ready — preview only')->assertSeeText('Source vs normalized · all fields')
        ->assertSeeText('OpeningArrears')->assertSeeText('41.4256')->assertSeeText('-20.00')
        ->assertSeeText('Migration hold: Required')->assertSeeText('Cannot be released here.')
        ->assertSeeText('Locked while on hold')->assertSeeText('Customer import is not enabled for this environment.')
        ->assertDontSeeText('Phase 1')->assertDontSeeText('Stage A.1')->assertDontSeeText('Stage A.2a')
        ->assertDontSeeText('No execution action is available.')
        ->assertViewHas('identityItems', fn ($items) => $items instanceof LengthAwarePaginator
            && $items->total() === 2 && $items->perPage() === 25 && $items->getPageName() === 'identityPage'
            && $items->every(fn ($item) => $item->identity_readiness === 'READY' && $item->service_category === 'CONFLICT'));

    $plan = CustomerImportRun::query()->findOrFail($component->get('identityPlanId'));
    expect(Str::isUuid($plan->id))->toBeTrue()
        ->and($plan->batch_id)->toBe($batch->id)
        ->and($plan->created_by)->toBe($this->admin->id)
        ->and($plan->stage)->toBe('IDENTITY')->and($plan->status)->toBe('PLANNED')
        ->and($plan->execution_enabled)->toBeFalse()->and($plan->database_checked)->toBeTrue()
        ->and($plan->policy_version)->toBe(CustomerIdentityPlanning::POLICY_VERSION)
        ->and($plan->proposed_customer_status)->toBe('INACTIVE')
        ->and($plan->source_checksum)->toBe($batch->source_checksum)
        ->and($plan->source_manifest_hash)->toBe($batch->manifest_hash)
        ->and($plan->summary['total'])->toBe(2)->and($plan->summary['ready'])->toBe(2)
        ->and($plan->summary['review_required'])->toBe(0)->and($plan->summary['blocked'])->toBe(0)
        ->and($plan->summary['source_ready'])->toBe(2);
    $component->assertSeeText($plan->id)->assertSeeText($plan->plan_hash)->assertSeeText($plan->policy_version)
        ->assertSeeText('Administrator #'.$this->admin->id)->assertSeeText('Plan status')->assertSeeText('PLANNED')
        ->assertSeeText('Technical details')->assertDontSeeText('Stage / plan status')
        ->assertSeeText('Saved proposed customer status')->assertSeeText('INACTIVE')
        ->assertSeeText($plan->source_manifest_hash)->assertSeeText($plan->created_at->format('j M Y H:i:s T'));

    foreach ($plan->items()->orderBy('source_row')->get() as $item) {
        expect($item->identity_payload['customer_status'])->toBe('INACTIVE')
            ->and($item->identity_payload['migration_hold'])->toBeTrue()
            ->and($item->execution_state)->toBe('NOT_ENABLED')
            ->and($batch->rows()->whereKey($item->source_row_id)->exists())->toBeTrue();
    }
    expect($batch->fresh()->getRawOriginal())->toBe($batchBefore)
        ->and($batch->rows()->orderBy('id')->get()->map(fn ($row) => $row->getRawOriginal())->all())->toBe($rowsBefore)
        ->and(Storage::disk('customer-imports')->get($batch->storage_path))->toBe($sourceBefore)
        ->and(Storage::disk('customer-imports')->getVisibility($batch->storage_path))->toBe('private');
    expect(array_keys(get_object_vars($component->instance())))->not->toContain(
        'identityPlan', 'identityItems', 'recentPlans', 'items', 'summary', 'identity_payload', 'source_values', 'normalized_values',
    );
});

it('requires an explicit whitelisted customer status without inferring it from source Status', function (string $status, string $rule) {
    $batch = customerIdentityWorkspaceStage($this->admin, [['Status' => 'ACTIVE']]);
    $this->mock(CustomerIdentityPlanning::class)->shouldNotReceive('prepare');
    $this->actingAs($this->admin);

    Livewire::test('admin.customers.import-customers-legacy')->call('selectExistingBatch', $batch->id)
        ->assertSet('proposedCustomerStatus', '')->set('proposedCustomerStatus', $status)
        ->call('prepareIdentityPlan')->assertHasErrors(['proposedCustomerStatus' => $rule])
        ->assertSet('identityPlanId', null);
    expect(CustomerImportRun::count())->toBe(0);
})->with([
    'no selection' => ['', 'required'],
    'lowercase active' => ['active', 'in'],
    'lowercase inactive' => ['inactive', 'in'],
    'source disconnected is not customer status' => ['DISCONNECTED', 'in'],
    'source pending is not customer status' => ['PENDING', 'in'],
    'padded status' => [' ACTIVE ', 'in'],
    'untrusted status' => ["ACTIVE' OR 1=1 --", 'in'],
]);

it('saves either explicitly selected customer status independently of the source status', function (string $status) {
    $batch = customerIdentityWorkspaceStage($this->admin, [['Status' => 'CLOSED']]);
    $this->actingAs($this->admin);
    $component = Livewire::test('admin.customers.import-customers-legacy')->call('selectExistingBatch', $batch->id)
        ->set('proposedCustomerStatus', $status)->call('prepareIdentityPlan')->assertHasNoErrors();
    $plan = CustomerImportRun::query()->findOrFail($component->get('identityPlanId'));

    expect($plan->proposed_customer_status)->toBe($status)
        ->and($plan->items()->sole()->identity_payload['customer_status'])->toBe($status)
        ->and($batch->rows()->sole()->source_values['Status'])->toBe('CLOSED');
})->with(['ACTIVE', 'INACTIVE']);

it('requires a selected batch before calling the planning service', function () {
    $this->mock(CustomerIdentityPlanning::class)->shouldNotReceive('prepare');
    $this->actingAs($this->admin);
    Livewire::test('admin.customers.import-customers-legacy')->set('proposedCustomerStatus', 'ACTIVE')
        ->call('prepareIdentityPlan')->assertHasErrors('identity_plan')->assertSet('identityPlanId', null);
    expect(CustomerImportRun::count())->toBe(0);
});

it('denies guests agents and inactive administrators direct access to identity planning', function (string $identity) {
    if ($identity !== 'guest') {
        $this->actingAs(User::factory()->create([
            'role' => $identity === 'agent' ? 'METER_AGENT' : 'ADMIN',
            'active' => $identity !== 'inactive',
        ]));
    }

    Livewire::test('admin.customers.import-customers-legacy')->assertForbidden();
    expect(CustomerImportRun::count())->toBe(0);
})->with(['guest', 'agent', 'inactive']);

it('uses fresh administrator access for identity planning mounts', function (array $revocation) {
    $this->actingAs($this->admin);
    User::query()->whereKey($this->admin->id)->update($revocation);

    Livewire::test('admin.customers.import-customers-legacy')->assertForbidden();
    expect(CustomerImportRun::count())->toBe(0);
})->with([
    'role revoked' => [['role' => 'METER_AGENT']],
    'account deactivated' => [['active' => false]],
]);

it('rechecks fresh administrator access before planning selecting or rendering a plan', function (array $revocation, string $method) {
    $batch = customerIdentityWorkspaceStage($this->admin);
    $plan = customerIdentityWorkspacePrepare($batch, $this->admin);
    $this->actingAs($this->admin);
    $component = Livewire::test('admin.customers.import-customers-legacy')->call('selectExistingBatch', $batch->id)
        ->call('selectIdentityPlan', $plan->id)->set('proposedCustomerStatus', 'INACTIVE');
    $before = CustomerImportRun::count();
    User::query()->whereKey($this->admin->id)->update($revocation);

    $arguments = $method === 'selectIdentityPlan' ? [$plan->id] : [];
    $component->call($method, ...$arguments)->assertForbidden();
    expect(CustomerImportRun::count())->toBe($before);
})->with([
    'role revoked' => [['role' => 'METER_AGENT']],
    'account deactivated' => [['active' => false]],
])->with(['prepareIdentityPlan', 'selectIdentityPlan', '$refresh']);

it('rejects real Livewire planning requests after administrator access is revoked', function (array $revocation, string $method) {
    $batch = customerIdentityWorkspaceStage($this->admin);
    $plan = customerIdentityWorkspacePrepare($batch, $this->admin);
    $page = $this->actingAs($this->admin)->get(route('admin.customers.import'))->assertOk();
    preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
    expect($matches)->toHaveKey(1);
    $snapshot = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $before = CustomerImportRun::count();
    User::query()->whereKey($this->admin->id)->update($revocation);
    app('livewire')->flushState();

    $this->withHeader('X-Livewire', 'true')->postJson(app(HandleRequests::class)->getUpdateUri(), [
        'components' => [[
            'snapshot' => $snapshot, 'updates' => ['proposedCustomerStatus' => 'ACTIVE'],
            'calls' => [['path' => '', 'method' => $method, 'params' => $method === 'selectIdentityPlan' ? [$plan->id] : []]],
        ]],
    ])->assertForbidden();
    expect(CustomerImportRun::count())->toBe($before);
})->with([
    'role revoked' => [['role' => 'METER_AGENT']],
    'account deactivated' => [['active' => false]],
])->with(['prepareIdentityPlan', 'selectIdentityPlan']);

it('locks the selected plan UUID against browser replacement or clearing', function (bool $clear) {
    $batch = customerIdentityWorkspaceStage($this->admin);
    $plan = customerIdentityWorkspacePrepare($batch, $this->admin);
    $this->actingAs($this->admin);
    $component = Livewire::test('admin.customers.import-customers-legacy')->call('selectExistingBatch', $batch->id)
        ->call('selectIdentityPlan', $plan->id)->assertSet('identityPlanId', (string) $plan->id);

    expect(fn () => $component->set('identityPlanId', $clear ? null : (string) Str::uuid()))
        ->toThrow(CannotUpdateLockedPropertyException::class);
})->with(['replacement UUID' => [false], 'cleared UUID' => [true]]);

it('never reviews an identity plan from a different selected batch', function () {
    $batch = customerIdentityWorkspaceStage($this->admin);
    $other = customerIdentityWorkspaceStage($this->admin, [[
        'CustomerID' => 'SYNTHETIC-A1-FOREIGN', 'Name' => 'Synthetic foreign identity', 'Phone' => '0700000099',
    ]]);
    $foreignPlan = customerIdentityWorkspacePrepare($other, $this->admin);
    $this->actingAs($this->admin);

    Livewire::test('admin.customers.import-customers-legacy')->call('selectExistingBatch', $batch->id)
        ->assertViewHas('recentPlans', fn ($plans) => $plans->isEmpty())
        ->assertViewHas('identityPlan', null)->assertViewHas('identityItems', null)
        ->assertDontSeeText($foreignPlan->id)->assertDontSeeText('Synthetic foreign identity')
        ->call('selectIdentityPlan', $foreignPlan->id)->assertNotFound();
});

it('rejects plan review without a selected batch', function () {
    $batch = customerIdentityWorkspaceStage($this->admin);
    $plan = customerIdentityWorkspacePrepare($batch, $this->admin);
    $this->actingAs($this->admin);

    Livewire::test('admin.customers.import-customers-legacy')->assertViewHas('recentPlans', fn ($plans) => $plans->isEmpty())
        ->call('selectIdentityPlan', $plan->id)->assertNotFound();
});

it('rejects malformed and missing identity plan selections', function (string $uuid) {
    $batch = customerIdentityWorkspaceStage($this->admin);
    $this->actingAs($this->admin);
    Livewire::test('admin.customers.import-customers-legacy')->call('selectExistingBatch', $batch->id)
        ->call('selectIdentityPlan', $uuid)->assertNotFound();
})->with(['not-a-uuid', '00000000-0000-4000-8000-000000000000']);

it('paginates identity items independently and resets plan state when selecting or staging another batch', function () {
    $batch = customerIdentityWorkspaceStage($this->admin, array_fill(0, 30, []));
    $plan = customerIdentityWorkspacePrepare($batch, $this->admin);
    $other = customerIdentityWorkspaceStage($this->admin, [[
        'CustomerID' => 'SYNTHETIC-A1-OTHER', 'Name' => 'Synthetic other batch', 'Phone' => '0700000099',
    ]]);
    $this->actingAs($this->admin);
    $component = Livewire::test('admin.customers.import-customers-legacy')->call('selectExistingBatch', $batch->id)
        ->call('selectIdentityPlan', $plan->id)
        ->assertViewHas('identityItems', fn ($items) => $items->perPage() === 25 && $items->count() === 25
            && $items->total() === 30 && $items->currentPage() === 1 && $items->getPageName() === 'identityPage')
        ->call('gotoPage', 2)->assertViewHas('rows', fn ($rows) => $rows->currentPage() === 2)
        ->assertViewHas('identityItems', fn ($items) => $items->currentPage() === 1)
        ->call('gotoPage', 2, 'identityPage')
        ->assertViewHas('identityItems', fn ($items) => $items->currentPage() === 2 && $items->count() === 5
            && $items->pluck('source_row')->all() === [27, 28, 29, 30, 31])
        ->assertViewHas('rows', fn ($rows) => $rows->currentPage() === 2)
        ->set('categoryFilter', 'READY')->assertViewHas('rows', fn ($rows) => $rows->currentPage() === 1)
        ->assertViewHas('identityItems', fn ($items) => $items->currentPage() === 2)
        ->call('selectIdentityPlan', $plan->id)->assertViewHas('identityItems', fn ($items) => $items->currentPage() === 1)
        ->call('gotoPage', 2, 'identityPage')->call('gotoPage', 2)->set('proposedCustomerStatus', 'INACTIVE')
        ->call('selectExistingBatch', $other->id)->assertSet('identityPlanId', null)->assertSet('proposedCustomerStatus', '')
        ->assertSet('paginators.identityPage', 1)->assertSet('paginators.page', 1)
        ->assertViewHas('identityItems', null)->assertViewHas('rows', fn ($rows) => $rows->total() === 1)
        ->assertDontSeeText($plan->id);

    $component->call('selectExistingBatch', $batch->id)->call('selectIdentityPlan', $plan->id)
        ->set('proposedCustomerStatus', 'INACTIVE')->call('gotoPage', 2, 'identityPage')->call('gotoPage', 2)
        ->set('upload', customerIdentityWorkspaceUpload([[
            'CustomerID' => 'SYNTHETIC-A1-NEW-UPLOAD', 'Name' => 'Synthetic newly staged identity', 'Phone' => '0700000088',
        ]]))->call('stage')->assertHasNoErrors()
        ->assertSet('identityPlanId', null)->assertSet('proposedCustomerStatus', '')
        ->assertSet('paginators.identityPage', 1)->assertSet('paginators.page', 1)
        ->assertViewHas('identityPlan', null)->assertViewHas('identityItems', null)
        ->assertViewHas('recentPlans', fn ($plans) => $plans->isEmpty());
});

it('bounds recent plan metadata to ten for the current batch and allows another administrator to review an older plan', function () {
    $creator = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $batch = customerIdentityWorkspaceStage($creator);
    $oldest = customerIdentityWorkspacePrepare($batch, $creator);
    $latest = null;
    for ($index = 1; $index <= 11; $index++) {
        $latest = customerIdentityWorkspaceCopyPlan($oldest, ['created_at' => now()->addSeconds($index)]);
    }
    $other = customerIdentityWorkspaceStage($creator, [[
        'CustomerID' => 'SYNTHETIC-A1-RECENT-FOREIGN', 'Name' => 'Synthetic unrelated plan', 'Phone' => '0700000099',
    ]]);
    $foreign = customerIdentityWorkspacePrepare($other, $creator);
    $this->actingAs($this->admin);
    Livewire::test('admin.customers.import-customers-legacy')->call('selectExistingBatch', $batch->id)
        ->assertViewHas('recentPlans', fn ($plans) => $plans->count() === 10
            && $plans->first()->id === $latest->id && ! $plans->contains('id', $oldest->id)
            && ! $plans->contains('id', $foreign->id) && $plans->every(fn ($plan) => $plan->batch_id === $batch->id
                && ! $plan->relationLoaded('items') && ! array_key_exists('identity_payload', $plan->getAttributes())
                && ! array_key_exists('summary', $plan->getAttributes())))
        ->assertViewHas('identityItems', null)->set('proposedCustomerStatus', 'INACTIVE')
        ->call('selectIdentityPlan', $oldest->id)->assertSet('identityPlanId', (string) $oldest->id)
        ->assertSet('proposedCustomerStatus', 'INACTIVE')
        ->assertViewHas('identityPlan', fn ($plan) => $plan->created_by === $creator->id
            && $plan->proposed_customer_status === 'ACTIVE')
        ->assertSeeText($oldest->plan_hash)->assertSeeText('Administrator #'.$creator->id)
        ->assertSeeText('Synthetic identity 1');
    expect($oldest->fresh()->proposed_customer_status)->toBe('ACTIVE');
});

it('renders escaped canonical identity payloads and diagnostics from server-side saved items only', function () {
    $batch = customerIdentityWorkspaceStage($this->admin);
    $seed = customerIdentityWorkspacePrepare($batch, $this->admin);
    $plan = customerIdentityWorkspaceCopyPlan($seed);
    $name = '<script>synthetic-identity-name</script>';
    $phone = '<svg onload="syntheticPhone()">';
    $message = '<script>synthetic-identity-diagnostic</script>';
    $item = $seed->items()->sole()->replicate();
    $item->forceFill([
        'identity_payload' => [
            'CustomerID' => 'SYNTHETIC-A1-001', 'Name' => $name, 'Phone' => $phone,
            'customer_status' => 'ACTIVE', 'migration_hold' => true,
        ],
        'issues' => [['severity' => 'notice', 'code' => 'SYNTHETIC_IDENTITY_NOTICE', 'field' => 'Name', 'message' => $message]],
    ]);
    $plan->items()->save($item);
    $this->actingAs($this->admin);
    $component = Livewire::test('admin.customers.import-customers-legacy')->call('selectExistingBatch', $batch->id)
        ->call('selectIdentityPlan', $plan->id)->assertSeeText('SYNTHETIC_IDENTITY_NOTICE')
        ->assertSeeHtml(e($name))->assertDontSeeHtml($name)
        ->assertSeeHtml(e($phone))->assertDontSeeHtml($phone)
        ->assertSeeHtml(e($message))->assertDontSeeHtml($message);

    expect(array_keys(get_object_vars($component->instance())))->not->toContain(
        'identityPlan', 'identityItems', 'recentPlans', 'identity_payload', 'issues', 'Name', 'Phone',
    );
    expect($item->getRawOriginal('identity_payload'))->not->toContain($name, $phone);
});

it('shows only a safe identity_plan error and logs only the exception class on unexpected planning failures', function (string $kind) {
    $batch = customerIdentityWorkspaceStage($this->admin);
    $message = 'SELECT secret_column FROM private_customers; synthetic-private-identity.csv';
    $exception = match ($kind) {
        'query' => new QueryException('pgsql', $message, ['synthetic-private-binding'], new RuntimeException($message)),
        'http' => new HttpException(500, $message),
        default => new RuntimeException($message),
    };
    $this->mock(CustomerIdentityPlanning::class)->shouldReceive('prepare')->once()->andThrow($exception);
    Log::spy();
    $this->actingAs($this->admin);
    Livewire::test('admin.customers.import-customers-legacy')->call('selectExistingBatch', $batch->id)
        ->set('proposedCustomerStatus', 'ACTIVE')->call('prepareIdentityPlan')
        ->assertHasErrors('identity_plan')->assertSet('identityPlanId', null)
        ->assertSeeText('Unable to prepare this identity plan. Please try again or contact support.')
        ->assertDontSeeText('secret_column')->assertDontSeeText('private_customers')
        ->assertDontSeeText('synthetic-private-identity.csv')->assertDontSeeText('synthetic-private-binding');

    Log::shouldHaveReceived('warning')->once()->with('Customer identity plan could not be prepared.', [
        'exception_class' => $exception::class,
    ]);
    Log::shouldNotHaveReceived('error');
    expect(CustomerImportRun::count())->toBe(0);
})->with(['runtime', 'query', 'http']);

it('maps service validation failures to a safe identity_plan error without leaking source data', function () {
    $batch = customerIdentityWorkspaceStage($this->admin);
    $this->mock(CustomerIdentityPlanning::class)->shouldReceive('prepare')->once()->andThrow(
        ValidationException::withMessages(['upload' => 'synthetic-private-source-and-identity']),
    );
    $this->actingAs($this->admin);
    Livewire::test('admin.customers.import-customers-legacy')->call('selectExistingBatch', $batch->id)
        ->set('proposedCustomerStatus', 'ACTIVE')->call('prepareIdentityPlan')
        ->assertHasErrors('identity_plan')->assertHasNoErrors('upload')->assertSet('identityPlanId', null)
        ->assertSeeText('This preview cannot be planned. Review its saved evidence or prepare a new preview.')
        ->assertDontSeeText('synthetic-private-source-and-identity');
});

it('preserves service authorization failures instead of masking them as planning validation', function (string $kind) {
    $batch = customerIdentityWorkspaceStage($this->admin);
    $exception = $kind === 'authorization' ? new AuthorizationException : new HttpException(403);
    $this->mock(CustomerIdentityPlanning::class)->shouldReceive('prepare')->once()->andThrow($exception);
    $this->actingAs($this->admin);
    Livewire::test('admin.customers.import-customers-legacy')->call('selectExistingBatch', $batch->id)
        ->set('proposedCustomerStatus', 'ACTIVE')->call('prepareIdentityPlan')->assertForbidden();
    expect(CustomerImportRun::count())->toBe(0);
})->with(['authorization', 'http']);

it('offers assessment and review controls without allowing migration-hold release', function () {
    $batch = customerIdentityWorkspaceStage($this->admin);
    $this->actingAs($this->admin);
    $component = Livewire::test('admin.customers.import-customers-legacy')->call('selectExistingBatch', $batch->id)
        ->assertSeeHtml('wire:submit="prepareIdentityPlan"')->assertSeeText('Proposed customer status')
        ->assertSeeText('Choose ACTIVE or INACTIVE')->assertSeeText('Source Status is service evidence')
        ->set('proposedCustomerStatus', 'ACTIVE')->call('prepareIdentityPlan')->assertHasNoErrors()
        ->assertSeeText('Prepare identity plan')->assertSeeText('Review identity plan')
        ->assertSeeText('Customer import is not enabled for this environment.')
        ->assertSeeText('Required for imported customers; cannot be released here.');
    $html = $component->html();
    expect(preg_match('/wire:(?:click|submit)="[^\"]*(?:releaseMigrationHold|releaseHold)/i', $html))->toBe(0)
        ->and(strip_tags($html))->not->toContain('Release migration hold');
});

it('writes only new audit batches rows plans and items while leaving all domain and binding tables untouched', function () {
    $batchModel = new CustomerImportBatch;
    $planModel = new CustomerImportRun;
    $auditTables = [
        $batchModel->getTable(), $batchModel->rows()->getRelated()->getTable(),
        $planModel->getTable(), $planModel->items()->getRelated()->getTable(), (new CustomerImportEvent)->getTable(),
    ];
    $tables = array_values(array_diff(Schema::getTableListing(schemaQualified: false), [
        ...$auditTables, 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'migrations',
    ]));
    $snapshot = fn () => collect($tables)->mapWithKeys(fn ($table) => [
        $table => DB::table($table)->get()->map(fn ($row) => (array) $row)
            ->sortBy(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->values()->all(),
    ])->all();
    $before = $snapshot();
    $mutations = [];
    DB::listen(function (QueryExecuted $query) use (&$mutations, $tables, $auditTables) {
        if (preg_match('/^\s*(insert\s+into|update|delete\s+from|truncate(?:\s+table)?)\s+["`]?([a-z_]+)["`]?/i', $query->sql, $match)
            && (in_array($match[2], $tables, true)
                || (in_array($match[2], $auditTables, true) && strtolower($match[1]) !== 'insert into'))) {
            $mutations[] = $query->sql;
        }
    });
    $this->actingAs($this->admin);
    $component = Livewire::test('admin.customers.import-customers-legacy')
        ->set('upload', customerIdentityWorkspaceUpload([[
            'CustomerID' => 'SYNTHETIC-A1-NO-DOMAIN-WRITES', 'Name' => 'Synthetic held identity', 'Phone' => '0700000001',
            'MeterNo' => '000009802', 'OpeningReading' => '41.4256', 'OpeningArrears' => '-20.00', 'Status' => 'ACTIVE',
        ]]))->call('stage')->assertHasNoErrors()
        ->set('proposedCustomerStatus', 'INACTIVE')->call('prepareIdentityPlan')->assertHasNoErrors();
    $plan = CustomerImportRun::query()->findOrFail($component->get('identityPlanId'));
    $planBefore = $plan->getRawOriginal();
    $itemsBefore = $plan->items()->orderBy('id')->get()->map(fn ($item) => $item->getRawOriginal())->all();

    $component->call('selectIdentityPlan', $plan->id)->call('gotoPage', 2, 'identityPage')
        ->set('categoryFilter', 'DEFERRED')->call('gotoPage', 2)->call('$refresh')
        ->call('downloadTemplate')->assertFileDownloaded('customer-import-template.csv')
        ->call('selectExistingBatch', $plan->batch_id)->assertSet('identityPlanId', null)
        ->call('selectIdentityPlan', $plan->id);

    expect($mutations)->toBe([])->and($snapshot())->toBe($before)
        ->and($plan->fresh()->getRawOriginal())->toBe($planBefore)
        ->and($plan->items()->orderBy('id')->get()->map(fn ($item) => $item->getRawOriginal())->all())->toBe($itemsBefore)
        ->and($plan->items()->sole()->identity_payload['migration_hold'])->toBeTrue();
});
