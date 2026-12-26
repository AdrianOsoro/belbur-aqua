<?php

use App\Health\Check;
use App\Health\Checks\Issues\StaffPatterns;
use App\Health\DataHealth;
use App\Health\DataHealthScanner;
use App\Jobs\RunDataHealthScan;
use App\Models\DataHealthAcknowledgement;
use App\Models\DataHealthFinding;
use App\Models\DataHealthRun;
use App\Queries\DataHealthReport;
use App\Services\ApprovalService;
use App\Support\Staff;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

new class extends Component
{
    use WithPagination;

    /** The check whose findings are shown; empty picks the most pressing one. */
    #[Url]
    public string $check = '';

    public bool $showAcknowledged = false;

    /** The finding being marked as OK, and why. */
    public ?string $acknowledging = null;

    public string $reason = '';

    /** A scan this page started or found running; polled until it finishes. */
    #[Locked]
    public ?int $scanId = null;

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function mount(): void
    {
        // Opened to see what is left: the records as they are now.
        Cache::forget(DataHealthReport::REFRESHED);
        $this->scanId = DataHealthRun::query()->whereIn('status', [DataHealthRun::QUEUED, DataHealthRun::RUNNING])->value('id');
    }

    public function rescan(DataHealthScanner $scanner): void
    {
        $run = $scanner->request(Staff::admin(Auth::user()));
        if ($run->wasRecentlyCreated) {
            RunDataHealthScan::dispatch($run->id);
        }
        $this->scanId = $run->id;
        $this->checkScan();
    }

    /** Polled while a scan runs. */
    public function checkScan(): void
    {
        $run = $this->scanId !== null ? DataHealthRun::query()->find($this->scanId) : null;
        if ($run === null || $run->isActive()) {
            return;
        }
        $this->scanId = null;
        $this->resetPage('findingsPage');
        $this->dispatch('toast', type: $run->status === DataHealthRun::FINISHED ? 'success' : 'error',
            message: $run->status === DataHealthRun::FINISHED ? 'Data health checks finished.' : ($run->error ?? 'The scan failed.'));
    }

    public function selectCheck(string $key, DataHealth $health): void
    {
        $this->check = $health->get($key)->key();
        $this->reset('acknowledging', 'reason', 'showAcknowledged');
        $this->resetPage('findingsPage');
        // The findings render below every card: bring them into view (on a phone they were a long scroll away).
        $this->js("setTimeout(() => { const h = document.getElementById('findings-heading'); h?.scrollIntoView({ behavior: 'smooth', block: 'start' }); h?.focus({ preventScroll: true }); }, 50)");
    }

    public function updatedShowAcknowledged(): void
    {
        $this->resetPage('findingsPage');
    }

    public function startAcknowledging(string $recordId): void
    {
        $this->resetValidation();
        $this->acknowledging = $recordId;
        $this->reason = '';
    }

    public function cancelAcknowledging(): void
    {
        $this->reset('acknowledging', 'reason');
    }

    /** Mark a data issue as OK; it stays hidden in later scans until the decision is undone. */
    public function acknowledge(DataHealth $health, DataHealthReport $report): void
    {
        $actor = Staff::admin(Auth::user());
        $check = $health->get($this->selectedKey($report) ?? '');
        abort_unless($check->audience() === Check::ISSUE && $this->acknowledging !== null, 403);
        $this->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => 'Say why this is OK, for example "meter on order, due 20 Nov".']);
        // A pattern in someone's own actions is for the other administrator to clear (as with approvals; with no
        // other administrator, the one there is decides).
        if ($check instanceof StaffPatterns && StaffPatterns::userOf($this->acknowledging) === $actor->id && ApprovalService::otherApprovers($actor)) {
            throw ValidationException::withMessages(['reason' => 'This is about your own actions, so the other administrator decides whether it is OK.']);
        }

        DataHealthAcknowledgement::query()->updateOrCreate(
            ['check_key' => $check->key(), 'record_id' => $this->acknowledging],
            ['reason' => trim($this->reason), 'acknowledged_by' => $actor->id],
        );
        $this->reset('acknowledging', 'reason');
        $this->dispatch('toast', type: 'success', message: 'Marked as OK. It will not be listed again unless you undo this.');
    }

    public function unacknowledge(string $recordId, DataHealth $health, DataHealthReport $report): void
    {
        Staff::admin(Auth::user());
        DataHealthAcknowledgement::query()->where('check_key', $health->get($this->selectedKey($report) ?? '')->key())->where('record_id', $recordId)->delete();
        $this->dispatch('toast', type: 'success', message: 'Listed again as needing attention.');
    }

    /** Every stored finding of the selected check, as CSV (for support, or for working through offline). */
    public function export(DataHealth $health, DataHealthReport $report): ?StreamedResponse
    {
        Staff::admin(Auth::user());
        $check = $health->get($this->selectedKey($report) ?? '');
        $run = DataHealthRun::latestFinished();
        if ($run === null) {
            return null;
        }

        return \App\Support\Csv::download('data-health-'.$check->key().'-'.$run->finished_at?->format('Ymd-Hi').'.csv', function ($output) use ($run, $check): void {
            \App\Support\Csv::row($output, ['check', 'record', 'reference', 'customer', 'details', 'expected', 'actual', 'first_seen', 'marked_ok_reason'], ',', '"', '');
            DataHealthFinding::query()->from('data_health_findings as f')
                ->leftJoin('data_health_acknowledgements as a', fn ($join) => $join->on('a.check_key', '=', 'f.check_key')->on('a.record_id', '=', 'f.record_id'))
                ->where('f.run_id', $run->id)->where('f.check_key', $check->key())->orderBy('f.id')
                ->select('f.*', 'a.reason as acknowledged_reason')->toBase()
                ->each(function ($row) use ($output, $check): void {
                    \App\Support\Csv::row($output, [$check->key(), $row->record_id, $row->reference, $row->customer_name, $row->details, $row->expected, $row->actual, $row->first_seen_at, $row->acknowledged_reason], ',', '"', '');
                });
        });
    }

    /** @return array<string, mixed> */
    public function with(DataHealthReport $report): array
    {
        $summary = $report->summary();
        $checks = $summary['checks'];
        $selected = $this->selectedKey($report, $summary);

        return [
            'summary' => $summary,
            'issues' => array_filter($checks, fn (array $c): bool => $c['check']->audience() === Check::ISSUE),
            'integrity' => array_filter($checks, fn (array $c): bool => $c['check']->audience() === Check::INTEGRITY),
            'selected' => $selected !== null ? $checks[$selected] : null,
            'findings' => $selected !== null && $summary['run'] !== null
                ? $report->findings($summary['run'], $selected, $this->showAcknowledged) : null,
            'scan' => $this->scanId !== null ? DataHealthRun::query()->find($this->scanId) : null,
        ];
    }

    /**
     * The chosen check, or the most pressing one when none is chosen.
     *
     * @param  array{checks: array<string, array{check: Check, count: int, open: int, acknowledged: int, new: int, error: string|null}>}|null  $summary
     */
    private function selectedKey(DataHealthReport $report, ?array $summary = null): ?string
    {
        $checks = ($summary ?? $report->summary())['checks'];

        return array_key_exists($this->check, $checks) ? $this->check : $this->mostPressing($checks);
    }

    /**
     * A failing integrity check first, then urgent issues, then any other open issue.
     *
     * @param  array<string, array{check: Check, count: int, open: int, acknowledged: int, new: int, error: string|null}>  $checks
     */
    private function mostPressing(array $checks): ?string
    {
        foreach ([[Check::INTEGRITY, null], [Check::ISSUE, Check::URGENT], [Check::ISSUE, null]] as [$audience, $severity]) {
            foreach ($checks as $key => $c) {
                if ($c['open'] > 0 && $c['check']->audience() === $audience && ($severity === null || $c['check']->severity() === $severity)) {
                    return $key;
                }
            }
        }

        return null;
    }
};
?>

@php
    $run = $summary['run'];
    $integrityCount = count($integrity);
    $openIssueChecks = array_filter($issues, fn ($c) => $c['open'] > 0 || $c['error'] !== null);
    $clearIssueChecks = array_filter($issues, fn ($c) => $c['open'] === 0 && $c['error'] === null);
    $failingIntegrity = array_filter($integrity, fn ($c) => $c['open'] > 0 || $c['error'] !== null);
    $selectedCheck = $selected['check'] ?? null;
@endphp

<div class="space-y-6">
    <x-ui.page-header title="Data health" description="Records someone should fix or confirm.">
        <x-slot:actions>
            <flux:button type="button" wire:click="rescan" icon="arrow-path" :disabled="$scan !== null">Re-run checks</flux:button>
        </x-slot:actions>
    </x-ui.page-header>

    @if ($scan)
        <x-ui.notice variant="info" wire:poll.3s="checkScan">
            {{ $scan->status === 'QUEUED' ? 'Checks queued, waiting to start…' : 'Running checks… this page updates when they finish.' }}
            @if ($scan->status === 'QUEUED' && $scan->created_at?->lt(now()->subMinutes(2)))
                <strong>Not started after two minutes:</strong> the background queue worker may not be running.
            @endif
        </x-ui.notice>
    @endif

    @if (! $run)
        <x-ui.empty title="No checks have run yet.">They run every night at 02:00. Run them now to see today's results.</x-ui.empty>
    @else
        {{-- Older than a day and a half, the nightly check has not run: the page said "runs again tonight" over
             a scan nine days old. That is how a stopped scheduler shows itself. --}}
        @php
            $nightly = \App\Support\Automation::enabled('data-health:scan');
            $stale = $run->finished_at !== null && $run->finished_at->lt(now()->subHours(36));
        @endphp
        <flux:text>
            Up to date now · last full check {{ $run->finished_at?->timezone(\App\Support\BusinessDate::timezone())->format('j M Y, H:i') }}
            @if ($nightly && ! $stale) · runs again tonight at 02:00 @elseif (! $nightly) · the nightly check is switched off in Settings, Automation @endif
        </flux:text>
        @if ($nightly && $stale)
            <x-ui.notice variant="warning">
                <strong>The nightly check has not run since {{ $run->finished_at->timezone(\App\Support\BusinessDate::timezone())->format('j M') }}.</strong>
                The server's scheduled jobs (texts, reminders, backups) may have stopped too. Re-run the checks, and ask whoever looks after the server to check the scheduler.
                <x-slot:actions><flux:button size="sm" wire:click="rescan" :disabled="$scan !== null">Re-run the checks</flux:button></x-slot:actions>
            </x-ui.notice>
        @endif

        @if ($summary['integrityFailures'] > 0)
            <x-ui.notice variant="error">
                <strong>{{ number_format($summary['integrityFailures']) }} system integrity {{ Str::plural('problem', $summary['integrityFailures']) }} found.</strong>
                The software broke one of its own rules. Do not edit these records by hand: export the findings below and send them to support.
            </x-ui.notice>
        @endif

        {{-- What needs someone, first and alone; everything that passed is folded away below. --}}
        <section class="space-y-3" aria-labelledby="issues-heading">
            @if ($openIssueChecks || $failingIntegrity)
                <div class="flex flex-wrap items-center gap-2">
                    <flux:heading level="2" id="issues-heading" size="lg">{{ number_format($summary['openIssues'] + $summary['integrityFailures']) }} to look at</flux:heading>
                    @if ($summary['urgentIssues'] > 0)<flux:badge size="sm" color="red">{{ number_format($summary['urgentIssues']) }} urgent</flux:badge>@endif
                </div>
                <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                    @foreach ($failingIntegrity + $openIssueChecks as $key => $c)
                        @include('admin.data-health.check-card', ['key' => $key, 'c' => $c, 'selectedKey' => $selectedCheck?->key()])
                    @endforeach
                </div>
            @else
                <h2 id="issues-heading" class="sr-only">To look at</h2>
                <x-ui.empty title="Nothing needs your attention.">{{ $summary['acknowledged'] > 0 ? 'Anything found was already marked as OK.' : 'Every check passed.' }}</x-ui.empty>
            @endif
        </section>

        {{-- Findings of the selected check --}}
        @if ($selectedCheck && $findings)
            @include('admin.data-health.findings', ['c' => $selected, 'check' => $selectedCheck, 'findings' => $findings])
        @endif

        <details class="rounded-xl border border-line bg-white p-4">
            <summary class="cursor-pointer text-sm text-zinc-600">{{ count($clearIssueChecks) + $integrityCount - count($failingIntegrity) }} {{ $openIssueChecks || $failingIntegrity ? 'other checks have' : 'checks have' }} nothing to do</summary>
            <div class="mt-3 space-y-3 text-sm text-zinc-600">
                @if ($clearIssueChecks)
                    <p>{{ collect($clearIssueChecks)->map(fn ($c) => $c['check']->label())->join(', ', ' and ') }}.</p>
                @endif
                @unless ($failingIntegrity)
                    <p class="font-medium text-green-700">All {{ $integrityCount }} integrity checks passed: bills, payments and readings agree with each other.</p>
                @endunless
                {{-- Marked as OK: still reachable, so a decision can be undone. --}}
                @foreach (array_filter($clearIssueChecks, fn ($c) => $c['acknowledged'] > 0) as $key => $c)
                    <p wire:key="health-ok-{{ $key }}">{{ $c['check']->label() }}: <button type="button" class="ba-tap-button text-accent underline" wire:click="selectCheck('{{ $key }}')">{{ number_format($c['acknowledged']) }} marked as OK</button></p>
                @endforeach
            </div>
        </details>
    @endif
</div>
