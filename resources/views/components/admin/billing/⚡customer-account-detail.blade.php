<?php

use App\Livewire\CustomerEditingComponent;
use App\Models\Customer;
use App\Models\CustomerNote;
use App\Queries\CustomerDirectory;
use App\Queries\CustomerSnapshot;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * A customer's page: who they are, where their account stands, what needs attention, every action
 * that applies to them, and every record in tabs. Opened from the Customers list, which passes its
 * filters (?list[...]) so Previous / Next walk the same list.
 */
new class extends CustomerEditingComponent
{
    public Customer $customer;

    /** @var array<string, string> the Customers list this page was opened from */
    #[Locked]
    public array $list = [];

    #[Locked]
    public ?int $previousId = null;

    #[Locked]
    public ?int $nextId = null;

    #[Locked]
    public ?int $position = null;

    #[Locked]
    public int $listTotal = 0;

    /** Opened to add a connection (?add=connection): the Connections tab starts with its form open. */
    #[Locked]
    public bool $addConnection = false;

    /** Opened straight after the customer was added (?new=1): says so, and what comes next. */
    #[Locked]
    public bool $justAdded = false;

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function mount(Customer $customer): void
    {
        $this->customer = $customer;
        \App\Http\Controllers\CustomerLookupController::remember($customer->id);
        $this->list = collect((array) request()->query('list', []))
            ->only(['search', 'status', 'connection', 'balance', 'sort', 'zone', 'flag'])
            ->map(fn ($value) => is_scalar($value) ? (string) $value : '')->filter(fn ($value) => $value !== '')->all();
        $this->locate();
        if (request()->boolean('edit')) {
            $this->editCustomer($customer->id);
        }
        $this->addConnection = request()->query('add') === 'connection';
        $this->justAdded = request()->boolean('new');
    }

    /** Where this customer sits in the list they came from, for Previous / Next. */
    private function locate(): void
    {
        $ids = app(CustomerDirectory::class)->ids($this->list);
        $index = array_search($this->customer->id, $ids, true);
        if ($index === false) {
            return;
        }
        $this->position = $index + 1;
        $this->listTotal = count($ids);
        $this->previousId = $ids[$index - 1] ?? null;
        $this->nextId = $ids[$index + 1] ?? null;
    }

    /** Keep the header current when something on the page changes the account. */
    #[On('account-adjustment-recorded')]
    #[On('customer-notes-changed')]
    #[On('connection-created')]
    public function refreshHeader(): void
    {
        $this->customer->refresh();
    }

    protected function customerSaved(Customer $customer, string $message): void
    {
        $this->customer = $customer->fresh();
    }

    /** @return array<string, mixed> */
    public function with(CustomerSnapshot $snapshot, CustomerDirectory $directory): array
    {
        $this->customer->loadMissing(['connections' => fn ($query) => $query->orderBy('connection_number')]);

        return $snapshot->for($this->customer) + [
            'lastPayment' => $directory->lastPayments([$this->customer->id])->get($this->customer->id),
            'pinned' => CustomerNote::query()->where('customer_id', $this->customer->id)->where('pinned', true)->latest('id')->limit(2)->get(),
            'estimated' => $directory->flagged('estimated')->where('customer_id', $this->customer->id)->exists(),
            'interruptions' => \App\Models\ServiceInterruption::query()->unresolved()->where('starts_at', '<=', \App\Support\BusinessDate::instant(now()->addDays(7)))->get(),
            'openJobs' => \App\Models\WorkOrder::query()->open()->where('customer_id', $this->customer->id)->latest('id')->limit(5)->get(),
            'onPlan' => \App\Models\PaymentArrangement::query()->where('customer_id', $this->customer->id)->where('status', 'ACTIVE')->exists(),
            'onHold' => app(\App\Services\CollectionAgreementService::class)->activeHolds()->where('customer_id', $this->customer->id)->first(),
        ];
    }
};

?>

@php
    $readable = $connections->filter(fn ($c) => $c->status === 'ACTIVE' && $c->has_meter);
    $active = $connections->where('status', 'ACTIVE');
    $disconnected = $connections->where('status', 'DISCONNECTED');
    $overdueDays = $overdueSince ? (int) $overdueSince->diffInDays(\App\Support\BusinessDate::today()) : 0;
    $zones = $connections->pluck('zone')->filter()->unique()->join(', ');
    $addresses = $connections->pluck('address')->map(fn ($a) => \App\Models\Connection::usableAddress($a))->filter()->unique()->join('; ');
    $digits = preg_replace('/[^0-9+]/', '', (string) $customer->phone);
    $reachable = strlen(preg_replace('/\D/', '', (string) $customer->phone)) >= 9;
    $initials = collect(preg_split('/\s+/', trim($customer->name)))->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->join('');
    $listQuery = $list === [] ? [] : ['list' => $list];
    $connectionActions = [
        ['label' => 'Record reading', 'icon' => 'clipboard-document-check', 'route' => 'readings.record', 'list' => $readable],
        ['label' => 'Disconnect', 'icon' => 'no-symbol', 'route' => 'admin.disconnections.index', 'list' => $active],
        ['label' => 'Reconnect', 'icon' => 'arrow-path', 'route' => 'admin.reconnections.index', 'list' => $disconnected],
    ];
    $flags = array_filter([
        $disconnected->isNotEmpty() ? ['red', 'no-symbol', $disconnected->pluck('connection_number')->join(', ', ' and ').' '.($disconnected->count() === 1 ? 'is' : 'are').' disconnected. Water is off until a reconnection is confirmed.'] : null,
        ($outage = $interruptions->first(fn ($i) => $connections->contains(fn ($c) => $i->affects($c->zone)))) ? ['red', 'bolt-slash', ($outage->hasStarted() ? 'No water in ' : 'Interruption planned for ').$outage->zonesLabel().': '.$outage->cause.'.'] : null,
        $onPlan ? ['blue', 'calendar', 'On a payment plan: no reminders or disconnection while it is kept.'] : null,
        $onHold ? ['blue', 'pause-circle', 'Collections paused until '.$onHold->until->format('j M Y').': '.$onHold->reason] : null,
        // Same rule, same figures as the Disconnections list (one definition, so the two cannot disagree).
        // The list's own row: its amount is what is overdue past the disconnection days, as in the warning text
        // (all overdue water, a bigger figure, was shown here).
        $active->isNotEmpty() && ($due = app(\App\Queries\CollectionsWorklist::class)->dueForDisconnection([$customer->id])->where('customers.id', $customer->id)->first()) !== null
            // (Said as part of the overdue figure above it: "KES 48,112 overdue" under "Overdue KES 50,902" read as two
            // answers to one question.)
            ? ['red', 'exclamation-triangle', 'Due for disconnection: KES '.\App\Support\Decimal::format((string) $due->overdue).' of what is overdue has been unpaid for '.config('billing.collections.disconnect_after_days', 30).'+ days, since '.\Carbon\CarbonImmutable::parse($due->since)->format('j M Y').'.'] : null,
        $estimated ? ['amber', 'calculator', 'The last bill used an estimated reading. Read the meter on the next round.'] : null,
        ! $reachable ? ['amber', 'phone-x-mark', 'No usable phone number, so this customer gets no texts.'] : null,
        \App\Support\Decimal::compare($serviceFeeOutstanding, '0') > 0 ? ['blue', 'wrench-screwdriver', 'New service fee still due: KES '.\App\Support\Decimal::format($serviceFeeOutstanding).'.'] : null,
        $customer->sms_opt_out ? ['zinc', 'speaker-x-mark', 'Asked not to receive announcements. Bills and receipts are still texted.'] : null,
        $connections->isEmpty() ? ['zinc', 'link-slash', 'No water connection yet.'] : null,
    ]);
    $flagTones = ['red' => 'border-red-200 bg-red-50 text-red-900', 'amber' => 'border-amber-200 bg-amber-50 text-amber-900', 'blue' => 'border-blue-200 bg-blue-50 text-blue-900', 'zinc' => 'border-zinc-200 bg-surface-subtle text-zinc-700'];
@endphp

<div class="space-y-8">
    {{-- Back to the list, and Previous / Next through it --}}
    <div class="flex flex-wrap items-center justify-between gap-3 text-sm">
        <a href="{{ route('admin.customers.index', array_filter([
                'search' => $list['search'] ?? null, 'status' => $list['status'] ?? null, 'connection' => $list['connection'] ?? null,
                'balance' => $list['balance'] ?? null, 'sort' => $list['sort'] ?? null, 'zone' => $list['zone'] ?? null, 'flag' => $list['flag'] ?? null,
            ])) }}" wire:navigate class="ba-touch-link inline-flex items-center gap-2 font-medium text-zinc-500 hover:text-zinc-900"><flux:icon name="arrow-left" class="size-4" />Customers</a>
        @if ($position)
            {{-- ← and → step through the list only when nothing has focus: on a tab, a radio group, a button or
                 in an open dialog the arrow keys belong to that control (it used to open a different customer). --}}
            <nav class="flex items-center gap-2" aria-label="Move through the customer list"
                x-data
                x-on:keydown.window="
                    if (($event.target !== document.body && $event.target !== document.documentElement) || document.querySelector('dialog[open]') || $event.metaKey || $event.ctrlKey || $event.altKey || $event.shiftKey) return;
                    const step = { ArrowLeft: 'previous', ArrowRight: 'next' }[$event.key];
                    const link = step && $el.querySelector('a[data-step=' + step + ']');
                    if (link) { $event.preventDefault(); link.click(); }
                ">
                <span class="text-zinc-500 tabular-nums">{{ number_format($position) }} of {{ number_format($listTotal) }}</span>
                <flux:button size="sm" icon="chevron-left" :href="$previousId ? route('admin.billing.accounts.show', ['customer' => $previousId] + $listQuery) : null" wire:navigate :disabled="! $previousId" aria-label="Previous customer" data-step="previous" />
                <flux:button size="sm" icon="chevron-right" :href="$nextId ? route('admin.billing.accounts.show', ['customer' => $nextId] + $listQuery) : null" wire:navigate :disabled="! $nextId" aria-label="Next customer" data-step="next" />
            </nav>
        @endif
    </div>

    {{-- Who they are, where the account and the water stand, and what to do: one block, read top to bottom. --}}
    @php
        $isOverdue = \App\Support\Decimal::compare($overdue, '0') > 0;
        [$waterTone, $waterText] = match (true) {
            $connections->isEmpty() => ['bg-surface-muted text-zinc-700', 'No water connection'],
            $active->isEmpty() && $disconnected->isNotEmpty() => ['bg-red-50 text-red-800', 'Water off: disconnected'],
            $disconnected->isNotEmpty() => ['bg-amber-50 text-amber-800', 'Water on · '.$disconnected->count().' of '.$connections->count().' connections off'],
            default => ['bg-green-50 text-green-800', 'Water on'],
        };
    @endphp
    <header class="ba-card overflow-hidden">
        <div class="grid items-start gap-6 p-5 lg:grid-cols-[minmax(0,1fr)_minmax(16rem,22rem)]">
            <div class="flex min-w-0 gap-4">
                <div class="flex size-14 shrink-0 items-center justify-center rounded-2xl bg-accent text-lg font-semibold text-white" aria-hidden="true">{{ $initials }}</div>
                <div class="min-w-0 space-y-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <flux:heading size="xl" level="1" class="min-w-0 wrap-anywhere">{{ $customer->name }}</flux:heading>
                        <x-ui.status-badge :status="$customer->status" />
                    </div>
                    <dl class="flex flex-wrap gap-x-5 gap-y-1 text-sm text-zinc-600">
                    <div><dt class="sr-only">Customer number</dt><dd class="font-medium text-zinc-800">{{ $customer->customer_number }}</dd></div>
                    <div><dt class="sr-only">Phone</dt><dd>
                        @if ($customer->phone)
                            {{ $customer->phone }}
                            <a class="ba-tap ml-1 font-medium text-accent hover:underline" href="tel:{{ $digits }}">Call</a>
                            @if ($reachable)<button type="button" class="ba-tap ml-3 font-medium text-accent hover:underline" x-on:click="$dispatch('open-customer-tab', { tab: 'messages' })">Text</button>@endif
                        @else
                            <span class="text-amber-700">No phone number</span>
                        @endif
                    </dd></div>
                    @if ($zones !== '')<div><dt class="sr-only">Zone</dt><dd><flux:icon name="map-pin" variant="micro" class="inline size-4 text-zinc-400" /> {{ $zones }}</dd></div>@endif
                    </dl>
                    <p class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-sm font-medium {{ $waterTone }}"><flux:icon name="beaker" variant="micro" class="size-4" aria-hidden="true" />{{ $waterText }}</p>
                {{-- What to tell a customer on the phone; copied in one click. Both ways when there are two Paybills. --}}
                @foreach (\App\Support\PaymentInstructions::ways($customer) as $way)
                @php
                    $payTo = 'Paybill '.$way['paybill'].', Account '.$way['account'];
                @endphp
                <div class="inline-flex items-center gap-2 rounded-lg bg-accent-soft px-3 py-1.5 text-sm text-accent-strong"
                    x-data="{ copied: false }">
                    <flux:icon name="device-phone-mobile" variant="micro" class="size-4 shrink-0" />
                    <span>{{ $loop->first ? 'Pays to' : 'or to' }} <strong class="font-semibold wrap-anywhere">{{ $payTo }}</strong></span>
                    <button type="button" class="ba-tap text-xs font-medium underline"
                        x-on:click="navigator.clipboard?.writeText(@js($payTo)); copied = true; setTimeout(() => copied = false, 1500)"
                        x-text="copied ? 'Copied' : 'Copy'">Copy</button>
                </div>
                @endforeach
                    <details class="group text-sm">
                        <summary class="ba-touch-link inline-flex cursor-pointer list-none items-center gap-1 font-medium text-zinc-600 hover:text-zinc-900 [&::-webkit-details-marker]:hidden">More details <flux:icon name="chevron-down" variant="micro" class="size-4 transition group-open:rotate-180" /></summary>
                        <dl class="mt-2 grid gap-x-5 gap-y-1 text-zinc-600 sm:grid-cols-2">
                    @if ($addresses !== '')<div><dt class="sr-only">Address</dt><dd>{{ $addresses }}</dd></div>@endif
                    <div><dt class="sr-only">Customer since</dt><dd>Since {{ $customer->created_at?->timezone(\App\Support\BusinessDate::timezone())->format('M Y') }}</dd></div>
                    @if ($customer->previous_customer_number)<div><dt class="sr-only">Previous customer number</dt><dd>Was {{ $customer->previous_customer_number }} (payments to it still match)</dd></div>@endif
                    @if ($customer->legacy_customer_id)<div><dt class="sr-only">Spreadsheet ID</dt><dd>Sheet ID {{ $customer->legacy_customer_id }}</dd></div>@endif
                    @if ($customer->alt_phone)<div><dt class="sr-only">Second phone</dt><dd>Also {{ $customer->alt_phone }} <a class="ba-tap font-medium text-accent hover:underline" href="tel:{{ preg_replace('/[^0-9+]/', '', $customer->alt_phone) }}">Call</a></dd></div>@endif
                    @if ($customer->kind !== 'PERSON')<div><dt class="sr-only">Kind</dt><dd>{{ $customer->kind === 'BUSINESS' ? 'Business' : 'Institution' }}</dd></div>@endif
                    @if ($customer->id_number)<div><dt class="sr-only">ID</dt><dd>ID {{ $customer->id_number }}</dd></div>@endif
                    @if ($customer->email)<div><dt class="sr-only">Email</dt><dd><a class="hover:underline" href="mailto:{{ $customer->email }}">{{ $customer->email }}</a></dd></div>@endif
                    @if ($customer->landlord_name || $customer->landlord_phone)<div><dt class="sr-only">Landlord</dt><dd>Landlord: {{ $customer->landlord_name }}@if ($customer->landlord_phone) · <a class="font-medium text-accent hover:underline" href="tel:{{ preg_replace('/[^0-9+]/', '', $customer->landlord_phone) }}">{{ $customer->landlord_phone }}</a>@endif</dd></div>@endif
                
                        </dl>
                    </details>
                </div>
            </div>

            {{-- The account: the balance first and largest, then what is overdue and the last payment. --}}
            <div class="rounded-xl bg-surface-subtle p-4">
                <p class="text-sm text-zinc-600">Account balance</p>
                <p class="mt-1 text-2xl font-semibold tracking-tight text-ink"><x-ui.money :amount="$balance" balance /></p>
                <dl class="mt-4 grid grid-cols-2 gap-3 text-sm">
                    <div>
                        <dt class="text-zinc-600">Overdue</dt>
                        <dd @class(['mt-0.5 font-semibold', 'text-amber-800' => $isOverdue, 'text-zinc-500 font-normal' => ! $isOverdue])>
                            @if ($isOverdue)<x-ui.money :amount="$overdue" /><span class="block text-xs font-normal text-zinc-600">{{ $overdueDays }} {{ Str::plural('day', $overdueDays) }}</span>@else Nothing overdue @endif
                        </dd>
                    </div>
                    <div>
                        <dt class="text-zinc-600">Last payment</dt>
                        <dd class="mt-0.5 font-semibold text-ink">
                            @if ($lastPayment)<x-ui.money :amount="(string) $lastPayment->amount" /><span class="block text-xs font-normal text-zinc-600">{{ \Carbon\CarbonImmutable::parse($lastPayment->paid_at, 'UTC')->setTimezone(\App\Support\BusinessDate::timezone())->format('j M Y') }}</span>@else<span class="font-normal text-zinc-500">None yet</span>@endif
                        </dd>
                    </div>
                </dl>
            </div>
        </div>

        {{-- Everything that can be done for this customer, at the foot of the same block --}}
        <div class="flex flex-wrap gap-2 border-t border-line bg-surface-subtle/60 px-5 py-3">
        <flux:button :href="route('admin.payments.record', ['customer' => $customer->id])" wire:navigate variant="primary" icon="banknotes">Record payment</flux:button>
        @if (\App\Mpesa\PayPrompts::available())
            <livewire:admin.payments.mpesa-prompt :customer-id="$customer->id" :key="'mpesa-prompt-'.$customer->id" />
        @endif
        <flux:button icon="chat-bubble-left-right" x-on:click="$dispatch('open-customer-tab', { tab: 'messages' })">Send message</flux:button>
        @foreach ($connectionActions as $action)
            @continue($action['label'] !== 'Record reading')
            @if ($action['list']->count() === 1)
                <flux:button :href="route($action['route'], ['connection' => $action['list']->first()->id])" wire:navigate :icon="$action['icon']">{{ $action['label'] }}</flux:button>
            @elseif ($action['list']->count() > 1)
                <flux:dropdown>
                    <flux:button :icon="$action['icon']" icon:trailing="chevron-down">{{ $action['label'] }}</flux:button>
                    <flux:menu>
                        @foreach ($action['list'] as $connection)
                            <flux:menu.item :href="route($action['route'], ['connection' => $connection->id])" wire:navigate>{{ $connection->connection_number }}</flux:menu.item>
                        @endforeach
                    </flux:menu>
                </flux:dropdown>
            @endif
        @endforeach
        <flux:button icon="pencil-square" wire:click="editCustomer({{ $customer->id }})">Edit details</flux:button>
        <flux:dropdown>
            <flux:button icon="ellipsis-horizontal" icon:trailing="chevron-down">More</flux:button>
            <flux:menu>
                <flux:menu.item icon="printer" :href="route('admin.customers.statement.print', $customer)" target="_blank">Print statement</flux:menu.item>
                @if (\App\Support\Typst::installed())
                    <flux:menu.item icon="arrow-down-tray" :href="route('admin.customers.statement.pdf', $customer)">Statement as PDF</flux:menu.item>
                @endif
                <flux:menu.item icon="wrench" :href="route('admin.jobs.index', ['new' => 1, 'customer' => $customer->id])" wire:navigate>Log a job or complaint</flux:menu.item>
                @if (\App\Support\Decimal::compare($balance, '0') < 0)
                    <flux:menu.item icon="arrow-uturn-left" x-on:click="$dispatch('open-settlement', { mode: 'refund' })">Refund credit</flux:menu.item>
                @elseif (\App\Support\Decimal::compare($balance, '0') > 0)
                    <flux:menu.item icon="archive-box-x-mark" x-on:click="$dispatch('open-settlement', { mode: 'writeoff' })">Write off debt</flux:menu.item>
                @endif
                @if ($feeConnectionId)
                    <flux:menu.item icon="wrench-screwdriver" :href="route('admin.service-fees.index', ['connection' => $feeConnectionId])" wire:navigate>New service fee</flux:menu.item>
                @endif
                @foreach ($connectionActions as $action)
                    @continue($action['label'] === 'Record reading')
                    @foreach ($action['list'] as $connection)
                        <flux:menu.item :icon="$action['icon']" :href="route($action['route'], ['connection' => $connection->id])" wire:navigate
                            :variant="$action['label'] === 'Disconnect' ? 'danger' : 'default'">{{ $action['label'] }}{{ $action['list']->count() > 1 ? ' '.$connection->connection_number : '' }}</flux:menu.item>
                    @endforeach
                @endforeach
                @if ($customer->status === 'ACTIVE')
                    <flux:menu.separator />
                    @unless ($onPlan)
                        <flux:menu.item icon="hand-raised" x-on:click="$dispatch('open-collections', { what: 'promise' })">Record a promise to pay</flux:menu.item>
                        <flux:menu.item icon="calendar" x-on:click="$dispatch('open-collections', { what: 'plan' })">Agree a payment plan</flux:menu.item>
                    @endunless
                    <flux:menu.item icon="pause-circle" x-on:click="$dispatch('open-collections', { what: 'hold' })">Pause collections</flux:menu.item>
                @endif
                <flux:menu.separator />
                @if ($customer->status === 'ACTIVE')
                    <flux:menu.item icon="archive-box" variant="danger" wire:click="requestDeactivateCustomer({{ $customer->id }})">Deactivate customer</flux:menu.item>
                @else
                    <flux:menu.item icon="arrow-uturn-left" wire:click="reactivateCustomer({{ $customer->id }})">Reactivate customer</flux:menu.item>
                @endif
            </flux:menu>
        </flux:dropdown>
    </div>
    </header>

    @if ($actionError)
        <x-ui.notice variant="error">{{ $actionError }}</x-ui.notice>
    @endif

    @if ($showDeactivateConfirmation && $deactivatingCustomerId === $customer->id)
        <x-ui.notice variant="error">
            <p class="font-semibold">Deactivate {{ $customer->name }}?</p>
            <p class="mt-1">They leave the default customer list. Bills, payments, connections, meters and all history are kept, and they can be reactivated at any time.</p>
            <x-slot:actions>
                <flux:button size="sm" variant="ghost" wire:click="cancelDeactivateCustomer">Cancel</flux:button>
                <flux:button size="sm" variant="danger" wire:click="deactivateCustomer">Confirm deactivation</flux:button>
            </x-slot:actions>
        </x-ui.notice>
    @endif

    {{-- What needs attention, and what the team noted --}}
    @if ($flags !== [] || $pinned->isNotEmpty())
        <ul class="grid gap-2 md:grid-cols-2" aria-label="Needs attention">
            @foreach ($flags as [$tone, $icon, $text])
                <li class="flex items-start gap-2 rounded-lg border px-3 py-2 text-sm {{ $flagTones[$tone] }}"><flux:icon :name="$icon" variant="mini" class="mt-0.5 size-4 shrink-0" /> <span class="min-w-0 flex-1">{{ \App\Support\MaskedMoney::html($text) }}</span>
                    @if ($icon === 'link-slash')
                        <a href="{{ route('admin.billing.accounts.show', ['customer' => $customer->id, 'tab' => 'connections', 'add' => 'connection']) }}" wire:navigate class="ba-touch-link ml-auto font-semibold text-accent underline-offset-2 hover:underline">Add connection and meter</a>
                    @endif
                </li>
            @endforeach
            @foreach ($pinned as $note)
                <li class="flex items-start gap-2 rounded-lg border border-yellow-200 bg-yellow-50 px-3 py-2 text-sm text-yellow-900"><flux:icon name="bookmark" variant="mini" class="mt-0.5 size-4 shrink-0" /> <span class="whitespace-pre-line">{{ Str::limit($note->body, 200) }}</span></li>
            @endforeach
        </ul>
    @endif

    {{-- Tabs; the selected tab is kept in the URL so a refresh or shared link reopens it. --}}
    @php
        $tabs = ['overview' => 'Overview', 'statement' => 'Statement', 'bills' => 'Bills', 'payments' => 'Payments', 'connections' => 'Connections and meters', 'adjustments' => 'Adjustments', 'messages' => 'Messages', 'history' => 'History'];
        // On a phone the four used most stay in the tab row; the rest are one tap away under More.
        $phoneTabs = ['overview', 'payments', 'bills', 'connections'];
        $moreTabs = array_diff_key($tabs, array_flip($phoneTabs));
    @endphp
    <div
        x-data="{
            tab: (() => { const t = new URLSearchParams(location.search).get('tab'); return @js(array_keys($tabs)).includes(t) ? t : 'overview'; })(),
            select(key) { this.tab = key; const url = new URL(location.href); url.searchParams.set('tab', key); history.replaceState(history.state, '', url); },
        }"
        x-on:open-customer-tab.window="select($event.detail.tab); $nextTick(() => $el.scrollIntoView({ behavior: 'smooth', block: 'start' }))"
        class="space-y-6"
    >
        {{-- Arrow keys, Home and End move between the tabs (the selected one is the only Tab stop). --}}
        <div class="flex items-end border-b border-line">
        {{-- (Scrolls on every width, and More never shrinks: on a phone "Connections and meters" ran under More and
             could not be tapped.) --}}
        <div class="flex min-w-0 flex-1 gap-x-1 overflow-x-auto" role="tablist" aria-label="Customer account" x-on:keydown="const tabs = [...$el.querySelectorAll('[role=tab]')].filter((t) => t.offsetParent !== null); const i = tabs.indexOf(document.activeElement); const n = i < 0 ? undefined : ({ ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: tabs.length - 1 })[$event.key]; if (n === undefined) return; $event.preventDefault(); const t = tabs[(n + tabs.length) % tabs.length]; t.focus(); t.click();">
            @foreach ($tabs as $key => $label)
                <button type="button" role="tab" id="tab-{{ $key }}" aria-controls="panel-{{ $key }}"
                    x-on:click="select('{{ $key }}')"
                    x-bind:aria-selected="tab === '{{ $key }}'"
                    x-bind:tabindex="tab === '{{ $key }}' ? 0 : -1"
                    x-bind:class="tab === '{{ $key }}' ? 'border-accent text-accent' : 'border-transparent text-zinc-600 hover:text-zinc-900'"
                    @class(['-mb-px min-h-11 whitespace-nowrap border-b-2 px-2 py-2 text-sm font-medium transition md:px-3', 'max-md:hidden' => ! in_array($key, $phoneTabs, true)])>@if ($key === 'connections')<span class="md:hidden">Meters</span><span class="max-md:hidden">{{ $label }}</span>@else{{ $label }}@endif</button>
            @endforeach
        </div>
            {{-- Phones: the other tabs, named in the button once one of them is open. --}}
            <div class="relative ml-auto shrink-0 md:hidden" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape="open = false">
                <button type="button" class="-mb-px inline-flex min-h-11 items-center gap-1 whitespace-nowrap border-b-2 px-2 py-2 text-sm font-medium"
                    x-bind:class="@js(array_keys($moreTabs)).includes(tab) ? 'border-accent text-accent' : 'border-transparent text-zinc-600'"
                    x-on:click="open = ! open" x-bind:aria-expanded="open" aria-haspopup="true">
                    <span x-text="({{ Js::from($moreTabs) }})[tab] ?? 'More'">More</span>
                    <flux:icon name="chevron-down" variant="micro" class="size-4" aria-hidden="true" />
                </button>
                <div x-show="open" x-cloak class="absolute right-0 z-20 mt-1 w-48 rounded-lg border border-line bg-white py-1 shadow-lg">
                    @foreach ($moreTabs as $key => $label)
                        <button type="button" class="block min-h-11 w-full px-4 py-2 text-left text-sm hover:bg-surface-subtle"
                            x-bind:class="tab === '{{ $key }}' ? 'font-semibold text-accent' : 'text-zinc-700'"
                            x-on:click="select('{{ $key }}'); open = false">{{ $label }}</button>
                    @endforeach
                </div>
            </div>
        </div>

        <div x-show="tab === 'overview'" x-cloak role="tabpanel" id="panel-overview" aria-labelledby="tab-overview">
            <div class="grid items-start gap-5 xl:grid-cols-[minmax(0,1fr)_22rem]">
                <livewire:admin.customers.customer-overview :customer-id="$customer->id" :key="'customer-overview-'.$customer->id" />
                {{-- Below the wide layout the short side column (jobs, notes, connections) comes first, so a
                     note can be added on a phone without scrolling past the whole timeline. --}}
                <div class="space-y-5 max-xl:order-first">
                    @if ($openJobs->isNotEmpty())
                        <section class="ba-card space-y-2 p-4" aria-labelledby="side-jobs-heading">
                            <div class="flex items-center justify-between">
                                <h3 id="side-jobs-heading" class="text-sm font-semibold text-zinc-900">Open jobs</h3>
                                <a class="text-xs font-medium text-accent hover:underline" href="{{ route('admin.jobs.index', ['search' => $customer->customer_number, 'show' => 'all']) }}" wire:navigate>All</a>
                            </div>
                            @foreach ($openJobs as $job)
                                <a href="{{ route('admin.jobs.index', ['job' => $job->id]) }}" wire:navigate class="block text-sm hover:underline">
                                    <span class="font-medium">{{ $job->title }}</span>
                                    <span class="block text-xs text-zinc-500">{{ $job->number() }} · {{ \App\Models\WorkOrder::STATUSES[$job->status] }}@if ($job->due_on) · by {{ $job->due_on->format('j M') }}@endif</span>
                                </a>
                            @endforeach
                        </section>
                    @endif
                    <livewire:admin.customers.account-settlement :customer-id="$customer->id" :key="'account-settlement-'.$customer->id" />
                    <livewire:admin.customers.customer-collections :customer-id="$customer->id" :key="'customer-collections-'.$customer->id" />
                    <livewire:admin.customers.customer-notes :customer-id="$customer->id" :key="'customer-notes-'.$customer->id" />
                    <livewire:admin.customers.statement-link :customer-id="$customer->id" :key="'statement-link-'.$customer->id" />
                    <section class="ba-card space-y-3 p-4" aria-labelledby="side-connections-heading">
                        <div class="flex items-center justify-between">
                            <h3 id="side-connections-heading" class="text-sm font-semibold text-zinc-900">Connections</h3>
                            <button type="button" class="ba-tap text-xs font-medium text-accent hover:underline" x-on:click="select('connections')">Manage</button>
                        </div>
                        @forelse ($connections as $connection)
                            <div class="flex items-start justify-between gap-3 text-sm">
                                <div class="min-w-0">
                                    <p class="font-medium text-zinc-900">{{ $connection->connection_number }}</p>
                                    <p class="text-xs text-zinc-500">{{ collect([$connection->zone, \App\Models\Connection::usableAddress($connection->address)])->filter()->join(' · ') ?: 'No zone or address' }}@unless ($connection->has_meter) · no meter @endunless</p>
                                </div>
                                <x-ui.status-badge :status="$connection->status" />
                            </div>
                        @empty
                            <x-ui.empty title="No connections yet" class="py-6">Add one under Connections and meters.</x-ui.empty>
                        @endforelse
                    </section>
                </div>
            </div>
        </div>

        {{-- The tabs below load the first time they are opened ("lazy"): building all of them up front was half the page's work. --}}
        <div x-show="tab === 'statement'" x-cloak role="tabpanel" id="panel-statement" aria-labelledby="tab-statement" class="space-y-6">
            <livewire:admin.billing.account-summary :customer-id="$customer->id" :key="'account-summary-'.$customer->id" lazy />
            <livewire:admin.billing.account-statement :customer-id="$customer->id" :key="'account-statement-'.$customer->id" lazy />
        </div>

        <div x-show="tab === 'bills'" x-cloak role="tabpanel" id="panel-bills" aria-labelledby="tab-bills">
            <livewire:admin.billing.account-bills :customer-id="$customer->id" :key="'account-bills-'.$customer->id" lazy />
        </div>

        <div x-show="tab === 'payments'" x-cloak role="tabpanel" id="panel-payments" aria-labelledby="tab-payments">
            <livewire:admin.billing.account-payments :customer-id="$customer->id" :key="'account-payments-'.$customer->id" lazy />
        </div>

        <div x-show="tab === 'connections'" x-cloak role="tabpanel" id="panel-connections" aria-labelledby="tab-connections">
            <livewire:admin.customers.customer-connections :customer-id="$customer->id" :open-form="$addConnection" :just-added="$justAdded" :key="'account-connections-'.$customer->id" lazy />
        </div>

        <div x-show="tab === 'adjustments'" x-cloak role="tabpanel" id="panel-adjustments" aria-labelledby="tab-adjustments">
            <livewire:admin.billing.record-account-adjustment :customer-id="$customer->id" :key="'account-adjustment-'.$customer->id" lazy />
        </div>

        <div x-show="tab === 'messages'" x-cloak role="tabpanel" id="panel-messages" aria-labelledby="tab-messages">
            <livewire:admin.billing.customer-messages :customer-id="$customer->id" :key="'account-messages-'.$customer->id" lazy />
        </div>

        <div x-show="tab === 'history'" x-cloak role="tabpanel" id="panel-history" aria-labelledby="tab-history">
            <livewire:admin.customers.customer-history :customer-id="$customer->id" :key="'account-history-'.$customer->id" lazy />
        </div>
    </div>

    @include('admin.customers.customer-form')
</div>
