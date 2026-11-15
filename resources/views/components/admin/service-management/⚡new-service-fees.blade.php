<?php

use App\Models\Connection;
use App\Queries\ConnectionSearch;
use App\Queries\ServiceFeeWorkspace;
use App\Services\ServiceFeeService;
use Carbon\Carbon;
use Flux\Flux;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    public string $search = '';

    /** Which fees the attention list shows: 'owed' (set and not fully paid) or 'unset' (no fee recorded). */
    public string $attentionView = 'owed';

    public function showAttention(string $view): void
    {
        $this->attentionView = in_array($view, ['owed', 'unset', 'all'], true) ? $view : 'owed';
        $this->resetPage('attentionPage');
    }

    public ?int $selectedConnectionId = null;

    /** The fee window is open. */
    public bool $showDetail = false;

    /*
    |--------------------------------------------------------------------------
    | Service Fee Form
    |--------------------------------------------------------------------------
    */

    public string $standardFee = '';

    public string $pipingFee = '0.00';

    public string $assessedAt = '';

    public string $feeNotes = '';

    /*
    |--------------------------------------------------------------------------
    | UI State
    |--------------------------------------------------------------------------
    */

    public ?string $successMessage = null;


    public function mount(): void
    {
        $this->assessedAt = \App\Support\BusinessDate::today()->toDateString();

        // Opened from a customer's page: start with that connection selected.
        $connectionId = request()->query('connection');
        if (is_string($connectionId) && ctype_digit($connectionId)) {
            try {
                $this->selectConnection((int) $connectionId);
            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
                // Not eligible on this screen (for example, already disconnected): start with a search.
            }
        }
    }


    /*
    |--------------------------------------------------------------------------
    | Select Connection
    |--------------------------------------------------------------------------
    */

    public function selectConnection(int $connectionId): void
    {
        $this->selectedConnectionId = $connectionId;
        $this->showDetail = true;

        $this->resetPage('paymentsPage');

        $this->successMessage = null;

        $this->resetValidation();
    }


    public function clearSelection(): void
    {
        $this->selectedConnectionId = null;
        $this->showDetail = false;

        $this->resetPage('paymentsPage');

        $this->successMessage = null;

        $this->resetValidation();

        $this->resetFeeForm();
    }


    /*
    |--------------------------------------------------------------------------
    | Create New Service Fee
    |--------------------------------------------------------------------------
    */

    /** Check the fee, then show the customer and the total that will be charged before creating it. */
    public function reviewServiceFee(): void
    {
        abort_unless(Gate::allows('manage'), 403);
        $this->validateFee();
        // (Refused here, before the summary: "Charge KES 0.00", or a charge to an inactive customer, was offered and
        // refused only on Charge.)
        if (\App\Support\Decimal::compare($this->feeTotal(), '0') <= 0) {
            throw \Illuminate\Validation\ValidationException::withMessages(['standardFee' => 'The total New Service Fee must be greater than zero.']);
        }
        $customer = Connection::query()->with('customer')->find($this->selectedConnectionId)?->customer;
        if ($customer !== null && $customer->status !== 'ACTIVE') {
            throw \Illuminate\Validation\ValidationException::withMessages(['connection' => $customer->name.' is inactive: reactivate the customer before charging a fee.']);
        }
        Flux::modal('confirm-service-fee')->show();
    }

    public function createServiceFee(
        ServiceFeeService $service
    ): void {
        $this->validateFee();


        $connection = Connection::query()
            ->with('customer:id,name')
            ->findOrFail($this->selectedConnectionId);


        try {
            $service->create(
                $connection,
                $this->standardFee,
                $this->pipingFee,
                Carbon::parse($this->assessedAt),
                Auth::user(),
                $this->feeNotes ?: null,
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Refused behind the confirm dialog (closed or charged by someone else meanwhile): say so in front of it.
            if (isset($e->errors()['connection'])) {
                Flux::modal('confirm-service-fee')->close();
                $this->dispatch('toast', message: (string) ($e->errors()['connection'][0] ?? ''), type: 'error');
            }
            throw $e;
        }


        $this->successMessage =
            'New service fee of KES '.\App\Support\Decimal::format($this->feeTotal()).' charged to '.$connection->customer->name.'.';

        Flux::modal('confirm-service-fee')->close();

        $this->resetFeeForm();
    }

    /** Standard plus piping fee, as entered. */
    /**
     * A typed fee as an amount for display: one the browser takes but is not a plain amount ("1e3", " 500") counts
     * as nothing here (the fee is refused on its own field); it threw, an error page, even before Review.
     */
    public function plainAmount(mixed $value): string
    {
        try {
            return \App\Support\Decimal::normalize(is_numeric($value) ? (string) $value : '0');
        } catch (\InvalidArgumentException) {
            return '0.00';
        }
    }

    private function feeTotal(): string
    {
        return \App\Support\Decimal::add($this->plainAmount($this->standardFee), $this->plainAmount($this->pipingFee));
    }

    private function validateFee(): void
    {
        $this->validate([
            'selectedConnectionId' => [
                'required',
                'integer',
                'exists:connections,id',
            ],

            'standardFee' => [
                'required',
                'numeric',
                'min:0',
                // (A plain amount: "1e3" and " 500" are numbers to PHP, not to the fee.)
                'regex:/^\d+(\.\d{1,2})?$/',
            ],

            'pipingFee' => [
                'required',
                'numeric',
                'min:0',
                // (A plain amount: "1e3" and " 500" are numbers to PHP, not to the fee.)
                'regex:/^\d+(\.\d{1,2})?$/',
            ],

            'assessedAt' => [
                'bail',
                'required',
                'date',
                // (Checked at review, as Record payment does: refused only on "Charge", after the summary.)
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $date = Carbon::parse((string) $value);
                    if (\App\Support\BusinessDate::isFuture($date)) {
                        $fail('The assessment date cannot be in the future.');
                    } elseif (\App\Support\BusinessDate::isLongAgo($date)) {
                        $fail('The assessment date '.\App\Support\BusinessDate::LONG_AGO_MESSAGE);
                    } elseif (app(\App\Services\BillingPeriodService::class)->isClosed($date)) {
                        $fail($date->format('F Y').' is closed: date the fee in an open month (today, usually).');
                    }
                },
            ],

            'feeNotes' => [
                'nullable',
                'string',
                'max:2000',
            ],
        ], [
            'standardFee.regex' => 'Enter the fee in shillings, e.g. 1500 or 1500.50.',
            'pipingFee.regex' => 'Enter the fee in shillings, e.g. 1500 or 1500.50.',
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | Form Resets
    |--------------------------------------------------------------------------
    */

    private function resetFeeForm(): void
    {
        $this->standardFee = '';

        $this->pipingFee = '0.00';

        $this->assessedAt = \App\Support\BusinessDate::today()->toDateString();

        $this->feeNotes = '';
    }


    /*
    |--------------------------------------------------------------------------
    | Data
    |--------------------------------------------------------------------------
    */

    /** @return array<string, mixed> */
    public function with(ConnectionSearch $search, ServiceFeeWorkspace $workspace): array
    {
        $selected = $this->selectedConnectionId !== null
            ? $workspace->forConnection($this->selectedConnectionId)
            : ['selectedConnection' => null, 'serviceFee' => null, 'required' => '0.00', 'paid' => '0.00', 'balance' => '0.00', 'status' => null, 'payments' => collect()];

        return [
            'feeTotal' => $this->feeTotal(),
            'connections' => $search->find($this->search, limit: 20, with: ['customer', 'serviceFee'], requireTerm: true),
            // With no connection selected the page is a worklist of fees still owed (fully paid fees excluded).
            'serviceFeeAttention' => $this->selectedConnectionId === null ? $workspace->attention(view: in_array($this->attentionView, ['owed', 'unset', 'all'], true) ? $this->attentionView : 'owed') : collect(),
            'attentionCounts' => $this->selectedConnectionId === null ? $workspace->attentionCounts() : ['owed' => 0, 'unset' => 0],
            ...$selected,
        ];
    }
};

?>

<div class="space-y-6">

    <x-ui.page-header title="New connections" description="The one-off new-service fee for each new connection (standard fee plus piping), and what has been paid towards it." />


    {{-- Success --}}
    @if ($successMessage)
        <x-ui.notice>{{ $successMessage }}</x-ui.notice>
    @endif


    @error('customer')
        <div role="alert" class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-700 dark:border-red-800 dark:bg-red-950 dark:text-red-300">
            {{ $message }}
        </div>
    @enderror
    {{-- (A refusal from the fee itself, e.g. already charged by another admin, was shown nowhere.) --}}
    @error('connection')
        <div role="alert" class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-700 dark:border-red-800 dark:bg-red-950 dark:text-red-300">
            {{ $message }}
        </div>
    @enderror

    <div class="flex flex-wrap items-end gap-3">
        <div class="min-w-64 flex-1">
            <flux:input
                wire:model.live.debounce.300ms="search"
                label="Search connections"
                icon="magnifying-glass"
                placeholder="Customer name, customer number, phone, connection number or zone"
            />
        </div>
    </div>

    @if (strlen(trim($search)) >= 2)
        {{-- Search results, full width; clicking one opens its fee. --}}


                <div class="overflow-hidden rounded-xl border bg-white dark:bg-zinc-900">

                    @forelse ($connections as $connection)

                        <button
                            type="button"
                            wire:click="selectConnection({{ $connection->id }})"
                            class="block w-full border-b px-4 py-3 text-left transition last:border-b-0 hover:bg-zinc-50 dark:hover:bg-zinc-800
                                {{ $selectedConnectionId === $connection->id
                                    ? 'bg-zinc-50 dark:bg-zinc-800'
                                    : '' }}"
                        >

                            <div class="flex items-start justify-between gap-3">

                                <div class="min-w-0">

                                    <div class="font-medium">
                                        {{ $connection->customer->name }}
                                    </div>

                                    <div class="mt-1 text-sm text-zinc-500">
                                        {{ $connection->connection_number }}

                                        @if ($connection->zone)
                                            · {{ $connection->zone }}
                                        @endif
                                    </div>

                                </div>


                                @if ($connection->serviceFee)

                                    <span class="shrink-0 rounded-full bg-blue-100 px-2 py-1 text-xs font-medium text-blue-700">
                                        Fee exists
                                    </span>

                                @else

                                    <span class="shrink-0 rounded-full bg-zinc-100 px-2 py-1 text-xs font-medium text-zinc-600">
                                        No fee
                                    </span>

                                @endif

                            </div>

                        </button>

                    @empty

                        <div class="p-4 text-sm text-zinc-500">
                            No matching connections found.
                        </div>

                    @endforelse

                </div>

            
    @else


                <div class="overflow-hidden rounded-xl border bg-white dark:bg-zinc-900">

                    <div class="border-b px-5 py-4">
                        <flux:heading level="2" size="lg">
                            Service fees requiring attention
                        </flux:heading>

                        <flux:text class="mt-1">
                            Fees still owed, and connections that have no fee recorded yet.
                        </flux:text>
                        <div class="mt-3 flex flex-wrap gap-2" role="group" aria-label="Show">
                            @foreach (['owed' => 'Fee still owed', 'unset' => 'No fee set yet', 'all' => 'Both'] as $view => $label)
                                <button type="button" wire:click="showAttention('{{ $view }}')" aria-pressed="{{ $attentionView === $view ? 'true' : 'false' }}"
                                    @class(['rounded-full border px-3 py-1 text-xs font-medium transition', 'border-teal-700 bg-teal-700 text-white' => $attentionView === $view, 'border-zinc-200 bg-white text-zinc-700 hover:border-zinc-400' => $attentionView !== $view])>
                                    {{ $label }} <span class="tabular-nums opacity-80">{{ number_format($view === 'all' ? $attentionCounts['owed'] + $attentionCounts['unset'] : $attentionCounts[$view]) }}</span>
                                </button>
                            @endforeach
                        </div>
                    </div>

                    @if ($serviceFeeAttention->isEmpty())

                        <div class="px-5 py-10 text-center text-sm text-zinc-500">
                            {{ ['owed' => 'No service fee is owed.', 'unset' => 'Every connection has a fee recorded.'][$attentionView] ?? 'No service fees currently require attention.' }}
                        </div>

                    @else

                        <div class="overflow-x-auto">
                            <table class="w-full text-left text-sm">
                            <thead class="border-b bg-zinc-50 text-xs uppercase tracking-wide text-zinc-500 dark:bg-zinc-800/50">
                                <tr>
                                    <th class="px-4 py-3 font-medium">Customer</th>
                                    <th class="px-4 py-3 font-medium">Connection</th>
                                    <th class="px-4 py-3 font-medium">Required</th>
                                    <th class="px-4 py-3 font-medium">Paid</th>
                                    <th class="px-4 py-3 font-medium">Balance</th>
                                    <th class="px-4 py-3 font-medium">Status</th>
                                </tr>
                            </thead>

                                <tbody class="divide-y">
                                    @foreach ($serviceFeeAttention as $connection)
                                        <tr
                                            wire:key="service-fee-attention-{{ $connection->id }}"
                                            wire:click="selectConnection({{ $connection->id }})"
                                            class="cursor-pointer transition hover:bg-zinc-50 dark:hover:bg-zinc-800/60"
                                        >
                                            <td class="px-5 py-4">
                                                <div class="font-medium text-zinc-900 dark:text-zinc-100">
                                                    {{ $connection->customer->name }}
                                                </div>
                                                <div class="mt-1 text-xs text-zinc-500">
                                                    {{ $connection->customer->customer_number }}
                                                </div>
                                            </td>

                                            <td class="px-5 py-4 text-zinc-600 dark:text-zinc-300">
                                                {{ $connection->connection_number }}
                                                @if ($connection->zone)
                                                    <div class="mt-1 text-xs text-zinc-500">{{ $connection->zone }}</div>
                                                @endif
                                            </td>

                                            @if ($connection->fee_attention_status === 'UNALLOCATED')
                                                <td class="px-5 py-4 text-zinc-500">—</td>
                                                <td class="px-5 py-4 text-zinc-500">—</td>
                                                <td class="px-5 py-4 text-zinc-500">—</td>
                                            @else
                                                <td class="whitespace-nowrap px-5 py-4">
                                                    <x-ui.money :amount="(string) ($connection->fee_required)" />
                                                </td>
                                                <td class="whitespace-nowrap px-5 py-4">
                                                    <x-ui.money :amount="(string) ($connection->fee_paid)" />
                                                </td>
                                                <td class="whitespace-nowrap px-5 py-4 font-medium">
                                                    <x-ui.money :amount="(string) ($connection->fee_balance)" />
                                                </td>
                                            @endif

                                            <td class="px-5 py-4">
                                                <x-ui.status-badge :status="$connection->fee_attention_status ?: 'UNALLOCATED'" />
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <div class="px-5 py-4">{{ $serviceFeeAttention->links() }}</div>

                    @endif

                </div>


    @endif

    {{-- The selected connection's fee and receipts, in a window over the list. --}}
    <flux:modal name="service-fee-detail" variant="flyout" class="w-full max-w-3xl" wire:model.self="showDetail" wire:close="clearSelection">
        @if ($selectedConnection)
            @if ($successMessage)
                <x-ui.notice class="mb-4">{{ $successMessage }}</x-ui.notice>
            @endif

                <div class="space-y-5">


                    {{-- Connection Header --}}
                    <div class="rounded-xl border bg-white p-5 dark:bg-zinc-900">

                        <div class="flex flex-wrap items-start justify-between gap-4">

                            <div>

                                <flux:heading level="2" size="lg">
                                    {{ $selectedConnection->customer->name }}
                                </flux:heading>

                                <div class="mt-2 space-y-1 text-sm text-zinc-500">

                                    <div>
                                        Customer:
                                        {{ $selectedConnection->customer->customer_number }}
                                    </div>

                                    <div>
                                        Connection:
                                        {{ $selectedConnection->connection_number }}
                                    </div>

                                    @if ($selectedConnection->zone)
                                        <div>
                                            Zone:
                                            {{ $selectedConnection->zone }}
                                        </div>
                                    @endif

                                </div>

                            </div>


                            <flux:button
                                variant="ghost"
                                wire:click="clearSelection"
                            >
                                Close
                            </flux:button>

                        </div>

                    </div>


                    @if (! $serviceFee && $selectedConnection->status === 'CLOSED')
                        <x-ui.notice variant="warning">{{ $selectedConnection->connection_number }} is closed: no new-service fee can be charged.</x-ui.notice>
                    @elseif (! $serviceFee)

                        {{-- ================================================= --}}
                        {{-- CREATE FEE --}}
                        {{-- ================================================= --}}

                        <div class="rounded-xl border bg-white p-5 dark:bg-zinc-900">

                            <flux:heading level="2" size="lg">
                                Create new service fee
                            </flux:heading>

                            <flux:text class="mt-1">
                                No new-service fee has been recorded for this connection.
                            </flux:text>


                            <form
                                wire:submit="reviewServiceFee"
                                class="mt-5 space-y-4"
                            >

                                <div class="grid gap-4 md:grid-cols-2">

                                    <flux:input
                                        wire:model="standardFee"
                                        label="Standard fee (KES)"
                                        type="number"
                                        min="0"
                                        step="0.01"
                                    />

                                    <flux:input
                                        wire:model="pipingFee"
                                        label="Piping fee (KES)"
                                        type="number"
                                        min="0"
                                        step="0.01"
                                    />

                                </div>


                                <flux:input
                                    wire:model="assessedAt"
                                    label="Assessment date"
                                    type="date"
                                />


                                <flux:textarea
                                    wire:model="feeNotes"
                                    label="Notes"
                                    rows="3"
                                />


                                <div class="flex justify-end">

                                    <flux:button
                                        type="submit"
                                        variant="primary"
                                    >
                                        Create new service fee
                                    </flux:button>

                                </div>

                            </form>

                            <x-ui.confirm name="confirm-service-fee" title="Charge the new service fee?" action="createServiceFee" confirmLabel="Charge {{ 'KES '.\App\Support\Decimal::format($feeTotal) }}">
                                <p><strong>{{ $selectedConnection->customer->name }}</strong> · {{ $selectedConnection->connection_number }} is charged now:</p>
                                <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1">
                                    <dt class="text-zinc-500">Standard fee</dt><dd><x-ui.money :amount="$this->plainAmount($standardFee)" /></dd>
                                    <dt class="text-zinc-500">Piping fee</dt><dd><x-ui.money :amount="$this->plainAmount($pipingFee)" /></dd>
                                    <dt class="font-medium">Total</dt><dd class="font-semibold"><x-ui.money :amount="$feeTotal" /></dd>
                                </dl>
                                <p>Any credit on the account pays it straight away. Taking it back later needs an account adjustment.</p>
                            </x-ui.confirm>

                        </div>


                    @else

                        {{-- ================================================= --}}
                        {{-- SUMMARY --}}
                        {{-- ================================================= --}}

                        <div class="rounded-xl border bg-white p-5 dark:bg-zinc-900">

                            <div class="flex flex-wrap items-center justify-between gap-3">

                                <flux:heading level="2" size="lg">
                                    New service fee
                                </flux:heading>


                                <x-ui.status-badge :status="$status" />

                            </div>


                            <div class="mt-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">

                                <div>
                                    <div class="text-xs uppercase tracking-wide text-zinc-500">
                                        Standard fee
                                    </div>

                                    <div class="mt-1 text-lg font-semibold">
                                        <x-ui.money :amount="(string) ($serviceFee->standard_fee)" />
                                    </div>
                                </div>


                                <div>
                                    <div class="text-xs uppercase tracking-wide text-zinc-500">
                                        Piping fee
                                    </div>

                                    <div class="mt-1 text-lg font-semibold">
                                        <x-ui.money :amount="(string) ($serviceFee->piping_fee)" />
                                    </div>
                                </div>


                                <div>
                                    <div class="text-xs uppercase tracking-wide text-zinc-500">
                                        Total paid
                                    </div>

                                    <div class="mt-1 text-lg font-semibold">
                                        <x-ui.money :amount="(string) ($paid)" />
                                    </div>
                                </div>


                                <div>
                                    <div class="text-xs uppercase tracking-wide text-zinc-500">
                                        Balance
                                    </div>

                                    <div class="mt-1 text-lg font-semibold">
                                        <x-ui.money :amount="(string) ($balance)" />
                                    </div>
                                </div>

                            </div>


                            <div class="mt-4 border-t pt-4 text-sm text-zinc-500">

                                Total required:
                                <span class="font-medium text-zinc-900 dark:text-zinc-100">
                                    <x-ui.money :amount="(string) ($required)" />
                                </span>

                                · Assessed:
                                {{ $serviceFee->assessed_at->format('d M Y') }}

                            </div>

                        </div>


                        {{-- ================================================= --}}
                        {{-- RECORD PAYMENT --}}
                        {{-- ================================================= --}}

                        @if (! in_array($status, ['PAID', 'WAIVED'], true))
                            {{-- Fee payments use the one Record payment screen, so they get the same
                                 checks, confirmation step and receipt as every other payment. --}}
                            <div class="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-zinc-200 bg-white p-5">
                                <div>
                                    <flux:heading level="2" size="lg">Record a payment</flux:heading>
                                    <flux:text class="mt-1">Remaining balance: <x-ui.money :amount="(string) ($balance)" /></flux:text>
                                </div>
                                <flux:button variant="primary" icon="banknotes"
                                    :href="route('admin.payments.record', ['customer' => $selectedConnection->customer_id, 'charge' => 'service_fee_id:'.$serviceFee->id])"
                                    wire:navigate>Record payment</flux:button>
                            </div>
                        @endif


                        {{-- ================================================= --}}
                        {{-- PAYMENT HISTORY --}}
                        {{-- ================================================= --}}

                        <div class="overflow-hidden rounded-xl border bg-white dark:bg-zinc-900">

                            <div class="border-b px-5 py-4">

                                <flux:heading level="2" size="lg">
                                    Payment history
                                </flux:heading>

                            </div>


                            @if ($payments->isEmpty())

                                <div class="p-5 text-sm text-zinc-500">
                                    No payments have been recorded yet.
                                </div>

                            @else

                                <div class="overflow-x-auto">

                                    <table class="w-full text-sm">

                                        <thead class="bg-zinc-50 text-left text-xs uppercase tracking-wide text-zinc-500 dark:bg-zinc-800">

                                            <tr>
                                                <th class="px-5 py-3">
                                                    Date
                                                </th>

                                                <th class="px-5 py-3">
                                                    Method
                                                </th>

                                                <th class="px-5 py-3">
                                                    Reference
                                                </th>

                                                <th class="px-5 py-3 text-right">
                                                    Amount
                                                </th>

                                                <th class="px-5 py-3"><span class="sr-only">Actions</span></th>
                                            </tr>

                                        </thead>


                                        <tbody class="divide-y">

                                            @foreach ($payments as $payment)

                                                <tr>

                                                    <td class="px-5 py-3">
                                                        {{ $payment->paid_at->format('d M Y') }}
                                                    </td>

                                                    <td class="px-5 py-3">
                                                        {{ \App\Models\Payment::methodLabel($payment->method) }}
                                                    </td>

                                                    <td class="px-5 py-3 text-zinc-500">
                                                        {{ $payment->transaction_reference ?: '—' }}
                                                    </td>

                                                    <td class="px-5 py-3 text-right font-medium">
                                                        <x-ui.money :amount="(string) ($payment->pivot->amount)" />
                                                    </td>

                                                    <td class="px-5 py-3 text-right">
                                                        <a href="{{ route('admin.payments.receipt', $payment) }}" target="_blank" rel="noopener" class="ba-touch-link text-sm font-medium text-teal-700 underline-offset-2 hover:underline">Receipt</a>
                                                    </td>

                                                </tr>

                                            @endforeach

                                        </tbody>

                                    </table>

                                </div>

                                <div class="px-5 py-4">{{ $payments->links() }}</div>

                            @endif

                        </div>

                    @endif

                </div>

        @endif
    </flux:modal>

</div>