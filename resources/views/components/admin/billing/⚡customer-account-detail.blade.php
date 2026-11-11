<?php

use App\Models\Customer;
use App\Queries\CustomerSnapshot;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component
{
    public Customer $customer;


    public function mount(
        Customer $customer
    ): void {
        $this->customer = $customer->load([
            'connections' => fn ($query) =>
                $query->orderBy('connection_number'),
        ]);
    }

    /** Keep the header's balance current when an adjustment is recorded on this page. */
    #[On('account-adjustment-recorded')]
    public function refreshHeader(): void {}

    public function with(CustomerSnapshot $snapshot): array
    {
        return $snapshot->for($this->customer);
    }
};

?>

<div class="space-y-6">
    <a href="{{ route('admin.customers.index') }}" wire:navigate class="ba-touch-link inline-flex items-center gap-2 text-sm font-medium text-zinc-500 hover:text-zinc-900">
        <flux:icon name="arrow-left" class="size-4" /> Customers
    </a>

    @php
        $readable = $connections->filter(fn ($c) => $c->status === 'ACTIVE' && $c->has_meter);
        $active = $connections->where('status', 'ACTIVE');
        $disconnected = $connections->where('status', 'DISCONNECTED');
        $overdueDays = $overdueSince ? (int) $overdueSince->diffInDays(\App\Support\BusinessDate::today()) : 0;
        $connectionActions = [
            ['label' => 'Record reading', 'icon' => 'clipboard-document-check', 'route' => 'readings.record', 'list' => $readable],
            ['label' => 'Disconnect', 'icon' => 'no-symbol', 'route' => 'admin.disconnections.index', 'list' => $active],
            ['label' => 'Reconnect', 'icon' => 'arrow-path', 'route' => 'admin.reconnections.index', 'list' => $disconnected],
        ];
    @endphp

    {{-- Who this is, where the account stands, and what can be done from here. --}}
    <div class="flex flex-wrap items-start justify-between gap-5">
        <div class="min-w-0 space-y-2">
            <flux:heading size="xl" level="1">{{ $customer->name }}</flux:heading>
            <div class="flex flex-wrap items-center gap-x-4 gap-y-2 text-sm text-zinc-600">
                <span>{{ $customer->customer_number }}</span>
                @if ($customer->phone)<span>{{ $customer->phone }}</span>@endif
                @if ($customer->legacy_customer_id)<span>Spreadsheet ID {{ $customer->legacy_customer_id }}</span>@endif
                <x-ui.status-badge :status="$customer->status" />
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-x-8 gap-y-3 rounded-xl border border-zinc-200 bg-white px-5 py-4">
            <div>
                <div class="text-xs font-medium text-zinc-500">Account balance</div>
                <div class="mt-0.5 text-2xl"><x-ui.money :amount="$balance" balance /></div>
            </div>
            @if (\App\Support\Decimal::compare($overdue, '0') > 0)
                <div>
                    <div class="text-xs font-medium text-zinc-500">Overdue</div>
                    <div class="mt-1 inline-flex items-center gap-1.5 rounded-md bg-amber-50 px-2 py-1 text-sm font-semibold text-amber-800">
                        <x-ui.money :amount="$overdue" /> · {{ $overdueDays }} {{ Str::plural('day', $overdueDays) }}
                    </div>
                </div>
            @endif
        </div>
    </div>

    <div class="flex flex-wrap gap-2">
        <flux:button :href="route('admin.payments.record', ['customer' => $customer->id])" wire:navigate variant="primary" icon="banknotes">Record payment</flux:button>
        @foreach ($connectionActions as $action)
            @if ($action['list']->count() === 1)
                <flux:button :href="route($action['route'], ['connection' => $action['list']->first()->id])" wire:navigate :icon="$action['icon']"
                    :class="$action['label'] === 'Disconnect' ? '!text-red-700' : ''">{{ $action['label'] }}</flux:button>
            @elseif ($action['list']->count() > 1)
                <flux:dropdown>
                    <flux:button :icon="$action['icon']" icon:trailing="chevron-down" :class="$action['label'] === 'Disconnect' ? '!text-red-700' : ''">{{ $action['label'] }}</flux:button>
                    <flux:menu>
                        @foreach ($action['list'] as $connection)
                            <flux:menu.item :href="route($action['route'], ['connection' => $connection->id])" wire:navigate>{{ $connection->connection_number }}</flux:menu.item>
                        @endforeach
                    </flux:menu>
                </flux:dropdown>
            @endif
        @endforeach
        @if ($feeConnectionId)
            <flux:button :href="route('admin.service-fees.index', ['connection' => $feeConnectionId])" wire:navigate icon="wrench-screwdriver">Service fee</flux:button>
        @endif
    </div>

    @if ($disconnected->isNotEmpty())
        <x-ui.notice variant="warning">
            {{ $disconnected->pluck('connection_number')->join(', ', ' and ') }} {{ $disconnected->count() === 1 ? 'is' : 'are' }} disconnected. Water is off until a reconnection is confirmed.
        </x-ui.notice>
    @endif
    @if (\App\Support\Decimal::compare($serviceFeeOutstanding, '0') > 0)
        <x-ui.notice variant="info">New service fee still due: <x-ui.money :amount="$serviceFeeOutstanding" class="font-semibold" />.</x-ui.notice>
    @endif

    {{-- Tabs; the selected tab is kept in the URL so a refresh or shared link reopens it. --}}
    <div
        x-data="{
            tab: new URLSearchParams(location.search).get('tab') || 'summary',
            select(key) { this.tab = key; const url = new URL(location.href); url.searchParams.set('tab', key); history.replaceState(history.state, '', url); },
        }"
        class="space-y-6"
    >
        <div class="flex flex-wrap gap-x-1 border-b border-zinc-200" role="tablist" aria-label="Customer account">
            @foreach (['summary' => 'Summary', 'connections' => 'Connections', 'statement' => 'Statement', 'bills' => 'Bills', 'payments' => 'Payments', 'adjustments' => 'Adjustments', 'messages' => 'Messages'] as $key => $label)
                <button type="button" role="tab" id="tab-{{ $key }}" aria-controls="panel-{{ $key }}"
                    x-on:click="select('{{ $key }}')"
                    x-bind:aria-selected="tab === '{{ $key }}'"
                    x-bind:class="tab === '{{ $key }}' ? 'border-teal-700 text-teal-700' : 'border-transparent text-zinc-600 hover:text-zinc-900'"
                    class="-mb-px whitespace-nowrap border-b-2 px-3 py-2 text-sm font-medium transition">{{ $label }}</button>
            @endforeach
        </div>

        <div x-show="tab === 'summary'" x-cloak role="tabpanel" id="panel-summary" aria-labelledby="tab-summary">
            <livewire:admin.billing.account-summary :customer-id="$customer->id" :key="'account-summary-'.$customer->id" />
        </div>

        <div x-show="tab === 'connections'" x-cloak role="tabpanel" id="panel-connections" aria-labelledby="tab-connections">
            <livewire:admin.customers.customer-connections :customer-id="$customer->id" :key="'account-connections-'.$customer->id" />
        </div>

        <div x-show="tab === 'statement'" x-cloak role="tabpanel" id="panel-statement" aria-labelledby="tab-statement">
            <livewire:admin.billing.account-statement :customer-id="$customer->id" :key="'account-statement-'.$customer->id" />
        </div>

        <div x-show="tab === 'bills'" x-cloak role="tabpanel" id="panel-bills" aria-labelledby="tab-bills">
            <livewire:admin.billing.account-bills :customer-id="$customer->id" :key="'account-bills-'.$customer->id" />
        </div>

        <div x-show="tab === 'payments'" x-cloak role="tabpanel" id="panel-payments" aria-labelledby="tab-payments">
            <livewire:admin.billing.account-payments :customer-id="$customer->id" :key="'account-payments-'.$customer->id" />
        </div>

        <div x-show="tab === 'adjustments'" x-cloak role="tabpanel" id="panel-adjustments" aria-labelledby="tab-adjustments">
            <livewire:admin.billing.record-account-adjustment :customer-id="$customer->id" :key="'account-adjustment-'.$customer->id" />
        </div>

        <div x-show="tab === 'messages'" x-cloak role="tabpanel" id="panel-messages" aria-labelledby="tab-messages">
            <livewire:admin.billing.customer-messages :customer-id="$customer->id" :key="'account-messages-'.$customer->id" />
        </div>

    </div>
</div>
