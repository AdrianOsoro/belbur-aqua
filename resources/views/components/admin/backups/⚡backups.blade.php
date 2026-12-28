<?php

use App\Models\BackupReport;
use App\Support\BackupStatus;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Backups')] class extends Component
{
    use WithPagination;

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function dismiss(int $reportId): void
    {
        $dismissed = BackupStatus::dismiss(BackupReport::query()->findOrFail($reportId), Auth::user());
        session()->flash('backup-dismissed', $dismissed ? 'Alert dismissed. The report stays in the list.' : 'This alert was already dismissed, or something newer has been reported.');
        // The whole page, not only this part of it: the number in the menu goes too.
        $this->redirectRoute('admin.backups.index', navigate: true);
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        return [
            'reports' => \App\Support\Paging::within($this, fn () => BackupReport::query()->with('dismisser:id,name')->latest('finished_at')->latest('id')->paginate(30)),
            'lastBackup' => BackupReport::latestOf(BackupReport::BACKUP, okOnly: true),
            'lastCheck' => BackupReport::latestOf(BackupReport::RESTORE_CHECK, okOnly: true),
            'problems' => array_filter([BackupReport::BACKUP => BackupStatus::backupProblem(), BackupReport::RESTORE_CHECK => BackupStatus::restoreCheckProblem()]),
            'reporting' => strlen((string) config('backup.report_token')) >= 32,
        ];
    }
};
?>

<div class="space-y-8">
    <x-ui.page-header title="Backups" description="Backed up every night. Once a week the newest backup is restored and checked." />

    @if (session('backup-dismissed'))
        <x-ui.notice variant="success">{{ session('backup-dismissed') }}</x-ui.notice>
    @endif
    @if (! $reporting)
        <x-ui.notice variant="warning">
            <strong>Backups are not reporting here.</strong> Ask your system administrator to set up the nightly backup on the server.
        </x-ui.notice>
    @endif
    @foreach ($problems as $kind => $problem)
        @php($failed = BackupStatus::dismissable($kind))
        <x-ui.notice variant="error" wire:key="problem-{{ $kind }}">
            @if ($failed)
                <strong>{{ $failed->label() }} failed on {{ $failed->finished_at->timezone(\App\Support\BusinessDate::timezone())->format('j M Y, H:i') }}.</strong>
                {{ str((string) $failed->detail)->before(': ')->rtrim('.') }}.
                <x-slot:actions>
                    <flux:button size="sm" x-on:click="$flux.modal('dismiss-backup-{{ $failed->id }}').show()">Dismiss</flux:button>
                </x-slot:actions>
            @else
                {{ $problem }}
            @endif
        </x-ui.notice>
        @if ($failed)
            <x-ui.confirm name="dismiss-backup-{{ $failed->id }}" title="Dismiss this alert?" action="dismiss({{ $failed->id }})" confirmLabel="Dismiss alert">
                <p>Do this once you know why it failed. The report stays in the list, with your name.</p>
                <p>You are alerted again if the next one fails, or if none succeeds in time.</p>
            </x-ui.confirm>
        @endif
    @endforeach

    <div class="grid gap-4 sm:grid-cols-2">
        <x-ui.stat label="Last good backup" :hint="$lastBackup?->size_bytes ? Number::fileSize($lastBackup->size_bytes, precision: 1) : null" :tone="$lastBackup ? null : 'danger'">{{ $lastBackup?->finished_at->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') ?? 'None yet' }}</x-ui.stat>
        <x-ui.stat label="Last passed restore check" :hint="$lastCheck?->detail" :tone="$lastCheck ? null : 'danger'">{{ $lastCheck?->finished_at->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') ?? 'None yet' }}</x-ui.stat>
    </div>

    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
        <table class="ba-table ba-table-stack w-full text-sm">
            <caption class="sr-only">Backups and restore checks, newest first</caption>
            <thead><tr><th scope="col">Finished</th><th scope="col">What</th><th scope="col">Result</th><th scope="col">Details</th></tr></thead>
            <tbody>
                @forelse ($reports as $report)
                    <tr wire:key="backup-{{ $report->id }}" class="align-top">
                        <td data-label="Finished" class="whitespace-nowrap">{{ $report->finished_at->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }}</td>
                        <td data-label="What">{{ $report->label() }}<div class="text-xs text-zinc-500">{{ $report->source }}</div></td>
                        <td data-label="Result"><flux:badge size="sm" :color="$report->status === 'OK' ? 'green' : 'red'">{{ $report->status === 'OK' ? 'OK' : 'Failed' }}</flux:badge>
                            @if ($report->dismissed_at)<div class="mt-1 text-xs text-zinc-500">Dismissed by {{ $report->dismisser?->name ?? 'a former member of staff' }}, {{ $report->dismissed_at->timezone(\App\Support\BusinessDate::timezone())->format('j M') }}</div>@endif
                        </td>
                        <td data-label="Details" class="max-w-xl break-words text-xs !whitespace-normal">
                            @if ($report->size_bytes){{ Number::fileSize($report->size_bytes, precision: 1) }} · @endif{{ $report->location }}
                            @if (mb_strlen((string) $report->detail) > 160)
                                <details class="text-zinc-600">
                                    <summary class="cursor-pointer py-1">{{ str($report->detail)->before(': ')->limit(120) }} <span class="underline">Show all</span></summary>
                                    {{ $report->detail }}
                                </details>
                            @elseif ($report->detail)
                                <div class="text-zinc-600">{{ $report->detail }}</div>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="p-0"><x-ui.empty title="No backup has reported yet.">Each nightly backup and weekly restore check appears here.</x-ui.empty></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $reports->links() }}
</div>
