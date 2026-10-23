<?php

use App\Services\DataHealthService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    public string $check = 'billing_without_bill';
    public int $perPage = 25;
    #[Locked]
    public array $counts = [];
    #[Locked]
    public ?string $lastScanAt = null;
    public ?string $errorMessage = null;

    public function boot(): void
    {
        abort_unless(Auth::user()?->role === 'ADMIN' && Auth::user()?->active, 403);
    }

    public function mount(DataHealthService $service): void
    {
        $this->refreshReport($service);
        foreach ($this->counts as $key => $count) {
            if ($count > 0) {
                $this->check = $key;
                break;
            }
        }
    }

    public function refreshReport(DataHealthService $service): void
    {
        $this->resetValidation();
        $this->resetPage();
        $this->errorMessage = null;
        try {
            $this->counts = $service->summary();
            $this->lastScanAt = now()->format('d M Y H:i:s');
        } catch (\Throwable $exception) {
            report($exception);
            $this->counts = [];
            $this->lastScanAt = null;
            $this->errorMessage = 'Unable to check data health. Please try again or contact support.';
        }
    }

    public function updatedCheck(DataHealthService $service): void
    {
        $this->resetPage();
        $this->resetValidation();
        if (! array_key_exists($this->check, $service->checks())) {
            $this->check = 'billing_without_bill';
            $this->addError('check', 'Choose a supported health check.');
        }
    }

    public function updatedPerPage(): void
    {
        $this->resetPage();
        if (! in_array($this->perPage, [25, 50, 100], true)) {
            $this->perPage = 25;
        }
    }

    public function with(DataHealthService $service): array
    {
        $checks = $service->checks();
        $check = array_key_exists($this->check, $checks) ? $this->check : 'billing_without_bill';
        $findings = null;
        $queryError = null;
        if ($this->counts !== [] && ! $this->errorMessage) {
            try {
                $findings = $service->findings($check, in_array($this->perPage, [25, 50, 100], true) ? $this->perPage : 25);
            } catch (\Throwable $exception) {
                report($exception);
                $queryError = 'Unable to load findings. Please try again or contact support.';
            }
        }

        return ['checks' => $checks, 'selectedCheck' => $checks[$check], 'findings' => $findings, 'queryError' => $queryError];
    }
};
?>

<div class="space-y-6">
    <a href="{{ route('dashboard') }}" wire:navigate class="inline-flex items-center gap-2 text-sm font-medium text-zinc-500 hover:text-zinc-900">
        <flux:icon name="arrow-left" class="size-4" /> Back
    </a>
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl">Data Health</flux:heading>
            <flux:text class="mt-2">Review billing, allocation and meter consistency. This report never repairs or changes records.</flux:text>
        </div>
        <flux:button type="button" wire:click="refreshReport" wire:loading.attr="disabled" icon="arrow-path">Refresh checks</flux:button>
    </div>

    @if ($errorMessage || $queryError)
        <div role="alert" class="rounded-lg border border-red-300 p-4 text-red-700">{{ $errorMessage ?? $queryError }}</div>
    @endif

    @if ($counts !== [])
        <div class="rounded-xl border p-4 space-y-2">
            <p class="font-medium">{{ $queryError ? 'Report incomplete: findings could not be loaded.' : (array_sum($counts) === 0 ? 'No issues found in the checks below.' : number_format(array_sum($counts)).' finding occurrences need review.') }}</p>
            <flux:text>Counts last checked: {{ $lastScanAt }}. A record can appear in more than one category. Findings are loaded from current data; refresh counts after other users make changes.</flux:text>
            <flux:text>Warnings may describe valid pending work. A clear report is not a complete audit of the system.</flux:text>
        </div>

        <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
            @foreach ($checks as $key => $metadata)
                <button type="button" wire:key="health-check-{{ $key }}" wire:click="$set('check', '{{ $key }}')" aria-pressed="{{ $check === $key ? 'true' : 'false' }}"
                    class="rounded-xl border p-4 text-left transition {{ $check === $key ? 'border-blue-600 bg-blue-50 dark:bg-blue-950' : 'border-zinc-200 dark:border-zinc-700 hover:border-blue-300' }}">
                    <div class="flex items-start justify-between gap-3">
                        <span class="font-medium">{{ $metadata['label'] }}</span>
                        <span class="font-semibold">{{ number_format($counts[$key] ?? 0) }}</span>
                    </div>
                    <div class="mt-2 text-xs text-zinc-500">{{ $metadata['severity'] === 'warning' ? 'Warning · review context' : 'Error · consistency check' }}</div>
                </button>
            @endforeach
        </div>

        <div class="overflow-hidden rounded-xl border">
            <div class="border-b p-5 space-y-3">
                <flux:heading size="lg">{{ $selectedCheck['label'] }}</flux:heading>
                <flux:text>{{ $selectedCheck['description'] }}</flux:text>
                <div class="flex flex-wrap items-center justify-between gap-4">
                    @if ($findings)
                        <flux:text role="status" aria-live="polite">Showing {{ $findings->firstItem() ?? 0 }}–{{ $findings->lastItem() ?? 0 }} of {{ number_format($findings->total()) }} findings</flux:text>
                    @endif
                    <flux:select wire:model.live="perPage" label="Findings per page" class="max-w-48">
                        <flux:select.option value="25">25</flux:select.option>
                        <flux:select.option value="50">50</flux:select.option>
                        <flux:select.option value="100">100</flux:select.option>
                    </flux:select>
                </div>
                @error('check')<p role="alert" class="text-red-600">{{ $message }}</p>@enderror
            </div>
            @if ($findings)
                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm text-left">
                        <thead class="bg-zinc-50 dark:bg-zinc-800">
                            <tr><th class="p-4">Record</th><th class="p-4">Customer</th><th class="p-4">Finding</th><th class="p-4">Expected</th><th class="p-4">Actual</th><th class="p-4">Review</th></tr>
                        </thead>
                        <tbody class="divide-y">
                            @forelse ($findings as $finding)
                                <tr wire:key="finding-{{ $check }}-{{ $finding->record_id }}">
                                    <td class="p-4">{{ $finding->reference }}<div class="text-xs text-zinc-500">Record #{{ $finding->record_id }}</div></td>
                                    <td class="p-4">{{ $finding->customer_name }}</td>
                                    <td class="p-4">{{ $finding->details }}</td>
                                    <td class="p-4 max-w-xs break-words">{{ $finding->expected ?? 'None' }}</td>
                                    <td class="p-4 max-w-xs break-words">{{ $finding->actual ?? 'None' }}</td>
                                    <td class="p-4 space-y-2">
                                        <a class="block underline" href="{{ route('admin.billing.accounts.show', ['customer' => $finding->customer_id]) }}" wire:navigate>Customer account</a>
                                        @if ($finding->reading_id)
                                            <a class="block underline" href="{{ route('admin.readings.corrections', ['search' => '#'.$finding->reading_id]) }}" wire:navigate>Review reading #{{ $finding->reading_id }}</a>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="p-0">
                                    <div class="ba-empty">
                                        <strong>No findings for this check.</strong>
                                        <span>This check is clear. Select another category or refresh to re-scan.</span>
                                    </div>
                                </td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="border-t p-5">{{ $findings->links() }}</div>
            @endif
        </div>
    @endif
</div>
