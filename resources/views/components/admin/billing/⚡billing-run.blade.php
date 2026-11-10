<?php

use App\Queries\BillingRun;
use App\Services\BillingPeriodService;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    /** Billing month as YYYY-MM. */
    #[Url]
    public string $month = '';

    public string $reason = '';

    public function mount(): void
    {
        if (! $this->validMonth($this->month)) {
            $this->month = BusinessDate::today()->format('Y-m');
        }
    }

    public function updatedMonth(): void
    {
        if (! $this->validMonth($this->month)) {
            $this->month = BusinessDate::today()->format('Y-m');
        }
        $this->reset('reason');
        $this->resetValidation();
        $this->resetPage('missingPage');
    }

    public function closeMonth(BillingPeriodService $periods): void
    {
        $this->resetValidation();
        $periods->close($this->period(), Auth::user(), $this->reason);
        $this->reset('reason');
        $this->dispatch('toast', message: $this->period()->format('F Y').' is closed. Its bills can no longer change.', type: 'success');
    }

    public function reopenMonth(BillingPeriodService $periods): void
    {
        $this->resetValidation();
        $periods->reopen($this->period(), Auth::user(), $this->reason);
        $this->reset('reason');
        $this->dispatch('toast', message: $this->period()->format('F Y').' is open again.', type: 'warning');
    }

    public function with(BillingRun $run): array
    {
        $period = $this->period();
        $summary = $run->summary($period);
        $readingDate = min($period->endOfMonth(), BusinessDate::today());

        return [
            'summary' => $summary,
            'missing' => $run->missingReadings($period),
            'events' => $summary['billing_period']?->events()->with('actedBy:id,name')->limit(10)->get() ?? collect(),
            'periodLabel' => $period->format('F Y'),
            'readingDate' => $readingDate->toDateString(),
            'maxMonth' => BusinessDate::today()->format('Y-m'),
        ];
    }

    private function period(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m', $this->month)->startOfMonth();
    }

    private function validMonth(string $month): bool
    {
        return preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $month) === 1
            && $month <= BusinessDate::today()->format('Y-m');
    }
};
?>

<div class="space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl">Billing run</flux:heading>
            <flux:text class="mt-2">Check a month's bills, record any missing meter readings, then close the month so its bills cannot change.</flux:text>
        </div>
        <flux:input type="month" wire:model.live="month" label="Billing month" max="{{ $maxMonth }}" class="w-48" />
    </div>

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div class="rounded-xl border p-4">
            <div class="text-sm text-zinc-500">Status</div>
            <div class="mt-1">
                <flux:badge :color="$summary['status'] === 'CLOSED' ? 'zinc' : 'green'">{{ $summary['status'] === 'CLOSED' ? 'Closed' : 'Open' }}</flux:badge>
            </div>
        </div>
        <div class="rounded-xl border p-4">
            <div class="text-sm text-zinc-500">Bills issued</div>
            <div class="mt-1 text-xl font-semibold">{{ number_format($summary['bills']) }}</div>
        </div>
        <div class="rounded-xl border p-4">
            <div class="text-sm text-zinc-500">Total billed</div>
            <div class="mt-1 text-xl font-semibold">KES {{ number_format((float) $summary['total_charges'], 2) }}</div>
        </div>
        <div class="rounded-xl border p-4">
            <div class="text-sm text-zinc-500">Connections missing a reading</div>
            <div class="mt-1 text-xl font-semibold {{ $summary['missing_readings'] > 0 ? 'text-amber-600' : '' }}">{{ number_format($summary['missing_readings']) }}</div>
        </div>
    </div>

    <section class="space-y-3 rounded-xl border p-5" aria-labelledby="missing-readings">
        <flux:heading id="missing-readings" size="lg">Missing billing readings · {{ $periodLabel }}</flux:heading>
        @if ($missing->total() === 0)
            <flux:text>Every active connection has a billing reading or bill for this month.</flux:text>
        @else
            <flux:text>Active connections with a meter installed this month but no billing reading yet. Recording one issues its bill.</flux:text>
            <div class="overflow-x-auto rounded-lg border">
                <table class="min-w-full text-left text-sm">
                    <thead class="bg-zinc-50 dark:bg-zinc-800">
                        <tr><th class="p-2">Connection</th><th class="p-2">Zone</th><th class="p-2">Customer</th><th class="p-2"></th></tr>
                    </thead>
                    <tbody>
                        @foreach ($missing as $connection)
                            <tr class="border-t" wire:key="missing-{{ $connection->id }}">
                                <td class="p-2 font-mono">{{ $connection->connection_number }}</td>
                                <td class="p-2">{{ $connection->zone ?? '—' }}</td>
                                <td class="p-2">{{ $connection->customer_name }} <span class="text-zinc-500">· {{ $connection->customer_number }}</span></td>
                                <td class="p-2 text-right">
                                    @if ($summary['status'] !== 'CLOSED')
                                        <flux:button size="sm" :href="route('readings.record', ['connection' => $connection->id, 'readingDate' => $readingDate])">Record reading</flux:button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $missing->links() }}
        @endif
    </section>

    <section class="space-y-3 rounded-xl border p-5" aria-labelledby="month-close">
        @if ($summary['status'] === 'CLOSED')
            <flux:heading id="month-close" size="lg">Reopen {{ $periodLabel }}</flux:heading>
            <flux:text>Closed {{ $summary['billing_period']?->closed_at?->format('j M Y H:i') }} by {{ $summary['billing_period']?->closedBy?->name ?? '—' }}. Reopening allows new bills and corrections for this month again.</flux:text>
            <flux:textarea wire:model="reason" label="Reason for reopening" rows="2" />
            <flux:button variant="danger" wire:click="reopenMonth" wire:confirm="Reopen {{ $periodLabel }}? Its bills will be editable again.">Reopen month</flux:button>
        @else
            <flux:heading id="month-close" size="lg">Close {{ $periodLabel }}</flux:heading>
            <flux:text>After closing, no new bills can be issued for this month and readings that would change its bills cannot be corrected. Corrections then belong in an account adjustment in an open month.</flux:text>
            @if ($summary['missing_readings'] > 0)
                <flux:textarea wire:model="reason" label="Reason for closing with {{ $summary['missing_readings'] }} missing reading(s)" rows="2" />
            @endif
            <flux:button variant="primary" wire:click="closeMonth" wire:confirm="Close {{ $periodLabel }}? Its bills will be frozen.">Close month</flux:button>
        @endif
        @error('reason')<flux:text class="text-red-600">{{ $message }}</flux:text>@enderror
        @error('month')<flux:text class="text-red-600">{{ $message }}</flux:text>@enderror
    </section>

    @if ($events->isNotEmpty())
        <section class="space-y-2 rounded-xl border p-5" aria-labelledby="month-history">
            <flux:heading id="month-history" size="lg">History</flux:heading>
            <ul class="divide-y text-sm">
                @foreach ($events as $event)
                    <li class="py-2" wire:key="event-{{ $event->id }}">
                        <span class="font-medium">{{ $event->action === 'CLOSE' ? 'Closed' : 'Reopened' }}</span>
                        · {{ $event->created_at->format('j M Y H:i') }} · {{ $event->actedBy?->name }}
                        @if ($event->reason) · {{ $event->reason }} @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
