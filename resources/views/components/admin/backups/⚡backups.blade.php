<?php

use App\Models\BackupReport;
use App\Support\BackupStatus;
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

    /** @return array<string, mixed> */
    public function with(): array
    {
        return [
            'reports' => \App\Support\Paging::within($this, fn () => BackupReport::query()->latest('finished_at')->latest('id')->paginate(30)),
            'lastBackup' => BackupReport::latestOf(BackupReport::BACKUP, okOnly: true),
            'lastCheck' => BackupReport::latestOf(BackupReport::RESTORE_CHECK, okOnly: true),
            'backupProblem' => BackupStatus::backupProblem(),
            'checkProblem' => BackupStatus::restoreCheckProblem(),
            'reporting' => strlen((string) config('backup.report_token')) >= 32,
        ];
    }
};
?>

<div class="space-y-6">
    <x-ui.page-header title="Backups" description="The database is backed up every night by a script on the server, and once a week the newest backup is restored into a scratch database and checked. This page shows what that script reported." />

    @if (! $reporting)
        <x-ui.notice variant="warning">
            <strong>Backups are not reporting here.</strong> Ask your system administrator to set up the nightly backup on the server.
        </x-ui.notice>
    @endif
    @foreach (array_filter([$backupProblem, $checkProblem]) as $problem)
        <x-ui.notice variant="error">{{ $problem }}</x-ui.notice>
    @endforeach

    <div class="grid gap-4 sm:grid-cols-2">
        <div class="rounded-xl border p-4">
            <div class="text-xs font-medium text-zinc-500">Last good backup</div>
            <div class="mt-1 text-lg font-semibold">{{ $lastBackup?->finished_at->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') ?? 'None yet' }}</div>
            @if ($lastBackup?->size_bytes)<div class="text-xs text-zinc-500">{{ Number::fileSize($lastBackup->size_bytes, precision: 1) }}</div>@endif
        </div>
        <div class="rounded-xl border p-4">
            <div class="text-xs font-medium text-zinc-500">Last passed restore check</div>
            <div class="mt-1 text-lg font-semibold">{{ $lastCheck?->finished_at->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') ?? 'None yet' }}</div>
            @if ($lastCheck?->detail)<div class="text-xs text-zinc-500">{{ $lastCheck->detail }}</div>@endif
        </div>
    </div>

    <div class="overflow-x-auto rounded-xl border">
        <table class="min-w-full text-left text-sm">
            <thead class="bg-zinc-50"><tr><th class="p-3">Finished</th><th class="p-3">What</th><th class="p-3">Result</th><th class="p-3">Details</th></tr></thead>
            <tbody class="divide-y">
                @forelse ($reports as $report)
                    <tr wire:key="backup-{{ $report->id }}" class="align-top">
                        <td class="p-3 whitespace-nowrap">{{ $report->finished_at->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }}</td>
                        <td class="p-3">{{ $report->kind === 'BACKUP' ? 'Nightly backup' : 'Restore check' }}<div class="text-xs text-zinc-500">{{ $report->source }}</div></td>
                        <td class="p-3"><flux:badge size="sm" :color="$report->status === 'OK' ? 'green' : 'red'">{{ $report->status === 'OK' ? 'OK' : 'Failed' }}</flux:badge></td>
                        <td class="p-3 max-w-xl text-xs">
                            @if ($report->size_bytes){{ Number::fileSize($report->size_bytes, precision: 1) }} · @endif{{ $report->location }}
                            @if ($report->detail)<div class="text-zinc-600">{{ $report->detail }}</div>@endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="p-0"><div class="ba-empty"><strong>No backup has reported yet.</strong><span>Each nightly backup and weekly restore check appears here.</span></div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $reports->links() }}
</div>
