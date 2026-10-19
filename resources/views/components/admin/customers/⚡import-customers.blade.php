<?php

use App\Imports\Customers\CustomerIdentityExecution;
use App\Imports\Customers\CustomerIdentityExecutionGate;
use App\Imports\Customers\CustomerIdentityPlanning;
use App\Imports\Customers\CustomerImportPreview;
use App\Models\CustomerIdentityApproval;
use App\Models\CustomerIdentityOutcome;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportRun;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

new class extends Component
{
    use WithFileUploads, WithPagination;

    #[Locked]
    public ?string $batchId = null;

    #[Locked]
    public ?string $identityPlanId = null;

    public string $proposedCustomerStatus = '';

    public string $expectedHash = '';

    public string $approvalReason = '';

    public bool $identityAcknowledged = false;

    public $upload;

    public string $categoryFilter = '';

    public function boot(): void
    {
        $this->administrator();
    }

    public function stage(CustomerImportPreview $preview): void
    {
        $actor = $this->administrator();
        $this->resetValidation();
        $this->validate(['upload' => ['required', 'file']]);

        try {
            // File format, size and preview policy remain authoritative in the service.
            $batch = $preview->stage($this->upload, $actor);
        } catch (ValidationException|AuthorizationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            if ($exception instanceof HttpExceptionInterface && in_array($exception->getStatusCode(), [401, 403], true)) {
                throw $exception;
            }

            Log::warning('Customer import preview could not be staged.', [
                'exception_class' => $exception::class,
            ]);
            $this->addError('upload', 'Unable to prepare this preview. Please try again or contact support.');

            return;
        }

        $this->batchId = (string) $batch->getKey();
        if ($this->upload instanceof TemporaryUploadedFile) {
            $this->upload->delete();
            // Livewire deletes the payload but leaves its original-filename metadata sidecar.
            FileUploadConfiguration::storage()->delete(FileUploadConfiguration::path($this->upload->getFilename().'.json'));
        }
        $this->reset('upload', 'identityPlanId', 'proposedCustomerStatus');
        $this->resetIdentityExecutionConfirmation();
        $this->categoryFilter = '';
        $this->resetPage();
        $this->resetPage('identityPage');
    }

    public function selectExistingBatch(string $uuid): void
    {
        $this->administrator();
        abort_unless(Str::isUuid($uuid), 404);

        $batch = CustomerImportBatch::query()->findOrFail($uuid);

        $this->batchId = (string) $batch->getKey();
        $this->reset('identityPlanId', 'proposedCustomerStatus');
        $this->resetIdentityExecutionConfirmation();
        $this->categoryFilter = '';
        $this->resetPage();
        $this->resetPage('identityPage');
        $this->resetValidation();
    }

    public function prepareIdentityPlan(CustomerIdentityPlanning $planning): void
    {
        $actor = $this->administrator();
        $this->resetValidation(['identity_plan', 'proposedCustomerStatus']);

        if ($this->batchId === null) {
            $this->addError('identity_plan', 'Select a saved preview batch before preparing an identity plan.');

            return;
        }

        abort_unless(Str::isUuid($this->batchId), 404);
        $batch = CustomerImportBatch::query()->findOrFail($this->batchId);
        $this->validate(['proposedCustomerStatus' => ['required', Rule::in(['ACTIVE', 'INACTIVE'])]]);

        try {
            $plan = $planning->prepare($batch, $actor, $this->proposedCustomerStatus);
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (ValidationException) {
            $this->addError('identity_plan', 'This preview cannot be planned. Review its saved evidence or prepare a new preview.');

            return;
        } catch (\Throwable $exception) {
            if ($exception instanceof HttpExceptionInterface && in_array($exception->getStatusCode(), [401, 403], true)) {
                throw $exception;
            }

            Log::warning('Customer identity plan could not be prepared.', [
                'exception_class' => $exception::class,
            ]);
            $this->addError('identity_plan', 'Unable to prepare this identity plan. Please try again or contact support.');

            return;
        }

        $this->identityPlanId = (string) $plan->getKey();
        $this->resetIdentityExecutionConfirmation();
        $this->resetPage('identityPage');
    }

    public function selectIdentityPlan(string $uuid): void
    {
        $this->administrator();
        abort_unless($this->batchId !== null && Str::isUuid($this->batchId) && Str::isUuid($uuid), 404);

        $plan = CustomerImportRun::query()->where('batch_id', $this->batchId)
            ->where('stage', 'IDENTITY')->findOrFail($uuid);

        $this->identityPlanId = (string) $plan->getKey();
        $this->resetIdentityExecutionConfirmation();
        $this->resetPage('identityPage');
        $this->resetValidation('identity_plan');
    }

    public function approveIdentityPlan(): void
    {
        $actor = $this->administrator();
        abort_unless($this->identityExecutionAvailable(), 403);
        $plan = $this->selectedIdentityExecutionPlan();
        $this->resetValidation('identity_execution');
        $this->validate([
            'expectedHash' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/', Rule::in([$plan->plan_hash])],
            'approvalReason' => ['required', 'string', 'max:1000'],
            'identityAcknowledged' => ['accepted'],
        ]);

        try {
            app(CustomerIdentityExecution::class)->approve($plan, $actor, $this->expectedHash, $this->approvalReason, $this->identityAcknowledged);
        } catch (\Throwable $exception) {
            $this->reportIdentityExecutionFailure($exception);
            $this->addError('identity_execution', 'Unable to complete this identity action. Review the saved plan and approval, then try again or contact support.');

            return;
        }

        $this->resetIdentityExecutionConfirmation();
    }

    public function executeIdentityChunk(): void
    {
        $actor = $this->administrator();
        abort_unless($this->identityExecutionAvailable(), 403);
        $plan = $this->selectedIdentityExecutionPlan();
        $this->resetValidation('identity_execution');

        try {
            $approval = $this->currentIdentityApproval($plan);
            if ($approval === null) {
                $this->addError('identity_execution', 'This saved plan has no current matching approval. Review and approve this exact plan before executing a chunk.');

                return;
            }

            // One explicit request, one bounded chunk; the service revalidates all evidence and authority.
            app(CustomerIdentityExecution::class)->execute($approval, $actor, 25);
        } catch (\Throwable $exception) {
            $this->reportIdentityExecutionFailure($exception);
            $this->addError('identity_execution', 'Unable to complete this identity action. Review the saved plan and approval, then try again or contact support.');
        }
    }

    public function updatedCategoryFilter(): void
    {
        $this->administrator();
        $this->resetPage();
        $this->resetValidation('categoryFilter');

        if (! in_array($this->categoryFilter, ['', ...CustomerImportPreview::CATEGORIES], true)) {
            $this->categoryFilter = '';
            $this->addError('categoryFilter', 'Choose one of the available preview categories.');
        }
    }

    public function downloadTemplate(): StreamedResponse
    {
        $this->administrator();

        return response()->streamDownload(static function (): void {
            $output = fopen('php://output', 'wb');
            fputcsv($output, [
                'CustomerID', 'Name', 'MeterNo', 'Phone', 'Zone', 'Address',
                'ConnectionDate', 'OpeningReading', 'OpeningArrears', 'Status',
                'DisconnectedDate', 'DisconnectedReason', 'ReconnectedDate',
                'DisconnectedBy', 'DisconnectedNote',
            ], ',', '"', '');
            fclose($output);
        }, 'customer-import-template.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function with(): array
    {
        $this->administrator();

        $batch = null;
        if ($this->batchId !== null) {
            abort_unless(Str::isUuid($this->batchId), 404);
            $batch = CustomerImportBatch::query()->findOrFail($this->batchId);
        }

        $identityPlan = null;
        if ($this->identityPlanId !== null) {
            abort_unless($batch !== null && Str::isUuid($this->identityPlanId), 404);
            $identityPlan = CustomerImportRun::query()->where('batch_id', $batch->id)
                ->where('stage', 'IDENTITY')->findOrFail($this->identityPlanId);
        }

        $filter = in_array($this->categoryFilter, CustomerImportPreview::CATEGORIES, true)
            ? $this->categoryFilter : '';
        $maxFileKb = config('customer-imports.max_file_kb', 5120);

        return [
            ...$this->identityExecutionReview($identityPlan),
            'batch' => $batch,
            'rows' => $batch?->rows()
                ->when($filter !== '', fn ($query) => $query->where('category', $filter))
                ->orderBy('source_row')->orderBy('id')->paginate(25),
            // All active administrators may review batch metadata, regardless of creator.
            'recentBatches' => CustomerImportBatch::query()
                ->select(['id', 'created_by', 'source_name', 'source_type', 'status', 'created_at'])
                ->latest()->orderByDesc('id')->limit(10)->get(),
            'identityPlan' => $identityPlan,
            'identityItems' => $identityPlan?->items()->orderBy('source_row')->orderBy('id')
                ->paginate(25, ['*'], 'identityPage'),
            'recentPlans' => $batch === null ? collect() : CustomerImportRun::query()
                ->where('batch_id', $batch->id)->where('stage', 'IDENTITY')
                ->select(['id', 'batch_id', 'created_by', 'status', 'policy_version', 'plan_hash', 'proposed_customer_status', 'created_at'])
                ->latest()->orderByDesc('id')->limit(10)->get(),
            'identityPolicyVersion' => CustomerIdentityPlanning::POLICY_VERSION,
            'categories' => CustomerImportPreview::CATEGORIES,
            'policyVersion' => CustomerImportPreview::POLICY_VERSION,
            'maxUploadMiB' => (is_int($maxFileKb) && $maxFileKb > 0 ? $maxFileKb : 5120) / 1024,
        ];
    }

    private function identityExecutionAvailable(): bool
    {
        return class_exists(CustomerIdentityExecutionGate::class) && CustomerIdentityExecutionGate::available();
    }

    private function selectedIdentityExecutionPlan(): CustomerImportRun
    {
        abort_unless($this->batchId !== null && Str::isUuid($this->batchId)
            && $this->identityPlanId !== null && Str::isUuid($this->identityPlanId), 404);

        return CustomerImportRun::query()->where('batch_id', $this->batchId)
            ->where('stage', 'IDENTITY')->findOrFail($this->identityPlanId);
    }

    private function currentIdentityApproval(CustomerImportRun $plan): ?CustomerIdentityApproval
    {
        // Approval identity is never browser state. Re-resolve it for this exact saved plan/hash.
        return CustomerIdentityApproval::query()->where('run_id', $plan->id)->where('plan_hash', $plan->plan_hash)
            ->where('acknowledged', true)
            ->where('approved_at', '<=', now()->format('Y-m-d H:i:sP'))
            ->where('expires_at', '>', now()->format('Y-m-d H:i:sP'))
            ->orderByDesc('approved_at')->orderByDesc('id')->first();
    }

    private function resetIdentityExecutionConfirmation(): void
    {
        $this->reset('expectedHash', 'approvalReason', 'identityAcknowledged');
        $this->resetValidation(['identity_execution', 'expectedHash', 'approvalReason', 'identityAcknowledged']);
        $this->resetPage('identityOutcomePage');
    }

    private function reportIdentityExecutionFailure(\Throwable $exception): void
    {
        if ($exception instanceof AuthorizationException
            || ($exception instanceof HttpExceptionInterface && in_array($exception->getStatusCode(), [401, 403], true))) {
            throw $exception;
        }

        if (! $exception instanceof ValidationException) {
            Log::warning('Customer identity execution could not be completed.', ['exception_class' => $exception::class]);
        }
    }

    private function identityExecutionReview(?CustomerImportRun $plan): array
    {
        $review = [
            'identityExecutionAvailable' => $this->identityExecutionAvailable(),
            'identityApproval' => null,
            'identityExecutionSummary' => null,
            'identityOutcomes' => null,
            'identityExecutionReviewUnavailable' => false,
        ];
        if ($plan === null) {
            return $review;
        }

        // Keep A.1 review usable while the separate execution backend is not installed.
        if (! class_exists(CustomerIdentityExecution::class) || ! class_exists(CustomerIdentityApproval::class)
            || ! class_exists(CustomerIdentityOutcome::class)) {
            $review['identityExecutionReviewUnavailable'] = true;

            return $review;
        }

        try {
            // Read-only evidence is deliberately independent of the execution gate.
            $review['identityExecutionSummary'] = app(CustomerIdentityExecution::class)->summary($plan);
            $review['identityOutcomes'] = CustomerIdentityOutcome::query()->where('run_id', $plan->id)
                ->orderBy('run_item_id')->orderBy('id')->paginate(25, ['*'], 'identityOutcomePage');
            $review['identityApproval'] = $this->currentIdentityApproval($plan);
        } catch (\Throwable $exception) {
            $this->reportIdentityExecutionFailure($exception);
            $review['identityExecutionReviewUnavailable'] = true;
        }

        return $review;
    }

    private function administrator(): User
    {
        return CustomerImportPreview::assertAdministrator(Auth::user()?->fresh());
    }
};
?>

<div class="space-y-6">
    @php
        $categoryLabels = [
            'READY' => 'Ready — staged identity only',
            'DEFERRED' => 'Deferred — verification required',
            'CONFLICT' => 'Conflict — review required',
            'IDENTICAL_RETRY' => 'Identical retry — previous identical preview',
        ];
        $categoryColors = ['READY' => 'green', 'DEFERRED' => 'amber', 'CONFLICT' => 'red', 'IDENTICAL_RETRY' => 'zinc'];
        $identityLabels = ['READY' => 'Ready — data-eligible candidate', 'REVIEW_REQUIRED' => 'Review required', 'BLOCKED' => 'Blocked'];
        $identityColors = ['READY' => 'green', 'REVIEW_REQUIRED' => 'amber', 'BLOCKED' => 'red'];
        $executionCountLabels = ['total' => 'Total plan items', 'created' => 'Created — held identities', 'identical_retry' => 'Identical retry', 'conflict' => 'Conflict', 'skipped' => 'Skipped', 'pending' => 'Pending'];
        $executionOutcomeLabels = ['CREATED' => 'Created — migration hold retained', 'IDENTICAL_RETRY' => 'Identical retry — no duplicate identity', 'CONFLICT' => 'Conflict — review required', 'SKIPPED' => 'Skipped — not applied'];
        $executionCodeLabels = [
            'CREATED' => 'A customer identity was created with its migration hold retained.',
            'IDENTICAL_RETRY' => 'An identical saved identity was already applied; no duplicate was created.',
            'CONFLICT' => 'The live identity check found a conflict. Review is required.',
            'BINDING_CONFLICT' => 'The identity binding requires review. No replacement identity was created.',
            'SKIPPED' => 'This identity was skipped. No service or financial records were applied.',
            'IDENTITY_NOT_READY' => 'This identity was skipped. Its saved classification requires a new reviewed plan.',
            'ALREADY_IMPORTED' => 'An identical bound identity already exists. No duplicate or customer update was made.',
            'EXISTING_CUSTOMER_ID' => 'An unbound existing customer has this legacy ID. No customer was adopted or overwritten.',
            'POSSIBLE_CUSTOMER_MATCH' => 'A possible name and phone match needs manual review. No customers were merged.',
            'DRIFT_REVIEW' => 'The bound customer changed after import. No identity or hold was restored.',
        ];
    @endphp

    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl">Import customers</flux:heading>
            <flux:text class="mt-2">Phase 1 · Upload, validate and review an immutable customer preview. Nothing is imported into operational records.</flux:text>
        </div>
        <flux:button :href="route('admin.customers.index')" wire:navigate>Manage customers</flux:button>
    </div>

    <section aria-labelledby="import-phase-notice" class="space-y-2 rounded-xl border border-amber-300 bg-amber-50 p-5 text-amber-950 dark:bg-amber-950 dark:text-amber-100">
        <h2 id="import-phase-notice" class="font-semibold">Operational and financial import not available in Phase 1</h2>
        <p class="text-sm">This workspace only stores preview audit batches and rows. It does not create or change customers, connections, meters, installations, readings, status events, bills, payments, fees, allocations or balances.</p>
        <p class="text-sm">Finance is excluded: OpeningArrears is unverified source evidence, not an approved opening balance. OpeningReading is also unverified and must not be treated as an installation or billing baseline. Most workbook rows will be deferred until their operational baseline is verified.</p>
        <p class="text-sm">Ready means staged identity only, not permission to import. Identical retry means a previous identical preview, <strong>not already imported</strong>.</p>
    </section>

    <section aria-labelledby="identity-stage-notice" class="space-y-2 rounded-xl border border-amber-300 bg-amber-50 p-5 text-amber-950 dark:bg-amber-950 dark:text-amber-100">
        <h2 id="identity-stage-notice" class="font-semibold">Stage A.1: identity assessment and planning only; no identities created; holds cannot be released</h2>
        <p class="text-sm">An identity plan is immutable audit evidence, not approval or an import. Ready means a data-eligible candidate only. Every planned future customer has migration_hold=true; billing remains locked.</p>
        <p class="text-sm">Database checks are a captured snapshot, not a reservation. Identity readiness is separate from the original Phase 1 service snapshot category: a duplicate meter can remain CONFLICT while distinct identities are READY. The saved Phase 1 rows and diagnostics are not changed.</p>
    </section>

    <section aria-labelledby="identity-execution-gate" class="space-y-2 rounded-xl border border-amber-300 bg-amber-50 p-5 text-amber-950 dark:bg-amber-950 dark:text-amber-100">
        <h2 id="identity-execution-gate" class="font-semibold">Stage A.2a · testing-only identity execution</h2>
        <p class="text-sm">The Phase 1 and Stage A.1 notices describe preview and planning evidence. This separate A.2a notice reports the actual server execution gate for this request.</p>
        @if ($identityExecutionAvailable)
            <p role="status" class="text-sm font-medium">The testing-only identity execution gate is open for this request. No plan is approved automatically.</p>
        @else
            <p role="status" class="text-sm font-medium">Stage A.2a is locked. Identity execution is testing-only and disabled by default. Approval and execution controls are absent unless the server explicitly allows execution in testing.</p>
        @endif
        <p class="text-sm">Saved execution summaries and outcomes remain read-only and reviewable while locked. Identity execution retains migration_hold=true; holds cannot be released here. Connections, meters, readings, service history, billing, balances and all financial records remain excluded.</p>
        @error('identity_execution')<p role="alert" class="text-sm text-red-600">{{ $message }}</p>@enderror
    </section>

    <form wire:submit="stage" x-data="{ uploading: false }"
        x-on:livewire-upload-start="uploading = true"
        x-on:livewire-upload-finish="uploading = false"
        x-on:livewire-upload-error="uploading = false"
        x-on:livewire-upload-cancel="uploading = false"
        class="space-y-4 rounded-xl border p-5">
        <flux:heading size="lg">Prepare a preview</flux:heading>
        <flux:text>Choose a frozen .xlsx workbook (Customers worksheet) or a .csv customer export. Maximum upload: {{ $maxUploadMiB }} MiB. The preview service enforces file and row limits.</flux:text>
        <flux:input type="file" wire:model="upload" accept=".xlsx,.csv" label="Customer workbook or CSV" wire:loading.attr="disabled" />
        <div class="flex flex-wrap gap-3">
            <flux:button type="submit" variant="primary" x-bind:disabled="uploading" wire:loading.attr="disabled">Prepare preview</flux:button>
            <flux:button type="button" wire:click="downloadTemplate" wire:loading.attr="disabled">Download blank CSV template</flux:button>
        </div>
        <p x-cloak x-show="uploading" role="status" aria-live="polite" class="text-sm">Uploading file. Please wait before preparing the preview.</p>
        <p wire:loading wire:target="stage,selectExistingBatch" role="status" aria-live="polite" class="text-sm">Preparing or loading preview. No operational or financial import will run.</p>
    </form>

    <section aria-labelledby="recent-import-batches" class="space-y-4 rounded-xl border p-5">
        <div>
            <flux:heading id="recent-import-batches" size="lg">Recent preview batches</flux:heading>
            <flux:text class="mt-1">The latest 10 batches, visible to all active administrators. Selecting one only loads its saved preview.</flux:text>
        </div>
        <ul class="divide-y">
            @forelse ($recentBatches as $recent)
                <li wire:key="recent-import-{{ $recent->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3">
                    <div class="min-w-0 space-y-1">
                        <p class="break-all font-medium">{{ $recent->source_name }}</p>
                        <p class="text-sm text-zinc-500">{{ $recent->status }} · {{ $recent->source_type }} · Administrator #{{ $recent->created_by }} · {{ $recent->created_at?->format('j M Y H:i:s T') ?? '—' }}</p>
                    </div>
                    <flux:button type="button" size="sm" wire:click="selectExistingBatch('{{ $recent->id }}')" wire:loading.attr="disabled" aria-pressed="{{ $batchId === (string) $recent->id ? 'true' : 'false' }}">Review preview</flux:button>
                </li>
            @empty
                <li class="py-3 text-sm text-zinc-500">No preview batches yet.</li>
            @endforelse
        </ul>
    </section>

    @if ($batch)
        <section aria-labelledby="selected-import-batch" class="space-y-5 rounded-xl border p-5">
            <div>
                <flux:heading id="selected-import-batch" size="lg">Saved preview</flux:heading>
                <flux:text class="mt-1">The source and policy below identify this immutable preview. Upload a new file to create another batch.</flux:text>
            </div>
            @if ($batch->status === 'FAILED')
                <div role="alert" class="space-y-1 rounded-lg border border-red-300 p-4 text-red-700 dark:text-red-300">
                    <p class="font-medium">Preview failed. No operational or financial records were imported.</p>
                    <p>Check the upload format and prepare a new preview. Error code: {{ $batch->error_code ?? 'PREVIEW_FAILED' }}.</p>
                </div>
            @endif
            <dl class="grid gap-4 text-sm sm:grid-cols-2">
                <div><dt class="font-medium">Source filename</dt><dd class="break-all">{{ $batch->source_name }}</dd></div>
                <div><dt class="font-medium">Source type / preview status</dt><dd>{{ $batch->source_type }} / {{ $batch->status }}</dd></div>
                <div><dt class="font-medium">Batch UUID</dt><dd class="break-all font-mono">{{ $batch->id }}</dd></div>
                <div><dt class="font-medium">Created by / timestamp</dt><dd>Administrator #{{ $batch->created_by }} · {{ $batch->created_at?->format('j M Y H:i:s T') ?? '—' }}</dd></div>
                <div><dt class="font-medium">Source checksum (SHA-256)</dt><dd class="break-all font-mono">{{ $batch->source_checksum }}</dd></div>
                <div><dt class="font-medium">Preview policy version</dt><dd>{{ $batch->policy_version }} · Current policy: {{ $policyVersion }}</dd></div>
            </dl>
            <dl class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                <div class="rounded-lg border p-3"><dt class="text-sm">Total source rows</dt><dd class="mt-1 text-xl font-semibold">{{ number_format($batch->summary['total'] ?? 0) }}</dd></div>
                @foreach ($categories as $category)
                    <div class="rounded-lg border p-3"><dt class="text-sm">{{ $categoryLabels[$category] }}</dt><dd class="mt-1 text-xl font-semibold">{{ number_format($batch->summary[strtolower($category)] ?? 0) }}</dd></div>
                @endforeach
            </dl>
        </section>

        <section aria-labelledby="import-preview-rows" class="overflow-hidden rounded-xl border">
            <div class="space-y-4 border-b p-5">
                <div>
                    <flux:heading id="import-preview-rows" size="lg">Preview rows</flux:heading>
                    <flux:text class="mt-1">Identifiers below are source evidence. Expand a row to compare all retained source fields with all normalized preview fields; neither is applied to operational records.</flux:text>
                </div>
                <div class="flex flex-wrap items-end justify-between gap-4">
                    <flux:select wire:model.live="categoryFilter" label="Preview category" class="max-w-sm" wire:loading.attr="disabled">
                        <flux:select.option value="">All categories</flux:select.option>
                        @foreach ($categories as $category)
                            <flux:select.option :value="$category">{{ $categoryLabels[$category] }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <p role="status" aria-live="polite" class="text-sm text-zinc-500">Showing {{ $rows->firstItem() ?? 0 }}–{{ $rows->lastItem() ?? 0 }} of {{ number_format($rows->total()) }} matching rows · 25 per page</p>
                </div>
                @error('categoryFilter')<p role="alert" class="text-sm text-red-600">{{ $message }}</p>@enderror
                <p wire:loading wire:target="categoryFilter,gotoPage,nextPage,previousPage" role="status" aria-live="polite" class="text-sm">Loading preview rows…</p>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full text-left text-sm">
                    <caption class="sr-only">Saved customer preview rows and diagnostics. Source readings and arrears are unverified; finance is excluded.</caption>
                    <thead class="bg-zinc-50 dark:bg-zinc-800">
                        <tr>
                            <th scope="col" class="p-4">Source row</th>
                            <th scope="col" class="p-4">Legacy ID / name</th>
                            <th scope="col" class="p-4">Phone / meter</th>
                            <th scope="col" class="p-4">Preview category</th>
                            <th scope="col" class="p-4">All diagnostics / evidence</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        @forelse ($rows as $row)
                            @php($source = $row->source_values ?? [])
                            <tr wire:key="import-row-{{ $batch->id }}-{{ $row->id }}" class="align-top">
                                <th scope="row" class="p-4 font-medium">{{ $row->source_row }}</th>
                                <td class="max-w-xs break-words p-4"><p class="font-mono">{{ $source['CustomerID'] ?? '—' }}</p><p class="mt-1">{{ $source['Name'] ?? '—' }}</p></td>
                                <td class="max-w-xs break-words p-4"><p>Phone: {{ $source['Phone'] ?? '—' }}</p><p class="mt-1">Meter: {{ $source['MeterNo'] ?? '—' }}</p></td>
                                <td class="p-4"><flux:badge :color="$categoryColors[$row->category]">{{ $categoryLabels[$row->category] }}</flux:badge></td>
                                <td class="min-w-80 space-y-3 p-4">
                                    <ul class="space-y-2">
                                        @forelse ($row->issues ?? [] as $issue)
                                            <li class="break-words"><span class="font-medium">{{ $issue['severity'] ?? 'notice' }} · {{ $issue['code'] ?? '' }}{{ filled($issue['field'] ?? null) ? ' · '.$issue['field'] : '' }}</span><p>{{ $issue['message'] ?? '' }}</p></li>
                                        @empty
                                            <li>No row diagnostics. This is still a preview, not an executed import.</li>
                                        @endforelse
                                    </ul>
                                    <details class="rounded-lg border p-3">
                                        <summary class="cursor-pointer font-medium">Source vs normalized · all fields</summary>
                                        <div class="mt-3 space-y-3">
                                            <p>Source OpeningReading and OpeningArrears are unverified evidence only. No baseline or financial balance is approved by this preview.</p>
                                            <div><h3 class="font-medium">Source values (unverified)</h3><pre class="mt-1 max-w-xl whitespace-pre-wrap break-words text-xs">{{ json_encode($source, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) }}</pre></div>
                                            <div><h3 class="font-medium">Normalized preview values (not applied)</h3><pre class="mt-1 max-w-xl whitespace-pre-wrap break-words text-xs">{{ json_encode($row->normalized_values ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) }}</pre></div>
                                            <p class="break-all text-xs">Row fingerprint: {{ $row->fingerprint }}</p>
                                        </div>
                                    </details>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="p-6 text-center text-zinc-500">No preview rows match this category.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="border-t p-5">{{ $rows->links() }}</div>
        </section>

        <section aria-labelledby="identity-planning" class="space-y-5 rounded-xl border p-5">
            <div>
                <flux:heading id="identity-planning" size="lg">Identity assessment and planning</flux:heading>
                <flux:text class="mt-1">Prepare a saved identity-only plan for this batch. No customers, bindings, service records or financial records are created or changed. Current identity policy: {{ $identityPolicyVersion }}.</flux:text>
            </div>
            <form wire:submit="prepareIdentityPlan" class="space-y-4">
                <flux:select wire:model="proposedCustomerStatus" label="Proposed customer status" class="max-w-sm" required wire:loading.attr="disabled">
                    <flux:select.option value="">Choose ACTIVE or INACTIVE</flux:select.option>
                    <flux:select.option value="ACTIVE">ACTIVE</flux:select.option>
                    <flux:select.option value="INACTIVE">INACTIVE</flux:select.option>
                </flux:select>
                <p class="text-sm text-zinc-500">Choose explicitly before preparing each plan. Source Status is service evidence and never determines customer status. This selection does not change any customer.</p>
                @error('identity_plan')<p role="alert" class="text-sm text-red-600">{{ $message }}</p>@enderror
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled">Prepare identity plan</flux:button>
                <p wire:loading wire:target="prepareIdentityPlan,selectIdentityPlan" role="status" aria-live="polite" class="text-sm">Preparing or loading an identity assessment only. No identities will be created.</p>
            </form>
            <div class="space-y-3 border-t pt-5">
                <flux:heading id="recent-identity-plans" size="lg">Recent identity plans</flux:heading>
                <flux:text>The latest 10 plans for this batch only. Reviewing a plan does not approve it or change its saved proposed status.</flux:text>
                <ul aria-labelledby="recent-identity-plans" class="divide-y">
                    @forelse ($recentPlans as $recentPlan)
                        <li wire:key="recent-identity-plan-{{ $recentPlan->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3">
                            <div class="min-w-0 space-y-1">
                                <p class="break-all font-mono">{{ $recentPlan->id }}</p>
                                <p class="text-sm text-zinc-500">{{ $recentPlan->status }} · Proposed status: {{ $recentPlan->proposed_customer_status }} · {{ $recentPlan->policy_version }} · Administrator #{{ $recentPlan->created_by }} · {{ $recentPlan->created_at?->format('j M Y H:i:s T') ?? '—' }}</p>
                            </div>
                            <flux:button type="button" size="sm" wire:click="selectIdentityPlan('{{ $recentPlan->id }}')" wire:loading.attr="disabled" aria-pressed="{{ $identityPlanId === (string) $recentPlan->id ? 'true' : 'false' }}">Review identity plan</flux:button>
                        </li>
                    @empty
                        <li class="py-3 text-sm text-zinc-500">No saved identity plans for this batch.</li>
                    @endforelse
                </ul>
            </div>
        </section>

        @if ($identityPlan)
            <section aria-labelledby="selected-identity-plan" class="space-y-5 rounded-xl border p-5">
                <div>
                    <flux:heading id="selected-identity-plan" size="lg">Saved identity plan</flux:heading>
                    <flux:text class="mt-1">Ready is data eligibility, not approval. This immutable plan records database checks at its creation time, not a reservation or permission to create an identity. Execution is not available in Stage A.1.</flux:text>
                </div>
                <dl class="grid gap-4 text-sm sm:grid-cols-2">
                    <div><dt class="font-medium">Plan UUID</dt><dd class="break-all font-mono">{{ $identityPlan->id }}</dd></div>
                    <div><dt class="font-medium">Stage / plan status</dt><dd>{{ $identityPlan->stage }} / {{ $identityPlan->status }}</dd></div>
                    <div><dt class="font-medium">Plan hash (SHA-256)</dt><dd class="break-all font-mono">{{ $identityPlan->plan_hash }}</dd></div>
                    <div><dt class="font-medium">Identity policy version</dt><dd>{{ $identityPlan->policy_version }} · Current policy: {{ $identityPolicyVersion }}</dd></div>
                    <div><dt class="font-medium">Plan created by / timestamp</dt><dd>Administrator #{{ $identityPlan->created_by }} · {{ $identityPlan->created_at?->format('j M Y H:i:s T') ?? '—' }}</dd></div>
                    <div><dt class="font-medium">Saved proposed customer status</dt><dd>{{ $identityPlan->proposed_customer_status }}</dd></div>
                    <div><dt class="font-medium">Source system</dt><dd>{{ $identityPlan->source_system }}</dd></div>
                    <div><dt class="font-medium">Plan source checksum (SHA-256)</dt><dd class="break-all font-mono">{{ $identityPlan->source_checksum }}</dd></div>
                    <div><dt class="font-medium">Source manifest hash (SHA-256)</dt><dd class="break-all font-mono">{{ $identityPlan->source_manifest_hash }}</dd></div>
                    <div><dt class="font-medium">Database checks</dt><dd>{{ $identityPlan->database_checked ? 'Snapshot captured — not a reservation' : 'Not captured' }}</dd></div>
                    <div><dt class="font-medium">Execution enabled</dt><dd>{{ $identityPlan->execution_enabled ? 'true' : 'false' }} · No execution action is available.</dd></div>
                    <div><dt class="font-medium">Future customer migration hold</dt><dd>true · Cannot be released in Stage A.1.</dd></div>
                </dl>
                <dl class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                    <div class="rounded-lg border p-3"><dt class="text-sm">Total assessed identities</dt><dd class="mt-1 text-xl font-semibold">{{ number_format($identityPlan->summary['total'] ?? 0) }}</dd></div>
                    <div class="rounded-lg border p-3"><dt class="text-sm">Ready — data-eligible candidates, not approvals</dt><dd class="mt-1 text-xl font-semibold">{{ number_format($identityPlan->summary['ready'] ?? 0) }}</dd></div>
                    <div class="rounded-lg border p-3"><dt class="text-sm">Review required</dt><dd class="mt-1 text-xl font-semibold">{{ number_format($identityPlan->summary['review_required'] ?? 0) }}</dd></div>
                    <div class="rounded-lg border p-3"><dt class="text-sm">Blocked</dt><dd class="mt-1 text-xl font-semibold">{{ number_format($identityPlan->summary['blocked'] ?? 0) }}</dd></div>
                    <div class="rounded-lg border p-3"><dt class="text-sm">Source-ready identity evidence</dt><dd class="mt-1 text-xl font-semibold">{{ number_format($identityPlan->summary['source_ready'] ?? 0) }}</dd></div>
                </dl>
            </section>

            <section aria-labelledby="identity-plan-items" class="overflow-hidden rounded-xl border">
                <div class="space-y-3 border-b p-5">
                    <flux:heading id="identity-plan-items" size="lg">Identity readiness</flux:heading>
                    <flux:text>Identity candidates below come from this saved plan, not browser-supplied payloads. The service snapshot category remains original Phase 1 evidence. Billing is locked for every row.</flux:text>
                    <p role="status" aria-live="polite" class="text-sm text-zinc-500">Showing {{ $identityItems->firstItem() ?? 0 }}–{{ $identityItems->lastItem() ?? 0 }} of {{ number_format($identityItems->total()) }} assessed identities · 25 per page</p>
                    <p wire:loading wire:target="gotoPage,nextPage,previousPage" role="status" aria-live="polite" class="text-sm">Loading saved identity assessments…</p>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full text-left text-sm">
                        <caption class="sr-only">Identity planning only: readiness is not approval, all future customers remain on migration hold, service evidence is unchanged and billing is locked.</caption>
                        <thead class="bg-zinc-50 dark:bg-zinc-800">
                            <tr>
                                <th scope="col" class="p-4">Source row</th>
                                <th scope="col" class="p-4">Legacy ID / identity</th>
                                <th scope="col" class="p-4">Identity readiness</th>
                                <th scope="col" class="p-4">Service snapshot category</th>
                                <th scope="col" class="p-4">Planned status / hold</th>
                                <th scope="col" class="p-4">Billing</th>
                                <th scope="col" class="p-4">Identity diagnostics</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            @forelse ($identityItems as $item)
                                @php($identityPayload = $item->identity_payload ?? [])
                                <tr wire:key="identity-item-{{ $identityPlan->id }}-{{ $item->id }}" class="align-top">
                                    <th scope="row" class="p-4 font-medium">{{ $item->source_row }}</th>
                                    <td class="max-w-xs break-words p-4"><p class="font-mono">{{ $identityPayload['CustomerID'] ?? $item->legacy_customer_id ?? '—' }}</p><p class="mt-1">{{ $identityPayload['Name'] ?? '—' }}</p><p class="mt-1">Phone: {{ $identityPayload['Phone'] ?? '—' }}</p></td>
                                    <td class="p-4"><flux:badge :color="$identityColors[$item->identity_readiness] ?? 'zinc'">{{ $item->identity_readiness }} · {{ $identityLabels[$item->identity_readiness] ?? 'Unrecognized assessment — review required' }}</flux:badge></td>
                                    <td class="p-4">{{ $item->service_category }} · {{ $categoryLabels[$item->service_category] ?? 'Original Phase 1 evidence' }}</td>
                                    <td class="min-w-48 space-y-2 p-4"><p>{{ $identityPayload['customer_status'] ?? '—' }}</p><p>Migration hold: {{ ($identityPayload['migration_hold'] ?? null) === true ? 'true' : 'Not confirmed' }}</p><p>Cannot be released in Stage A.1.</p></td>
                                    <td class="min-w-40 space-y-2 p-4"><p class="font-medium">Locked</p><p>Execution: {{ $item->execution_state }}</p></td>
                                    <td class="min-w-80 p-4">
                                        <ul class="space-y-2">
                                            @forelse ($item->issues ?? [] as $identityIssue)
                                                <li class="break-words"><span class="font-medium">{{ $identityIssue['severity'] ?? 'notice' }} · {{ $identityIssue['code'] ?? '' }}{{ filled($identityIssue['field'] ?? null) ? ' · '.$identityIssue['field'] : '' }}</span><p>{{ $identityIssue['message'] ?? '' }}</p></li>
                                            @empty
                                                <li>No identity diagnostics. Readiness is not approval; no identity has been created.</li>
                                            @endforelse
                                        </ul>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="p-6 text-center text-zinc-500">No identity assessments on this plan page.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="border-t p-5">{{ $identityItems->links() }}</div>
            </section>

            <section aria-labelledby="identity-execution-review" wire:key="identity-execution-{{ $identityPlan->id }}" class="space-y-5 rounded-xl border p-5">
                <div class="space-y-2">
                    <flux:heading id="identity-execution-review" size="lg">Identity execution review · Stage A.2a</flux:heading>
                    <flux:text>These counts and outcomes are loaded from the server for this saved plan only, including after a reload. Pending items require another explicit chunk request; there are no automatic loops, jobs or background execution.</flux:text>
                </div>
                @if ($identityExecutionReviewUnavailable)
                    <p role="alert" class="text-sm">Execution review is unavailable. Saved planning and Phase 1 evidence remain available. Reload or contact support.</p>
                @else
                    <dl class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        @foreach ($executionCountLabels as $countKey => $countLabel)
                            <div class="rounded-lg border p-3"><dt class="text-sm">{{ $countLabel }}</dt><dd class="mt-1 text-xl font-semibold">{{ number_format((int) ($identityExecutionSummary[$countKey] ?? 0)) }}</dd></div>
                        @endforeach
                    </dl>
                    @if ($identityApproval)
                        <dl class="grid gap-4 text-sm sm:grid-cols-2">
                            <div><dt class="font-medium">Current matching approval UUID</dt><dd class="break-all font-mono">{{ $identityApproval->id }}</dd></div>
                            <div><dt class="font-medium">Approval plan hash</dt><dd class="break-all font-mono">{{ $identityApproval->plan_hash }}</dd></div>
                            <div><dt class="font-medium">Approval administrator / execution policy</dt><dd>Administrator #{{ $identityApproval->approved_by }} · {{ $identityApproval->execution_policy_version }}</dd></div>
                            <div><dt class="font-medium">Approved / expires</dt><dd>{{ $identityApproval->approved_at?->format('j M Y H:i:s T') ?? '—' }} / {{ $identityApproval->expires_at?->format('j M Y H:i:s T') ?? '—' }}</dd></div>
                        </dl>
                    @else
                        <p class="text-sm">No current matching approval for this exact plan hash. Expired approvals cannot execute another chunk.</p>
                    @endif
                    @if ($identityExecutionAvailable)
                        <form wire:submit="approveIdentityPlan" class="space-y-4 border-t pt-5">
                            <flux:input wire:model="expectedHash" label="Type the exact saved plan hash (SHA-256)" maxlength="64" autocomplete="off" spellcheck="false" required wire:loading.attr="disabled" />
                            <flux:textarea wire:model="approvalReason" label="Identity approval reason (maximum 1,000 characters)" rows="3" maxlength="1000" required wire:loading.attr="disabled" />
                            <flux:checkbox wire:model="identityAcknowledged" label="I acknowledge identity-only execution, retained migration holds and locked billing, all saved warnings, and the exclusion of every service and financial field." wire:loading.attr="disabled" />
                            <p class="text-sm text-zinc-500">Type the hash yourself after reviewing the saved plan and warnings. Approval does not execute any items. The service rechecks authorization, evidence, warnings, policy and expiry.</p>
                            <flux:button type="submit" variant="primary" wire:loading.attr="disabled">Approve identity plan · testing only</flux:button>
                        </form>
                        @if ($identityApproval)
                            <div class="space-y-2 border-t pt-5">
                                <flux:button type="button" wire:click="executeIdentityChunk" wire:loading.attr="disabled" :disabled="(int) ($identityExecutionSummary['pending'] ?? 0) === 0">Execute next identity chunk · up to 25</flux:button>
                                <p class="text-sm text-zinc-500">One request processes at most 25 items using the current server-selected approval. Review the persisted counts before requesting another chunk.</p>
                            </div>
                        @endif
                        <p wire:loading wire:target="approveIdentityPlan,executeIdentityChunk" role="status" aria-live="polite" class="text-sm">Processing one testing-only identity action. Migration holds stay in place; service and finance are excluded.</p>
                    @endif

                    <div class="space-y-3 border-t pt-5">
                        <flux:heading id="identity-execution-outcomes" size="lg">Saved identity outcomes</flux:heading>
                        <p role="status" aria-live="polite" class="text-sm text-zinc-500">Showing {{ $identityOutcomes->firstItem() ?? 0 }}–{{ $identityOutcomes->lastItem() ?? 0 }} of {{ number_format($identityOutcomes->total()) }} outcomes · 25 per page, separate from preview and identity assessment pages</p>
                        <div class="overflow-x-auto">
                            <table aria-labelledby="identity-execution-outcomes" class="min-w-full text-left text-sm">
                                <caption class="sr-only">Persisted identity-only outcomes for this saved plan. Diagnostics use controlled descriptions, never raw service errors.</caption>
                                <thead class="bg-zinc-50 dark:bg-zinc-800">
                                    <tr>
                                        <th scope="col" class="p-4">Plan item</th>
                                        <th scope="col" class="p-4">Outcome</th>
                                        <th scope="col" class="p-4">Controlled diagnostic</th>
                                        <th scope="col" class="p-4">Approval / customer reference</th>
                                        <th scope="col" class="p-4">Recorded at</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    @forelse ($identityOutcomes as $outcome)
                                        <tr wire:key="identity-outcome-{{ $identityPlan->id }}-{{ $outcome->id }}" class="align-top">
                                            <th scope="row" class="p-4">Plan item #{{ $outcome->run_item_id }}</th>
                                            <td class="p-4">{{ $executionOutcomeLabels[$outcome->outcome] ?? 'Unrecognized outcome — review required' }}</td>
                                            <td class="p-4">{{ $executionCodeLabels[$outcome->code] ?? 'Additional outcome details require review. Raw diagnostics are not displayed.' }}</td>
                                            <td class="space-y-1 p-4"><p class="break-all font-mono">{{ $outcome->approval_id }}</p><p>{{ $outcome->customer_id === null ? 'No customer reference' : 'Customer #'.$outcome->customer_id }}</p></td>
                                            <td class="p-4">{{ $outcome->created_at?->format('j M Y H:i:s T') ?? '—' }}</td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="5" class="p-6 text-center text-zinc-500">No saved outcomes on this plan page. Pending is not permission to execute.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                        <div>{{ $identityOutcomes->links() }}</div>
                    </div>
                @endif
            </section>
        @endif
    @else
        <flux:text>Upload a file or select a recent batch to review its saved preview. There is no import execution action in Phase 1.</flux:text>
    @endif
</div>
