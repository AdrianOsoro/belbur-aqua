<?php

use App\Imports\Customers\CustomerImporter;
use App\Imports\Customers\CustomerImportPreview;
use App\Jobs\RunCustomerImport;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportResult;
use App\Models\CustomerImportTask;
use App\Models\User;
use App\Support\Staff;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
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

    private const PER_PAGE = 50;

    /** How long the preview plan of an upload is reused between clicks; the import always re-plans. */
    private const PLAN_CACHE_SECONDS = 600;

    /** A queued import not picked up within this many seconds suggests no queue worker is running. */
    private const WORKER_WAIT_WARNING_SECONDS = 120;

    #[Locked]
    public ?string $batchId = null;

    #[Locked]
    public ?string $runId = null;

    #[Locked]
    public ?string $runStatus = null;

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $upload;

    #[Url(as: 'show')]
    public string $actionFilter = '';

    public function boot(): void
    {
        $this->administrator();
    }

    public function mount(): void
    {
        $batchId = request()->query('batch');
        if ($batchId !== null) {
            abort_unless(is_string($batchId) && Str::isUuid($batchId), 404);
            $this->batchId = (string) CustomerImportBatch::query()->findOrFail($batchId)->id;
            $this->showLatestRun();
        }
    }

    public function stage(CustomerImportPreview $preview): void
    {
        $actor = $this->administrator();
        $this->resetValidation();
        $this->validate(['upload' => ['required', 'file']]);

        try {
            // File type, size and content limits are enforced by the preview service.
            $batch = $preview->stage($this->upload, $actor);
        } catch (ValidationException|AuthorizationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            if ($exception instanceof HttpExceptionInterface && in_array($exception->getStatusCode(), [401, 403], true)) {
                throw $exception;
            }
            Log::warning('Customer import upload could not be read.', ['exception' => $exception]);
            $this->addError('upload', 'This file could not be read. Check it matches the template and try again.');

            return;
        }

        if ($this->upload instanceof TemporaryUploadedFile) {
            $this->upload->delete();
            FileUploadConfiguration::storage()->delete(FileUploadConfiguration::path($this->upload->getFilename().'.json'));
        }

        $this->reset('upload', 'actionFilter', 'runId', 'runStatus');
        $this->batchId = (string) $batch->getKey();
        $this->resetPage();
    }

    public function selectBatch(string $uuid): void
    {
        $this->administrator();
        abort_unless(Str::isUuid($uuid), 404);
        $this->batchId = (string) CustomerImportBatch::query()->findOrFail($uuid)->id;
        $this->showLatestRun();
        $this->reset('actionFilter');
        $this->resetPage();
    }

    public function clearBatch(): void
    {
        $this->reset('batchId', 'runId', 'runStatus', 'actionFilter');
        $this->resetPage();
    }

    /** Queue the import of the open upload; checkImport() follows it until it finishes. */
    public function import(CustomerImporter $importer): void
    {
        $actor = $this->administrator();
        abort_unless($this->batchId !== null, 404);
        $batch = CustomerImportBatch::query()->findOrFail($this->batchId);
        if ($batch->status !== 'PREVIEWED') {
            throw ValidationException::withMessages(['import' => 'This upload could not be read, so there is nothing to import. Fix the file and upload it again.']);
        }

        $totalRows = count($this->plan($importer, $batch));
        try {
            // Its own transaction (a savepoint when nested), so a refused duplicate leaves no aborted transaction behind.
            $task = DB::transaction(fn (): CustomerImportTask => CustomerImportTask::query()->create([
                'batch_id' => $batch->id,
                'status' => CustomerImportTask::QUEUED,
                'total_rows' => $totalRows,
                'requested_by' => $actor->id,
            ]));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['import' => 'This file is already being imported. Wait for it to finish.']);
        }

        $this->runId = $task->id;
        $this->runStatus = CustomerImportTask::QUEUED;
        $this->actionFilter = '';
        $this->resetPage();
        Flux::modal('confirm-import')->close();

        RunCustomerImport::dispatch($task->id);
        $this->checkImport();
    }

    /** Polled while an import runs: announce the outcome once, then refresh the preview. */
    public function checkImport(): void
    {
        $this->administrator();
        $task = $this->runId !== null ? CustomerImportTask::query()->find($this->runId) : null;
        if ($task === null || $task->status === $this->runStatus) {
            return;
        }
        $this->runStatus = $task->status;

        if ($task->status === CustomerImportTask::FINISHED) {
            $this->forgetPlan();
            $counts = $task->counts ?? [];
            $message = sprintf(
                'Import finished: %d %s created, %d existing %s given a connection, %d skipped, %d failed.',
                $counts['created'] ?? 0, \Illuminate\Support\Str::plural('customer', $counts['created'] ?? 0),
                $counts['service_added'] ?? 0, \Illuminate\Support\Str::plural('customer', $counts['service_added'] ?? 0),
                $counts['skipped'] ?? 0, $counts['failed'] ?? 0,
            );
            $this->dispatch('toast', message: $message, type: ($counts['failed'] ?? 0) > 0 ? 'warning' : 'success');
            session()->flash('import-finished', $message);
        } elseif ($task->status === CustomerImportTask::FAILED) {
            $this->forgetPlan();
            $this->dispatch('toast', message: $task->error ?? 'The import failed.', type: 'error');
        }
    }

    public function updatedActionFilter(): void
    {
        if (! in_array($this->actionFilter, ['', CustomerImporter::CREATE, CustomerImporter::ADD_SERVICE, CustomerImporter::SKIP], true)) {
            $this->actionFilter = '';
        }
        $this->resetPage();
    }

    /** The per-customer balance reconciliation kept beside an uploaded billing workbook. */
    public function downloadReconciliation(): StreamedResponse
    {
        $this->administrator();
        $batch = CustomerImportBatch::query()->findOrFail((string) $this->batchId);
        $disk = \Illuminate\Support\Facades\Storage::disk('customer-imports');
        abort_unless($disk->exists($batch->id.'/reconciliation.csv'), 404);

        return $disk->download($batch->id.'/reconciliation.csv', 'balance-reconciliation-'.$batch->created_at?->format('Y-m-d').'.csv');
    }

    public function downloadTemplate(): StreamedResponse
    {
        $this->administrator();

        return \App\Support\Csv::download('customer-import-template.csv', static function ($output): void {
            \App\Support\Csv::row($output, [
                'CustomerID', 'Name', 'MeterNo', 'Phone', 'Zone', 'Address',
                'ConnectionDate', 'OpeningReading', 'OpeningReadingDate', 'OpeningArrears', 'Status',
                'DisconnectedDate', 'DisconnectedReason', 'ReconnectedDate',
                'DisconnectedBy', 'DisconnectedNote',
            ], ',', '"', '');
        }, ['Cache-Control' => 'no-store']);
    }

    /** @return array<string, mixed> */
    public function with(CustomerImporter $importer): array
    {
        $batch = $this->batchId !== null ? CustomerImportBatch::query()->find($this->batchId) : null;
        $plan = $batch !== null && $batch->status === 'PREVIEWED' ? $this->plan($importer, $batch) : [];

        $counts = [CustomerImporter::CREATE => 0, CustomerImporter::ADD_SERVICE => 0, CustomerImporter::SKIP => 0];
        $withService = 0;
        foreach ($plan as $item) {
            $counts[$item['action']]++;
            $withService += $item['service'] !== null ? 1 : 0;
        }

        $visible = $this->actionFilter === '' ? $plan : array_values(array_filter($plan, fn (array $item): bool => $item['action'] === $this->actionFilter));
        $page = $this->getPage();
        $rows = new LengthAwarePaginator(array_slice($visible, ($page - 1) * self::PER_PAGE, self::PER_PAGE), count($visible), self::PER_PAGE, $page);

        $task = $this->runId !== null ? CustomerImportTask::query()->find($this->runId) : null;
        $running = $task?->isActive() ?? false;
        $results = $this->runId !== null && ! $running
            ? CustomerImportResult::query()->where('run_id', $this->runId)->with('customer:id,customer_number')->orderBy('source_row')->get()
            : collect();

        return [
            'batch' => $batch,
            'counts' => $counts,
            'withService' => $withService,
            'rows' => $rows,
            'results' => $results,
            'task' => $task,
            'running' => $running,
            'processedRows' => $running ? CustomerImportResult::query()->where('run_id', $this->runId)->count() : 0,
            'workerLate' => $task?->status === CustomerImportTask::QUEUED
                && $task->created_at?->lt(now()->subSeconds(self::WORKER_WAIT_WARNING_SECONDS)),
            'resultCounts' => $results->countBy('outcome'),
            'recentBatches' => CustomerImportBatch::query()->latest()->limit(10)
                ->get(['id', 'source_name', 'source_type', 'status', 'created_at', 'summary']),
            'maxUploadMiB' => intdiv((int) config('customer-imports.max_file_kb', 5120), 1024),
        ];
    }

    /** Show the newest import of the open upload: a run in progress, or the last one's results. */
    private function showLatestRun(): void
    {
        $task = CustomerImportTask::query()->where('batch_id', $this->batchId)->latest('created_at')->first();
        // Imports from before background runs have results but no task.
        $this->runId = $task->id ?? CustomerImportResult::query()->where('batch_id', $this->batchId)->latest('id')->value('run_id');
        $this->runStatus = $task?->status;
    }

    /**
     * What importing the upload would do now. Planning re-reads the whole upload, so the plan is
     * reused between clicks for a few minutes; it holds customer data, so it is cached encrypted.
     *
     * @return list<array<string, mixed>>
     */
    private function plan(CustomerImporter $importer, CustomerImportBatch $batch): array
    {
        $key = $this->planCacheKey((string) $batch->id);
        $cached = Cache::get($key);
        if (is_string($cached)) {
            try {
                return Crypt::decrypt($cached);
            } catch (DecryptException) {
                // APP_KEY rotated: plan again below.
            }
        }

        $plan = $importer->plan($batch);
        Cache::put($key, Crypt::encrypt($plan), self::PLAN_CACHE_SECONDS);

        return $plan;
    }

    private function forgetPlan(): void
    {
        if ($this->batchId !== null) {
            Cache::forget($this->planCacheKey($this->batchId));
        }
    }

    private function planCacheKey(string $batchId): string
    {
        return 'customer-import-plan:'.$this->getId().':'.$batchId;
    }

    private function administrator(): User
    {
        return Staff::admin(Auth::user());
    }
};
?>

@php
    $actionLabels = [
        \App\Imports\Customers\CustomerImporter::CREATE => ['New customer', 'green'],
        \App\Imports\Customers\CustomerImporter::ADD_SERVICE => ['Add connection', 'blue'],
        \App\Imports\Customers\CustomerImporter::SKIP => ['Skip', 'zinc'],
    ];
    $outcomeLabels = [
        'CREATED' => ['Created', 'green'],
        'SERVICE_ADDED' => ['Connection added', 'blue'],
        'SKIPPED' => ['Skipped', 'zinc'],
        'FAILED' => ['Failed', 'red'],
    ];
    $toImport = $counts['CREATE'] + $counts['ADD_SERVICE'];
@endphp

<div class="space-y-6">
    <x-ui.page-header title="Import customers" description="Three steps: upload the billing workbook, check and import, then confirm each customer's opening reading and balance on the go-live checklist.">
        <x-slot:actions>
            <flux:button :href="route('admin.customers.index')" wire:navigate>Manage customers</flux:button>
        </x-slot:actions>
    </x-ui.page-header>

    {{-- Step 1: upload --}}
    <form wire:submit="stage" x-data="{ uploading: false }"
        x-on:livewire-upload-start="uploading = true"
        x-on:livewire-upload-finish="uploading = false"
        x-on:livewire-upload-error="uploading = false"
        x-on:livewire-upload-cancel="uploading = false"
        class="space-y-4 rounded-xl border p-5">
        <flux:heading level="2" size="lg">1. Upload a file</flux:heading>
        <flux:text>Upload the <strong>billing workbook</strong> (.xlsx) just as it is. Its Arrears column goes out of date, so each customer's opening balance is worked out from their bills and payments instead. A .csv using the template columns also works. Maximum {{ $maxUploadMiB }} MiB.</flux:text>
        <flux:input type="file" wire:model="upload" accept=".xlsx,.csv" label="Customer workbook or CSV" />
        <div class="flex flex-wrap gap-3">
            <flux:button type="submit" variant="primary" x-bind:disabled="uploading" wire:loading.attr="disabled" wire:target="stage,upload">Upload and check</flux:button>
            <flux:button type="button" wire:click="downloadTemplate">Download CSV template</flux:button>
        </div>
        <p x-cloak x-show="uploading" role="status" class="text-sm text-zinc-500">Uploading…</p>
        <p wire:loading wire:target="stage" role="status" class="text-sm text-zinc-500">Reading and checking the file…</p>
    </form>

    {{-- Step 2: review and import --}}
    @if ($batch)
        <section class="space-y-5 rounded-xl border p-5" aria-labelledby="import-review">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <flux:heading level="2" id="import-review" size="lg">2. Review and import</flux:heading>
                    <flux:text class="mt-1 break-all">{{ $batch->source_name }} · uploaded {{ $batch->created_at?->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }}</flux:text>
                </div>
                <flux:button size="sm" variant="ghost" wire:click="clearBatch">Close</flux:button>
            </div>

            @if ($batch->status !== 'PREVIEWED')
                <x-ui.notice variant="error">
                    This file could not be read{{ $batch->error_code ? ' ('.str_replace('_', ' ', strtolower($batch->error_code)).')' : '' }}. Check the sheet is named <strong>Customers</strong> and the headers match the template, then upload it again.
                </x-ui.notice>
            @else
                @if ($prepared = $batch->summary['prepared'] ?? null)
                    {{-- The billing workbook: say where the balances came from, and what the checklist will need. --}}
                    <x-ui.notice variant="info">
                        <p class="font-semibold">Opening balances were worked out from each customer's bills and payments.</p>
                        <p class="mt-1">{{ number_format($prepared['agreed']) }} {{ Str::plural('customer', $prepared['agreed']) }} agree with the workbook, totalling <strong><x-ui.money :amount="$prepared['arrears_total']" /></strong>: type this total on the go-live checklist.
                            @if ($prepared['to_decide'] > 0) {{ number_format($prepared['to_decide']) }} {{ Str::plural('customer', $prepared['to_decide']) }} {{ $prepared['to_decide'] === 1 ? 'disagrees' : 'disagree' }} with their own bills and payments, so {{ $prepared['to_decide'] === 1 ? 'that balance is' : 'those balances are' }} left for you to decide on the checklist. @endif</p>
                        <x-slot:actions>
                            <flux:button size="sm" icon="arrow-down-tray" wire:click="downloadReconciliation">Download the reconciliation</flux:button>
                        </x-slot:actions>
                    </x-ui.notice>
                @endif
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                    <x-ui.stat label="New customers" :hint="($counts['CREATE'] === 1 ? 'new customer' : 'new customers').' will be created'" :pressed="$actionFilter === 'CREATE'" wire:click="$set('actionFilter', 'CREATE')">{{ number_format($counts['CREATE']) }}</x-ui.stat>
                    <x-ui.stat label="Connections for existing customers" :hint="$counts['ADD_SERVICE'] === 1 ? 'existing customer will get their connection' : 'existing customers will get their connection'" :pressed="$actionFilter === 'ADD_SERVICE'" wire:click="$set('actionFilter', 'ADD_SERVICE')">{{ number_format($counts['ADD_SERVICE']) }}</x-ui.stat>
                    <x-ui.stat label="Skipped" :hint="($counts['SKIP'] === 1 ? 'row' : 'rows').' will be skipped (see notes)'" :pressed="$actionFilter === 'SKIP'" wire:click="$set('actionFilter', 'SKIP')">{{ number_format($counts['SKIP']) }}</x-ui.stat>
                </div>

                <div class="flex flex-wrap items-center gap-3">
                    <flux:modal.trigger name="confirm-import">
                        <flux:button variant="primary" :disabled="$toImport === 0 || $running">
                            Import {{ number_format($toImport) }} {{ Str::plural('customer', $toImport) }}
                        </flux:button>
                    </flux:modal.trigger>
                    <x-ui.confirm name="confirm-import" title="Import these customers?" action="import" confirmLabel="Import now">
                        <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2">
                            <dt class="text-zinc-500">New customers</dt><dd class="font-medium">{{ number_format($counts['CREATE']) }}</dd>
                            <dt class="text-zinc-500">Existing customers getting a connection</dt><dd class="font-medium">{{ number_format($counts['ADD_SERVICE']) }}</dd>
                            <dt class="text-zinc-500">Rows skipped</dt><dd>{{ number_format($counts['SKIP']) }}</dd>
                        </dl>
                        <p>Opening arrears are not imported. The import runs in the background; you can leave this page and come back.</p>
                    </x-ui.confirm>
                    @error('import')
                        <x-ui.notice variant="error" class="w-full">{{ $message }}</x-ui.notice>
                    @enderror
                    @if ($running)
                        <flux:text>An import of this file is in progress.</flux:text>
                    @elseif ($toImport === 0)
                        <flux:text>Nothing left to import from this file.</flux:text>
                    @else
                        <flux:text>{{ number_format($withService) }} will also get a connection and meter. Opening arrears are not imported.</flux:text>
                    @endif
                </div>

                @if ($running)
                    <x-ui.notice variant="info" wire:poll.2s="checkImport">
                        @if ($task->status === \App\Models\CustomerImportTask::QUEUED)
                            Import queued, waiting to start…
                            @if ($workerLate)
                                <strong>It has not started after two minutes.</strong> The background queue worker may not be running; ask whoever runs the server to check <code>php artisan queue:work</code>.
                            @endif
                        @else
                            Importing… {{ number_format($processedRows) }} of {{ number_format($task->total_rows) }} rows done. You can leave this page; the import keeps going.
                        @endif
                    </x-ui.notice>
                @elseif ($task?->status === \App\Models\CustomerImportTask::FAILED)
                    <x-ui.notice variant="error">{{ $task->error }}</x-ui.notice>
                @endif

                @if (session('import-finished'))
                    <x-ui.notice>{{ session('import-finished') }}</x-ui.notice>
                @endif

                <div class="flex items-center justify-between gap-3">
                    <flux:text>
                        {{ $actionFilter === '' ? 'All rows' : 'Showing: '.$actionLabels[$actionFilter][0] }} · {{ number_format($rows->total()) }}
                    </flux:text>
                    @if ($actionFilter !== '')
                        <flux:button size="sm" variant="ghost" wire:click="$set('actionFilter', '')">Show all</flux:button>
                    @endif
                </div>

                <div class="ba-tablewrap rounded-lg border">
                    <table class="ba-table ba-table-stack">
                        <caption class="sr-only">What will happen to each row of the file</caption>
                        <thead>
                            <tr>
                                <th scope="col">Row</th>
                                <th scope="col">CustomerID</th>
                                <th scope="col">Name</th>
                                <th scope="col">Meter</th>
                                <th scope="col">Action</th>
                                <th scope="col">Notes</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($rows as $item)
                                <tr class="align-top" wire:key="plan-row-{{ $item['source_row'] }}">
                                    <td data-label="Row" class="tabular-nums">{{ $item['source_row'] }}</td>
                                    <td data-label="CustomerID" class="tabular-nums">{{ $item['legacy_customer_id'] ?? '—' }}</td>
                                    <td data-label="Name">{{ $item['name'] ?? '—' }}</td>
                                    <td data-label="Meter" class="tabular-nums">{{ $item['meter'] ?? '—' }}</td>
                                    <td data-label="Action"><flux:badge size="sm" :color="$actionLabels[$item['action']][1]">{{ $actionLabels[$item['action']][0] }}</flux:badge></td>
                                    <td data-label="Notes">
                                        <ul class="space-y-1">
                                            @foreach ($item['errors'] as $error)
                                                <li class="text-red-700">{{ $error }}</li>
                                            @endforeach
                                            @foreach ($item['notes'] as $note)
                                                <li class="text-zinc-600">{{ $note }}</li>
                                            @endforeach
                                        </ul>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="6"><x-ui.empty title="No rows in this list">Choose Show all to see every row of the file.</x-ui.empty></td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $rows->links() }}
            @endif
        </section>

        {{-- Step 3: results of the last import of this file --}}
        @if ($results->isNotEmpty())
            <section class="space-y-4 rounded-xl border p-5" aria-labelledby="import-results">
                <div>
                    <flux:heading level="2" id="import-results" size="lg">Last import of this file</flux:heading>
                    <flux:text class="mt-1">
                        {{ $results->first()->created_at?->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }} ·
                        {{ $resultCounts['CREATED'] ?? 0 }} created ·
                        {{ $resultCounts['SERVICE_ADDED'] ?? 0 }} connections added ·
                        {{ $resultCounts['SKIPPED'] ?? 0 }} skipped ·
                        {{ $resultCounts['FAILED'] ?? 0 }} failed
                    </flux:text>
                </div>
                <div class="ba-tablewrap max-h-[32rem] overflow-y-auto rounded-lg border">
                    <table class="ba-table ba-table-stack">
                        <caption class="sr-only">Outcome of each row in the last import</caption>
                        <thead class="sticky top-0">
                            <tr>
                                <th scope="col">Row</th>
                                <th scope="col">CustomerID</th>
                                <th scope="col">Customer</th>
                                <th scope="col">Outcome</th>
                                <th scope="col">Details</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($results as $result)
                                <tr class="align-top" wire:key="result-{{ $result->id }}">
                                    <td data-label="Row" class="tabular-nums">{{ $result->source_row }}</td>
                                    <td data-label="CustomerID" class="tabular-nums">{{ $result->legacy_customer_id ?? '—' }}</td>
                                    <td data-label="Customer" class="tabular-nums">{{ $result->customer?->customer_number ?? '—' }}</td>
                                    <td data-label="Outcome"><flux:badge size="sm" :color="$outcomeLabels[$result->outcome][1] ?? 'zinc'">{{ $outcomeLabels[$result->outcome][0] ?? $result->outcome }}</flux:badge></td>
                                    <td data-label="Details">{{ implode(' ', $result->messages) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    @endif

    {{-- Step 3: where the work continues once customers are in --}}
    <section class="space-y-3 rounded-xl border p-5" aria-labelledby="import-next">
        <flux:heading level="2" id="import-next" size="lg">3. Confirm readings and balances</flux:heading>
        <flux:text>Imported customers are billed from their opening meter reading, and their opening balance appears on their account only once confirmed. On the go-live checklist, type the balance total from step 2 and confirm everything that matches in one go; only the customers it lists need you one by one.</flux:text>
        <flux:button :href="route('admin.customers.cutover')" wire:navigate icon="clipboard-document-check">Open the go-live checklist</flux:button>
    </section>

    {{-- Recent uploads --}}
    <section class="space-y-3 rounded-xl border p-5" aria-labelledby="recent-imports">
        <flux:heading level="2" id="recent-imports" size="lg">Recent uploads</flux:heading>
        <ul class="divide-y">
            @forelse ($recentBatches as $recent)
                <li wire:key="recent-{{ $recent->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3">
                    <div class="min-w-0">
                        <p class="break-all font-medium">{{ $recent->source_name }}</p>
                        <p class="text-sm text-zinc-500">
                            {{ $recent->created_at?->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }} ·
                            {{ $recent->status === 'PREVIEWED' ? number_format((int) ($recent->summary['total'] ?? 0)).' rows' : 'Could not be read' }}
                        </p>
                    </div>
                    <flux:button size="sm" wire:click="selectBatch('{{ $recent->id }}')" aria-pressed="{{ $batchId === (string) $recent->id ? 'true' : 'false' }}">Open</flux:button>
                </li>
            @empty
                <li class="py-3"><x-ui.empty title="No uploads yet">Upload the customer workbook above to check it before importing.</x-ui.empty></li>
            @endforelse
        </ul>
    </section>
</div>
