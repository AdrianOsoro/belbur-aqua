<?php

use App\Livewire\CustomerEditingComponent;
use App\Models\Customer;
use App\Queries\CustomerDirectory;
use App\Support\BusinessDate;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Customers overview: how the customer base stands, what needs attention, and the list.
 * A customer opens on their own page (admin.billing.accounts.show), which receives the list's
 * filters so Previous / Next walk the same list. Filters live in the address, so Back restores them.
 */
new class extends CustomerEditingComponent
{
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    #[Url(as: 'status', except: 'ACTIVE')]
    public string $customerStatusFilter = 'ACTIVE';

    #[Url(as: 'connection', except: 'ALL')]
    public string $connectionFilter = 'ALL';

    #[Url(as: 'balance', except: 'ALL')]
    public string $balanceFilter = 'ALL';

    #[Url(except: 'NAME')]
    public string $sort = 'NAME';

    #[Url(except: '')]
    public string $zone = '';

    /** A needs-attention shortcut, see CustomerDirectory::FLAGS. */
    #[Url(except: '')]
    public string $flag = '';

    /** @var list<int> customers ticked for a group message or export */
    public array $selected = [];

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function mount(): void
    {
        // Links from the earlier two-pane screen (?customer=12, ?customer=12&edit=1) open the customer's own page.
        $legacy = request()->integer('customer');
        if ($legacy > 0 && Customer::query()->whereKey($legacy)->exists()) {
            $this->redirectRoute('admin.billing.accounts.show', array_filter(['customer' => $legacy, 'edit' => request()->boolean('edit') ? 1 : null]), navigate: true);
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'customerStatusFilter', 'connectionFilter', 'balanceFilter', 'sort', 'zone', 'flag'], true)) {
            $this->resetPage('customersPage');
        }
    }

    /** One click on a summary card: show exactly that group. */
    public function show(string $group): void
    {
        $this->reset('search', 'zone', 'flag', 'sort');
        [$this->customerStatusFilter, $this->connectionFilter, $this->balanceFilter] = match ($group) {
            'owing' => ['ACTIVE', 'ALL', 'OWING'],
            'credit' => ['ACTIVE', 'ALL', 'CREDIT'],
            'disconnected' => ['ACTIVE', 'DISCONNECTED', 'ALL'],
            'inactive' => ['INACTIVE', 'ALL', 'ALL'],
            default => ['ACTIVE', 'ALL', 'ALL'],
        };
        if ($group === 'owing') {
            $this->sort = 'BALANCE_HIGH';
        }
        if (in_array($group, CustomerDirectory::FLAGS, true)) {
            $this->flag = $group;
        }
        $this->resetPage('customersPage');
        // On a phone the cards sit below the list: bring the filtered list into view.
        $this->js("window.matchMedia('(max-width: 767px)').matches && document.getElementById('customer-list-heading')?.closest('section')?.scrollIntoView({ block: 'start' })");
    }

    public function clearFilters(): void
    {
        $this->show('all');
    }

    /** @param  list<int|string>  $ids */
    public function togglePage(array $ids, bool $on): void
    {
        $ids = array_map('intval', $ids);
        $this->selected = $on
            ? array_values(array_unique([...array_map('intval', $this->selected), ...$ids]))
            : array_values(array_diff(array_map('intval', $this->selected), $ids));
    }

    public function messageSelected(): void
    {
        $ids = array_slice(array_map('intval', $this->selected), 0, \App\Sms\MessageAudience::MAX_SELECTED);
        if ($ids !== []) {
            $this->redirectRoute('admin.messages.compose', ['customers' => implode(',', $ids)], navigate: true);
        }
    }

    public function export(CustomerDirectory $directory): StreamedResponse
    {
        $filters = $this->filters();
        $only = $this->selected === [] ? null : array_map('intval', $this->selected);

        return \App\Support\Csv::download('customers-'.BusinessDate::today()->toDateString().'.csv', function ($out) use ($directory, $filters, $only): void {
            \App\Support\Csv::row($out, ['customer_number', 'name', 'phone', 'status', 'zones', 'connections', 'active_connections', 'disconnected_connections', 'account_balance', 'last_payment_amount', 'last_payment_date'], ',', '"', '');
            foreach ($directory->export($filters, $only) as $row) {
                \App\Support\Csv::row($out, [
                    $row->customer_number, $row->name, $row->phone, $row->status, $row->zones, $row->connections_count,
                    $row->active_connections_count, $row->disconnected_connections_count, \App\Support\Decimal::normalize((string) $row->account_balance),
                    $row->last_payment?->amount, $row->last_payment ? \Carbon\CarbonImmutable::parse($row->last_payment->paid_at, 'UTC')->setTimezone(BusinessDate::timezone())->toDateString() : null,
                ], ',', '"', '');
            }
        });
    }

    protected function customerSaved(Customer $customer, string $message): void
    {
        $this->forgetStats();
        // A new customer goes straight on to their water connection and meter (administrators, 19 Nov 2026: adding
        // a customer and then hunting for the Connections tab felt like two separate jobs).
        // Set up with its connection in the same form, it only needs showing.
        if ($customer->wasRecentlyCreated) {
            $this->redirectRoute('admin.billing.accounts.show', $customer->connections()->exists()
                ? ['customer' => $customer->id, 'tab' => 'connections']
                : ['customer' => $customer->id, 'tab' => 'connections', 'add' => 'connection', 'new' => 1], navigate: true);
        }
    }

    /** @return array<string, string> the list as CustomerDirectory and the customer page understand it */
    private function filters(): array
    {
        return [
            'search' => trim($this->search),
            'status' => in_array($this->customerStatusFilter, CustomerDirectory::CUSTOMER_STATUSES, true) ? $this->customerStatusFilter : 'ACTIVE',
            'connection' => in_array($this->connectionFilter, CustomerDirectory::CONNECTION_FILTERS, true) ? $this->connectionFilter : 'ALL',
            'balance' => in_array($this->balanceFilter, CustomerDirectory::BALANCE_FILTERS, true) ? $this->balanceFilter : 'ALL',
            'sort' => in_array($this->sort, CustomerDirectory::SORTS, true) ? $this->sort : 'NAME',
            'zone' => trim($this->zone),
            'flag' => in_array($this->flag, CustomerDirectory::FLAGS, true) ? $this->flag : '',
        ];
    }

    /**
     * Directory-wide figures. They need every customer's balance, so they are computed once per page
     * visit and kept until this page changes a customer or connection, not on every filter or keystroke.
     *
     * @return array{total: int, inactive: int, connected: int, disconnected: int, owing: int, credit: int, total_outstanding: string, total_credit: string}
     */
    #[Computed(persist: true, seconds: 300)]
    public function stats(): array
    {
        return app(CustomerDirectory::class)->stats();
    }

    /** @return array<string, int> */
    #[Computed(persist: true, seconds: 300)]
    public function attention(): array
    {
        return app(CustomerDirectory::class)->attention();
    }

    /** @return list<string> */
    #[Computed(persist: true, seconds: 300)]
    public function zones(): array
    {
        return app(CustomerDirectory::class)->zones();
    }

    #[On('connection-created')]
    public function forgetStats(): void
    {
        unset($this->stats, $this->attention, $this->zones);
    }

    /** @return array<string, mixed> */
    public function with(CustomerDirectory $directory): array
    {
        $filters = $this->filters();
        $customers = $directory->paginate(
            search: $filters['search'], customerStatus: $filters['status'], connectionStatus: $filters['connection'],
            balance: $filters['balance'], sort: $filters['sort'], zone: $filters['zone'], flag: $filters['flag'],
        );

        return [
            'customers' => $customers,
            'lastPayments' => $directory->lastPayments(collect($customers->items())->pluck('id')->map(fn ($id) => (int) $id)->all()),
            'stats' => $this->stats,
            'attention' => $this->attention,
            'zoneOptions' => $this->zones,
            // Passed to each customer's page so Previous / Next follow this list.
            'listContext' => array_filter($filters, fn ($value, $key) => $value !== '' && $value !== match ($key) {
                'status' => 'ACTIVE', 'connection', 'balance' => 'ALL', 'sort' => 'NAME', default => null,
            }, ARRAY_FILTER_USE_BOTH),
            'filtered' => $filters['search'] !== '' || $filters['zone'] !== '' || $filters['flag'] !== ''
                || $filters['status'] !== 'ACTIVE' || $filters['connection'] !== 'ALL' || $filters['balance'] !== 'ALL',
        ];
    }
};

?>

<div class="space-y-8">
    <x-ui.page-header title="Customers" description="Everyone you supply, where their accounts stand and who needs attention. Open a customer to see and manage everything about them.">
        <x-slot:actions>
            <flux:button icon="arrow-up-tray" :href="route('admin.customers.import')" wire:navigate>Import customers</flux:button>
            <flux:button variant="primary" icon="plus" wire:click="createCustomer">Add customer</flux:button>
        </x-slot:actions>
    </x-ui.page-header>

    @if ($actionError)
        <x-ui.notice variant="error">{{ $actionError }}</x-ui.notice>
    @endif

    {{-- On a phone the list comes first: finding a customer is the job there, and the five summary cards filled
         the first screen with search two screens down. (The cards still filter the list from below it.) --}}
    <div class="flex flex-col gap-8">
        <div class="max-md:order-last">@include('admin.customers.overview-summary')</div>
        @include('admin.customers.directory')
    </div>
    @include('admin.customers.customer-form')
</div>
