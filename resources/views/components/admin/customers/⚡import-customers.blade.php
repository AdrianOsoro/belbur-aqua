<?php

use App\Imports\Customers\CustomerImportPreview;
use App\Models\CustomerImportBatch;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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
        $this->reset('upload');
        $this->categoryFilter = '';
        $this->resetPage();
    }

    public function selectExistingBatch(string $uuid): void
    {
        $this->administrator();
        abort_unless(Str::isUuid($uuid), 404);

        $batch = CustomerImportBatch::query()->findOrFail($uuid);

        $this->batchId = (string) $batch->getKey();
        $this->categoryFilter = '';
        $this->resetPage();
        $this->resetValidation();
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

        $filter = in_array($this->categoryFilter, CustomerImportPreview::CATEGORIES, true)
            ? $this->categoryFilter : '';
        $maxFileKb = config('customer-imports.max_file_kb', 5120);

        return [
            'batch' => $batch,
            'rows' => $batch?->rows()
                ->when($filter !== '', fn ($query) => $query->where('category', $filter))
                ->orderBy('source_row')->orderBy('id')->paginate(25),
            // All active administrators may review batch metadata, regardless of creator.
            'recentBatches' => CustomerImportBatch::query()
                ->select(['id', 'created_by', 'source_name', 'source_type', 'status', 'created_at'])
                ->latest()->orderByDesc('id')->limit(10)->get(),
            'categories' => CustomerImportPreview::CATEGORIES,
            'policyVersion' => CustomerImportPreview::POLICY_VERSION,
            'maxUploadMiB' => (is_int($maxFileKb) && $maxFileKb > 0 ? $maxFileKb : 5120) / 1024,
        ];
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
    @else
        <flux:text>Upload a file or select a recent batch to review its saved preview. There is no import execution action in Phase 1.</flux:text>
    @endif
</div>
