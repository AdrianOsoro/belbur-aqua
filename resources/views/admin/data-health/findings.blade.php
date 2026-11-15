{{-- The findings of the selected check, with what to do and, for data issues, "Mark as OK". --}}
@php
    $issue = $check->audience() === \App\Health\Check::ISSUE;
    $timezone = \App\Support\BusinessDate::timezone();
@endphp
<section class="overflow-hidden rounded-xl border" aria-labelledby="findings-heading">
    <div class="space-y-3 border-b p-5">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <flux:heading level="2" id="findings-heading" size="lg" tabindex="-1" class="outline-none">{{ $check->label() }}</flux:heading>
                <flux:text class="mt-1">{{ $check->description() }}</flux:text>
            </div>
            @if ($c['count'] > 0)
                <flux:button size="sm" icon="arrow-down-tray" wire:click="export">Export CSV</flux:button>
            @endif
        </div>
        <div class="rounded-lg bg-zinc-50 p-3 text-sm"><strong>What to do:</strong> {{ $check->guidance() }}</div>
        @if ($c['error'])
            <x-ui.notice variant="error">{{ $c['error'] }} Re-run the checks; if it keeps failing, contact support.</x-ui.notice>
        @endif
        <div class="flex flex-wrap items-center justify-between gap-3">
            <flux:text role="status">
                {{ number_format($findings->total()) }} {{ $showAcknowledged ? 'listed, including those marked as OK' : 'to look at' }}
                @if ($c['count'] > $c['open'] + $c['acknowledged'])
                    · first {{ number_format(config('data-health.stored_findings_per_check')) }} of {{ number_format($c['count']) }} shown
                @endif
            </flux:text>
            @if ($issue && $c['acknowledged'] > 0)
                <flux:checkbox wire:model.live="showAcknowledged" label="Show {{ number_format($c['acknowledged']) }} marked as OK" />
            @endif
        </div>
    </div>

    <div class="overflow-x-auto">
        <table class="ba-table ba-table-stack w-full text-sm">
            <caption class="sr-only">{{ $check->label() }}: what was found</caption>
            <thead>
                <tr><th scope="col">Record</th><th scope="col">Customer</th><th scope="col">Found</th><th scope="col">First seen</th><th scope="col">Action</th></tr>
            </thead>
            <tbody>
                @forelse ($findings as $finding)
                    @php($link = $check->link($finding))
                    <tr wire:key="finding-{{ $check->key() }}-{{ $finding->record_id }}" class="align-top">
                        <td data-label="Record">
                            <div class="font-medium">{{ $finding->reference ?? '#'.$finding->record_id }}</div>
                            @if (\Illuminate\Support\Carbon::parse($finding->first_seen_at)->gte($summary['run']->started_at))
                                <flux:badge size="sm" color="sky">New</flux:badge>
                            @endif
                        </td>
                        <td data-label="Customer" class="!whitespace-normal">
                            @if ($finding->customer_id)
                                <a class="ba-touch-link underline" href="{{ route('admin.billing.accounts.show', ['customer' => $finding->customer_id]) }}" wire:navigate>{{ $finding->customer_name }}</a>
                            @else
                                <span class="text-zinc-500">—</span>
                            @endif
                        </td>
                        <td data-label="Found" class="max-w-md !whitespace-normal">
                            <div>{{ $finding->details }}</div>
                            <div class="mt-1 break-words text-xs text-zinc-500">Expected: {{ $finding->expected ?? 'None' }} · Found: {{ $finding->actual ?? 'None' }}</div>
                            @if ($finding->acknowledged_reason)
                                <div class="mt-1 text-xs text-green-800">Marked as OK by {{ $finding->acknowledged_by_name }}: {{ $finding->acknowledged_reason }}</div>
                            @endif
                        </td>
                        <td data-label="First seen" class="whitespace-nowrap text-zinc-600">{{ \Illuminate\Support\Carbon::parse($finding->first_seen_at)->timezone($timezone)->format('j M Y') }}</td>
                        <td data-label="Action" class="space-y-2 !whitespace-normal">
                            @if ($link)
                                <a class="ba-tap block underline" href="{{ $link['url'] }}" wire:navigate>{{ $link['label'] }}</a>
                            @endif
                            @if (($finding->customer_id ?? null) !== null && $check->audience() === \App\Health\Check::ISSUE)
                                <a class="ba-tap block text-teal-700 underline" href="{{ route('admin.jobs.index', ['new' => 1, 'customer' => $finding->customer_id, 'type' => in_array($check->key(), ['unusual_consumption', 'zero_consumption', 'estimated_reading', 'meter_access_problem'], true) ? 'METER_CHECK' : 'OTHER', 'title' => Str::limit($check->label().': '.$finding->reference, 190, '')]) }}" wire:navigate>Raise a job</a>
                            @endif
                            @if ($issue)
                                @if ($finding->acknowledged_reason)
                                    <button type="button" class="ba-tap-button text-sm underline" wire:click="unacknowledge('{{ $finding->record_id }}')">Undo “OK”</button>
                                @elseif ($acknowledging === (string) $finding->record_id)
                                    <form wire:submit="acknowledge" class="w-64 space-y-2">
                                        <flux:input wire:model="reason" size="sm" placeholder="Why is this OK?" aria-label="Why is this OK?" />
                                        <flux:error name="reason" />
                                        <div class="flex gap-2">
                                            <flux:button size="sm" type="submit" variant="primary">Mark as OK</flux:button>
                                            <flux:button size="sm" type="button" variant="ghost" wire:click="cancelAcknowledging">Cancel</flux:button>
                                        </div>
                                    </form>
                                @else
                                    <button type="button" class="ba-tap-button block text-sm underline" wire:click="startAcknowledging('{{ $finding->record_id }}')">Mark as OK</button>
                                @endif
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="p-0"><div class="ba-empty"><strong>Nothing to look at here.</strong><span>Everything this check found has been marked as OK.</span></div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($findings->hasPages())
        <div class="border-t p-4">{{ $findings->links() }}</div>
    @endif
</section>
