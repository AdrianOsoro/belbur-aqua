<?php

use App\Models\ErrorReport;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Staff;
use App\Support\SystemHealth;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('System health')] class extends Component
{
    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    /** The problem behind an error is fixed (or understood): hide it until it happens again. */
    public function markFixed(int $id): void
    {
        Staff::admin(Auth::user());
        ErrorReport::query()->whereKey($id)->whereNull('resolved_at')->update(['resolved_at' => now()]);
        $this->dispatch('toast', type: 'success', message: 'Marked as fixed. It comes back here if it happens again.');
    }

    public function markAllFixed(): void
    {
        Staff::admin(Auth::user());
        $count = ErrorReport::query()->whereNull('resolved_at')->update(['resolved_at' => now()]);
        $this->dispatch('toast', type: 'success', message: $count.' '.Str::plural('error', $count).' marked as fixed.');
    }

    /** Run a failed background task again (for example a text that failed while the network was down). */
    public function retry(string $uuid): void
    {
        Staff::admin(Auth::user());
        abort_unless(DB::table('failed_jobs')->where('uuid', $uuid)->exists(), 404);
        Artisan::call('queue:retry', ['id' => [$uuid]]);
        ActivityLog::record('retried', null, [], 'Ran a failed background task again ('.$uuid.').');
        $this->dispatch('toast', type: 'success', message: 'Sent back to the queue to run again.');
    }

    /** Remove a failed task that should not run again. */
    public function forget(string $uuid): void
    {
        Staff::admin(Auth::user());
        abort_unless(DB::table('failed_jobs')->where('uuid', $uuid)->exists(), 404);
        Artisan::call('queue:forget', ['id' => $uuid]);
        ActivityLog::record('removed', null, [], 'Removed a failed background task without running it ('.$uuid.').');
        \Flux\Flux::modal('forget-'.$uuid)->close();
        $this->dispatch('toast', type: 'success', message: 'Removed. It will not run.');
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        $tz = BusinessDate::timezone();

        return [
            'tz' => $tz,
            'problems' => SystemHealth::problems(),
            'expected' => (bool) config('monitoring.expected'),
            'beats' => ['scheduler' => SystemHealth::lastBeat('scheduler'), 'queue' => SystemHealth::lastBeat('queue')],
            'errors' => ErrorReport::query()->orderByRaw('resolved_at IS NOT NULL')->latest('last_seen_at')->limit(50)->get(),
            'failed' => DB::table('failed_jobs')->latest('failed_at')->limit(50)->get(['uuid', 'queue', 'payload', 'exception', 'failed_at'])
                ->map(fn ($job) => (object) [
                    'uuid' => $job->uuid,
                    'name' => class_basename((string) (json_decode($job->payload, true)['displayName'] ?? 'Task')),
                    'error' => Str::limit(Str::before((string) $job->exception, "\n"), 300),
                    'failed_at' => \Carbon\CarbonImmutable::parse($job->failed_at, 'UTC')->setTimezone($tz),
                ]),
            'alertPhones' => \App\Sms\PhoneNumber::list((string) config('monitoring.alert_phones', '')),
            'rustTools' => \App\Support\RustTools::all(),
            'swapPrompts' => \App\Support\SwapPrompts::summary(),
            'ledgerSeal' => DB::table('ledger_seal_days')->orderByDesc('sealed_on')->first(['sealed_on', 'fingerprint', 'chain_ok', 'findings']),
            'receiptKey' => \App\Support\ReceiptSignature::publicKey(),
            'receiptKeyProblem' => \App\Support\ReceiptSignature::problem(),
            'receiptKeysAccepted' => \App\Support\ReceiptSignature::acceptedPublicKeys(),
        ];
    }
};
?>

<div class="space-y-8">
    <x-ui.page-header title="System health" description="Whether the website's background work is running, and anything that went wrong on the server. Problems here also show on the dashboard and are texted to the staff alert phones." />

    @if ($problems === [])
        <x-ui.notice variant="success">Nothing needs attention.</x-ui.notice>
    @else
        @foreach ($problems as $problem)
            <x-ui.notice variant="error">{{ $problem }}</x-ui.notice>
        @endforeach
    @endif
    @if ($alertPhones === [])
        <x-ui.notice variant="warning">No staff phones get alert texts yet. Add them in <a class="underline" href="{{ route('admin.settings.index', ['tab' => 'messages']) }}" wire:navigate>Settings, Text messages</a>.</x-ui.notice>
    @endif

    <div class="grid gap-4 sm:grid-cols-2">
        @foreach (['scheduler' => 'Scheduler (daily tasks)', 'queue' => 'Queue worker (texts, imports)'] as $what => $label)
            <x-ui.stat :label="$label" :hint="$expected ? null : 'Not checked on this computer (only on the server).'">{{ $beats[$what] ? 'Last ran '.$beats[$what]->timezone($tz)->format('j M H:i') : 'Not seen yet' }}</x-ui.stat>
        @endforeach
    </div>

    {{-- The Rust tools from belbur-aqua-rust (deploy/fetch-rust-tools.sh installs them; DEPLOYMENT.md, "Rust tools"). --}}
    <section class="space-y-3" aria-labelledby="rust-heading">
        <flux:heading level="2" id="rust-heading" size="lg">Rust tools</flux:heading>
        <flux:text>Optional helpers written in Rust. Each is off until installed and switched on; the app works the same without them.</flux:text>
        <div class="ba-tablewrap rounded-lg border">
            <table class="ba-table ba-table-stack">
                <caption class="sr-only">Rust tools, installed versions and how they are doing</caption>
                <thead><tr><th scope="col">Tool</th><th scope="col">Installed</th><th scope="col">Mode</th><th scope="col">Last run or comparisons</th></tr></thead>
                <tbody>
                    @foreach ($rustTools as $tool)
                        <tr wire:key="rust-{{ $tool['tool'] }}">
                            <td data-label="Tool"><span class="font-medium">{{ $tool['tool'] }}</span><div class="text-xs text-zinc-600">{{ $tool['purpose'] }}</div></td>
                            <td data-label="Installed">
                                @if (! $tool['installed'])
                                    <span class="text-zinc-600">Not installed</span>
                                @else
                                    {{ $tool['version'] ?? 'Version unknown' }}
                                    @if ($tool['pinned'] !== null && $tool['version'] !== null && $tool['version'] !== $tool['pinned'])
                                        <div class="text-xs text-amber-800">The app expects {{ $tool['pinned'] }}: run deploy/fetch-rust-tools.sh {{ $tool['tool'] }}.</div>
                                    @endif
                                @endif
                            </td>
                            <td data-label="Mode">{{ $tool['mode'] ?? ($tool['by_hand'] ? 'Run by hand' : 'Runs on its own') }}</td>
                            <td data-label="Last run or comparisons" class="!whitespace-normal">
                                @if ($tool['agreed'] !== null)
                                    @if ($tool['agreed'] + $tool['disagreed'] === 0)
                                        <span class="text-zinc-600">No comparisons in the last 30 days{{ $tool['mode'] === 'compare' ? '' : ' (set compare mode to see whether it agrees with PHP)' }}.</span>
                                    @else
                                        {{ $tool['agreed'] }} agreed, <span @class(['font-medium text-red-700' => $tool['disagreed'] > 0])>{{ $tool['disagreed'] }} disagreed</span> with PHP in the last 30 days.
                                        @if ($tool['disagreed'] === 0 && $tool['agreed'] >= 10 && $tool['mode'] === 'compare')
                                            <div class="text-xs text-green-800">Ready to switch to rust.</div>
                                        @elseif ($tool['disagreed'] > 0)
                                            <div class="text-xs text-zinc-600">The log says which rows and fields differed.</div>
                                        @endif
                                    @endif
                                @elseif ($tool['by_hand'])
                                    <span class="text-zinc-600">Nothing runs it: staff run it when needed (its README says how).</span>
                                @elseif ($tool['last_run'])
                                    @if ($tool['last_run']->failed)<span class="font-medium text-red-700">Failed</span>@endif
                                    {{ $tool['last_run']->started_at->timezone($tz)->format('j M H:i') }}: {{ $tool['last_run']->summary }}
                                @else
                                    <span class="text-zinc-600">Not run yet.</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{-- Tamper-evident money records (ledger-seal): the latest fingerprint, to compare with the texts on staff phones. --}}
        <flux:text class="text-sm" data-ledger-seal>
            @if ($ledgerSeal === null)
                The money records have not been sealed yet (ledger-seal, nightly at 23:30).
            @else
                Money records sealed {{ \Carbon\CarbonImmutable::parse($ledgerSeal->sealed_on)->format('j M Y') }}: fingerprint <strong>{{ $ledgerSeal->fingerprint }}</strong>,
                {{ $ledgerSeal->chain_ok ? 'the chain holds' : 'THE CHAIN WAS REWRITTEN' }},
                {{ count(json_decode($ledgerSeal->findings, true) ?? []) }} changed outside the app. It should match the text staff received that night.
            @endif
        </flux:text>
        {{-- Whether "did you mean 1245?" on the reading screens helps (belbur-rules' likely_swap; App\Support\SwapPrompts). --}}
        <flux:text class="text-sm" data-swap-prompts>
            @if ($swapPrompts['shown'] === 0)
                "Did you mean …?" (two digits swapped) has not been asked on the reading screens in the last {{ \App\Support\SwapPrompts::DAYS }} days.
            @else
                "Did you mean …?" (two digits swapped) was asked {{ number_format($swapPrompts['shown']) }} {{ Str::plural('time', $swapPrompts['shown']) }} on the reading screens in the last {{ \App\Support\SwapPrompts::DAYS }} days:
                the agent used the suggestion {{ number_format($swapPrompts['corrected']) }},
                kept their own figure {{ number_format($swapPrompts['kept']) }},
                and typed another {{ number_format($swapPrompts['changed']) }}.
            @endif
        </flux:text>
    </section>

    {{-- Receipts anyone can check (App\Support\ReceiptSignature): which key signs them, for anyone asked to confirm one. --}}
    <section class="space-y-3" aria-labelledby="receipt-key-heading" data-receipt-key>
        <flux:heading level="2" id="receipt-key-heading" size="lg">Receipt checking</flux:heading>
        @if ($receiptKeyProblem)
            <x-ui.notice variant="error">{{ $receiptKeyProblem }}</x-ui.notice>
        @elseif ($receiptKey === null)
            <flux:text>Receipts print without a QR code: no signing key is set. Make one with <code>php artisan receipts:make-key</code> (DEPLOYMENT.md, "Receipts anyone can check").</flux:text>
        @else
            <flux:text>Each receipt has a QR code anyone can check at <a class="underline" href="{{ \App\Support\ReceiptSignature::verifyUrl() }}" target="_blank" rel="noopener">{{ \App\Support\ReceiptSignature::verifyUrl() }}</a>. Receipts are signed with key <strong>{{ \App\Support\ReceiptSignature::keyId($receiptKey) }}</strong>; its full public key is <code class="break-all">{{ $receiptKey }}</code>.</flux:text>
        @endif
        @if (count(array_diff($receiptKeysAccepted, [$receiptKey])) > 0)
            <flux:text class="text-sm">Older receipts signed with these keys still check: @foreach (array_diff($receiptKeysAccepted, [$receiptKey]) as $old) <code class="break-all">{{ $old }}</code> @endforeach</flux:text>
        @endif
    </section>

    <section class="space-y-3" aria-labelledby="errors-heading">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <flux:heading level="2" id="errors-heading" size="lg">Server errors</flux:heading>
            @if ($errors->isNotEmpty() && $errors->whereNull('resolved_at')->isNotEmpty())
                <flux:button size="sm" wire:click="markAllFixed">Mark all as fixed</flux:button>
            @endif
        </div>
        <flux:text>Each kind of error is listed once, with how often it happened. Tell your system administrator about any you do not recognise; mark it as fixed once it is dealt with.</flux:text>
        <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
            <table class="ba-table ba-table-stack w-full text-sm">
                <caption class="sr-only">Server errors, one row per kind</caption>
                <thead><tr><th scope="col">Last seen</th><th scope="col">What went wrong</th><th scope="col" class="text-right">Times</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                <tbody>
                    @forelse ($errors as $error)
                        {{-- A fixed error keeps readable text; the "Fixed" badge says it is dealt with. --}}
                        <tr wire:key="error-{{ $error->id }}" class="align-top">
                            <td data-label="Last seen" class="whitespace-nowrap">{{ $error->last_seen_at->timezone($tz)->format('j M Y H:i') }}<div class="text-xs text-zinc-500">first {{ $error->first_seen_at->timezone($tz)->format('j M H:i') }}</div></td>
                            <td data-label="What went wrong" class="max-w-xl !whitespace-normal">
                                <div class="break-words">{{ Str::limit($error->message, 300) }}</div>
                                <div class="text-xs text-zinc-500 break-all">{{ class_basename($error->exception) }} · {{ $error->location }}@if ($error->url) · {{ $error->url }}@endif</div>
                            </td>
                            <td data-label="Times" class="text-right tabular-nums">{{ number_format($error->occurrences) }}</td>
                            <td class="ba-table-actions">
                                @if ($error->resolved_at)
                                    <flux:badge size="sm" color="zinc">Fixed {{ $error->resolved_at->timezone($tz)->format('j M') }}</flux:badge>
                                @else
                                    <button type="button" class="underline" wire:click="markFixed({{ $error->id }})">Mark as fixed</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="p-0"><x-ui.empty title="No server errors recorded.">Errors on the server appear here, once per kind.</x-ui.empty></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="space-y-3" aria-labelledby="failed-heading">
        <flux:heading level="2" id="failed-heading" size="lg">Failed background tasks</flux:heading>
        <flux:text>Work done in the background that stopped with an error. Run it again once the cause is fixed, or remove it if it should not run.</flux:text>
        <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
            <table class="ba-table ba-table-stack w-full text-sm">
                <caption class="sr-only">Failed background tasks</caption>
                <thead><tr><th scope="col">Failed</th><th scope="col">Task</th><th scope="col">Error</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                <tbody>
                    @forelse ($failed as $job)
                        <tr wire:key="failed-{{ $job->uuid }}" class="align-top">
                            <td data-label="Failed" class="whitespace-nowrap">{{ $job->failed_at->format('j M Y H:i') }}</td>
                            <td data-label="Task" class="!whitespace-normal">{{ Str::headline($job->name) }}</td>
                            <td data-label="Error" class="max-w-xl break-words text-xs !whitespace-normal">{{ $job->error }}</td>
                            <td class="ba-table-actions">
                                <div class="flex justify-end gap-x-4">
                                    <button type="button" class="underline" wire:click="retry('{{ $job->uuid }}')">Run again</button>
                                    <flux:modal.trigger name="forget-{{ $job->uuid }}"><button type="button" class="text-red-700 underline">Remove</button></flux:modal.trigger>
                                </div>
                                <x-ui.confirm name="forget-{{ $job->uuid }}" title="Remove this failed task?" action="forget('{{ $job->uuid }}')" confirmLabel="Remove" danger>
                                    <p>{{ Str::headline($job->name) }} will not run. Remove it only if the work is no longer needed, or was done another way.</p>
                                </x-ui.confirm>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="p-0"><x-ui.empty title="No failed background tasks.">Background work that stops with an error appears here.</x-ui.empty></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
