{{-- Part of the admin.customers.manage-customers Livewire component; shares its state.
     How the customer base stands. Every card is a shortcut that filters the list below. --}}
@php
    $settled = max(0, $stats['total'] - $stats['owing'] - $stats['credit']);
    $share = fn (int $count) => $stats['total'] > 0 ? round($count / $stats['total'] * 100, 1) : 0;
    $isGroup = fn (string $status, string $connection, string $balance, string $flagValue = '') => $customerStatusFilter === $status
        && $connectionFilter === $connection && $balanceFilter === $balance && $flag === $flagValue && $search === '' && $zone === '';
    // Money goes in raw and is shown with x-ui.money; counts are formatted here.
    $cards = [
        ['group' => 'all', 'label' => 'Active customers', 'count' => $stats['total'], 'note' => number_format($stats['connected']).' with water on', 'tone' => null, 'on' => $isGroup('ACTIVE', 'ALL', 'ALL')],
        ['group' => 'owing', 'label' => 'Owing', 'money' => (string) $stats['total_outstanding'], 'note' => number_format($stats['owing']).' '.Str::plural('customer', $stats['owing']), 'tone' => null, 'on' => $isGroup('ACTIVE', 'ALL', 'OWING')],
        ['group' => 'credit', 'label' => 'In credit', 'money' => (string) $stats['total_credit'], 'note' => number_format($stats['credit']).' '.Str::plural('customer', $stats['credit']), 'tone' => 'success', 'on' => $isGroup('ACTIVE', 'ALL', 'CREDIT')],
        ['group' => 'disconnected', 'label' => 'Disconnected', 'count' => $stats['disconnected'], 'note' => 'water is off', 'tone' => null, 'on' => $isGroup('ACTIVE', 'DISCONNECTED', 'ALL')],
        // Red only when someone is actually due: it means act now.
        ['group' => 'due_disconnection', 'label' => 'Due for disconnection', 'count' => $attention['due_disconnection'], 'note' => config('billing.collections.disconnect_after_days', 30).'+ days overdue', 'tone' => $attention['due_disconnection'] > 0 ? 'danger' : null, 'on' => $flag === 'due_disconnection'],
    ];
    $shortcuts = [
        ['group' => 'no_phone', 'label' => 'No working phone number', 'count' => $attention['no_phone'], 'icon' => 'phone-x-mark'],
        ['group' => 'estimated', 'label' => 'Last bill estimated', 'count' => $attention['estimated'], 'icon' => 'calculator'],
        ['group' => 'inactive', 'label' => 'Inactive customers', 'count' => $stats['inactive'], 'icon' => 'archive-box'],
    ];
@endphp

<section aria-label="Customer summary" class="space-y-4">
    <div class="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-5">
        @foreach ($cards as $card)
            <x-ui.stat :label="$card['label']" :hint="$card['note']" :tone="$card['tone']" :pressed="$card['on']"
                wire:click="show('{{ $card['group'] }}')" :class="$loop->last ? 'col-span-2 md:col-span-1' : ''">
                @isset($card['money'])
                    <x-ui.money :amount="$card['money']" />
                @else
                    {{ number_format($card['count']) }}
                @endisset
            </x-ui.stat>
        @endforeach
    </div>

    <div class="ba-card flex flex-col gap-4 p-4 lg:flex-row lg:items-center">
        {{-- Account health: the share of active customers owing, settled and in credit. --}}
        <div class="min-w-0 flex-1">
            <div class="flex items-baseline justify-between text-xs">
                <span class="font-semibold text-zinc-800">Account health</span>
                <span class="text-zinc-500">{{ $share($settled + $stats['credit']) }}% settled or in credit</span>
            </div>
            <div class="mt-2 flex h-2.5 gap-[2px] overflow-hidden rounded-full bg-surface-muted" role="img"
                aria-label="{{ $stats['owing'] }} owing, {{ $settled }} settled, {{ $stats['credit'] }} in credit">
                <span class="bg-amber-400" style="width: {{ $share($stats['owing']) }}%"></span>
                <span class="bg-zinc-300" style="width: {{ $share($settled) }}%"></span>
                <span class="bg-green-500" style="width: {{ $share($stats['credit']) }}%"></span>
            </div>
            <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-zinc-600">
                <span><span class="mr-1 inline-block size-2 rounded-full bg-amber-400"></span>Owing {{ number_format($stats['owing']) }}</span>
                <span><span class="mr-1 inline-block size-2 rounded-full bg-zinc-300"></span>Settled {{ number_format($settled) }}</span>
                <span><span class="mr-1 inline-block size-2 rounded-full bg-green-500"></span>In credit {{ number_format($stats['credit']) }}</span>
            </div>
        </div>
        <div class="flex flex-wrap gap-2 lg:justify-end" role="group" aria-label="Needs attention">
            @foreach ($shortcuts as $shortcut)
                @php $on = $shortcut['group'] === 'inactive' ? $customerStatusFilter === 'INACTIVE' : $flag === $shortcut['group']; @endphp
                <button type="button" wire:click="show('{{ $shortcut['group'] }}')" aria-pressed="{{ $on ? 'true' : 'false' }}"
                    @class([
                        'inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-medium transition',
                        'border-accent bg-accent text-white' => $on,
                        'border-amber-200 bg-amber-50 text-amber-900 hover:border-amber-400' => ! $on && $shortcut['count'] > 0 && $shortcut['group'] !== 'inactive',
                        'border-line bg-white text-zinc-700 hover:border-zinc-400' => ! $on && ($shortcut['count'] === 0 || $shortcut['group'] === 'inactive'),
                    ])>
                    <flux:icon :name="$shortcut['icon']" variant="micro" class="size-3.5" />
                    {{ $shortcut['label'] }} <span class="tabular-nums opacity-80">{{ number_format($shortcut['count']) }}</span>
                </button>
            @endforeach
        </div>
    </div>
</section>
