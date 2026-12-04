<?php

use App\Models\ApprovalRequest;
use App\Services\ApprovalService;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Large write-offs, refunds, payment reversals and bank payments recorded from a statement, waiting for the other administrator (see ApprovalService). */
new class extends Component
{
    /** The request the open dialog is about. */
    #[Locked]
    public ?int $requestId = null;

    public string $decisionNote = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function confirmApprove(int $id): void
    {
        $this->open($id);
        Flux::modal('approve-request')->show();
    }

    public function confirmReject(int $id): void
    {
        $this->open($id);
        Flux::modal('reject-request')->show();
    }

    public function approve(ApprovalService $service): void
    {
        $request = $service->approve($this->current(), Auth::user());
        Flux::modal('approve-request')->close();
        $this->requestId = null;
        $request->status === 'APPROVED'
            ? $this->dispatch('toast', message: 'Approved. '.$request->result, type: 'success')
            : $this->dispatch('toast', message: $request->result ?? 'It could not be done.', type: 'warning');
    }

    public function reject(ApprovalService $service): void
    {
        $request = $service->reject($this->current(), Auth::user(), $this->decisionNote);
        Flux::modal('reject-request')->close();
        $this->requestId = null;
        $this->dispatch('toast', message: $request->status === 'CANCELLED' ? 'Request withdrawn.' : 'Refused. Nothing was changed on the account.', type: 'success');
    }

    private function open(int $id): void
    {
        $this->resetErrorBag();
        $this->decisionNote = '';
        $this->requestId = ApprovalRequest::query()->where('status', ApprovalRequest::PENDING)->findOrFail($id)->id;
    }

    private function current(): ApprovalRequest
    {
        return ApprovalRequest::query()->findOrFail($this->requestId);
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        $relations = ['customer:id,name,customer_number', 'payment:id,payment_number,transaction_reference,payment_date', 'bankLine:id,bank_account_id,posted_on,description,reference', 'bankLine.account:id,name', 'requester:id,name', 'decider:id,name'];

        return [
            'pending' => ApprovalRequest::query()->with($relations)->where('status', ApprovalRequest::PENDING)->orderBy('id')->get(),
            'recent' => ApprovalRequest::query()->with($relations)->where('status', '<>', ApprovalRequest::PENDING)->latest('decided_at')->limit(20)->get(),
            'selected' => $this->requestId !== null ? ApprovalRequest::query()->with($relations)->find($this->requestId) : null,
            'threshold' => (string) config('billing.approval_threshold', '5000'),
            'meId' => Auth::id(),
            'transferTo' => fn (ApprovalRequest $r) => isset($r->payload['to_customer_id'])
                ? \App\Models\Customer::query()->whereKey((int) $r->payload['to_customer_id'])->value('customer_number') : null,
        ];
    }
};
?>

<div class="space-y-8">
    <x-ui.page-header title="Approvals" description="Large write-offs, refunds, payment reversals and bank payments recorded from a statement wait here until the other administrator approves them.">
    </x-ui.page-header>

    <x-ui.notice variant="info">
        @if (\App\Support\Decimal::compare($threshold, '0') > 0)
            Anything of <x-ui.money :amount="$threshold" whole /> or more needs a second administrator. Approving carries it out at once, in your name. Change the amount on Settings.
        @else
            Second approval is switched off on Settings: write-offs, refunds and reversals go through at once.
        @endif
    </x-ui.notice>

    <section aria-labelledby="pending-heading" class="space-y-3">
        <flux:heading level="2" id="pending-heading" size="lg">Waiting for approval</flux:heading>
        @if ($pending->isEmpty())
            <x-ui.empty title="Nothing waiting">Large write-offs, refunds and payment reversals appear here for the other administrator to approve.</x-ui.empty>
        @else
            <table class="ba-table ba-table-stack">
                <thead><tr><th>Asked</th><th>Customer</th><th>What</th><th class="text-right">Amount</th><th>Reason</th><th><span class="sr-only">Actions</span></th></tr></thead>
                <tbody>
                    @foreach ($pending as $request)
                        <tr wire:key="approval-{{ $request->id }}">
                            <td data-label="Asked">{{ $request->created_at->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }}<span class="block text-xs text-zinc-500">by {{ $request->requester?->name }}</span></td>
                            <td data-label="Customer"><a class="ba-touch-link text-accent" href="{{ route('admin.billing.accounts.show', $request->customer_id) }}" wire:navigate>{{ $request->customer?->name }}</a><span class="block text-xs text-zinc-500">{{ $request->customer?->customer_number }}</span></td>
                            <td data-label="What">{{ $request->label() }}
                                @if ($request->payment)<span class="block text-xs text-zinc-500">{{ $request->payment->payment_number }}{{ $request->payment->transaction_reference ? ' · '.$request->payment->transaction_reference : '' }}{{ ($to = $transferTo($request)) ? ' → '.$to : '' }}</span>@endif
                                @if ($request->kind === 'REFUND')<span class="block text-xs text-zinc-500">{{ $request->payload['method'] ?? '' }}{{ ($request->payload['reference'] ?? '') !== '' ? ' · '.$request->payload['reference'] : '' }}</span>@endif
                                @if ($request->kind === 'BANK_PAYMENT' && $request->bankLine)<span class="block text-xs text-zinc-500">{{ $request->bankLine->account?->name }} statement, {{ $request->bankLine->posted_on->format('j M Y') }} · reference {{ $request->payload['reference'] ?? '' }}</span>@endif
                            </td>
                            <td data-label="Amount" class="ba-stack-key text-right"><x-ui.money :amount="$request->amount" /></td>
                            <td data-label="Reason" class="!whitespace-normal">{{ $request->reason }}</td>
                            <td class="ba-table-actions">
                                @if ($request->requested_by === $meId)
                                    <span class="text-xs text-zinc-500">Waiting for the other administrator</span>
                                    <flux:button size="sm" wire:click="confirmReject({{ $request->id }})">Withdraw</flux:button>
                                @else
                                    <flux:button size="sm" variant="primary" wire:click="confirmApprove({{ $request->id }})">Approve</flux:button>
                                    <flux:button size="sm" wire:click="confirmReject({{ $request->id }})">Refuse</flux:button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </section>

    @if ($recent->isNotEmpty())
        <section aria-labelledby="recent-heading" class="space-y-3">
            <flux:heading level="2" id="recent-heading" size="lg">Recently decided</flux:heading>
            <table class="ba-table ba-table-stack">
                <thead><tr><th>Decided</th><th>Customer</th><th>What</th><th class="text-right">Amount</th><th>Status</th><th>Outcome</th></tr></thead>
                <tbody>
                    @foreach ($recent as $request)
                        <tr wire:key="decided-{{ $request->id }}">
                            <td data-label="Decided">{{ $request->decided_at?->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }}<span class="block text-xs text-zinc-500">asked by {{ $request->requester?->name }}, {{ $request->status === 'CANCELLED' ? 'withdrawn' : 'decided by '.$request->decider?->name }}</span></td>
                            <td data-label="Customer"><a class="ba-touch-link text-accent" href="{{ route('admin.billing.accounts.show', $request->customer_id) }}" wire:navigate>{{ $request->customer?->name }}</a></td>
                            <td data-label="What">{{ $request->label() }}</td>
                            <td data-label="Amount" class="ba-stack-key text-right"><x-ui.money :amount="$request->amount" /></td>
                            <td data-label="Status"><x-ui.status-badge :status="$request->status" /></td>
                            <td data-label="Outcome" class="!whitespace-normal">{{ $request->result ?? $request->decision_note }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif

    <x-ui.confirm name="approve-request" title="Approve and carry it out?" action="approve" confirm-label="Approve">
        @if ($selected)
            <p><strong>{{ $selected->label() }}</strong> of <x-ui.money :amount="$selected->amount" /> for {{ $selected->customer?->name }} ({{ $selected->customer?->customer_number }}), asked for by {{ $selected->requester?->name }}.</p>
            <p>Reason given: {{ $selected->reason }}</p>
            @if ($selected->kind === 'BANK_PAYMENT' && $selected->bankLine)
                <p>Statement line: {{ $selected->bankLine->account?->name }}, {{ $selected->bankLine->posted_on->format('j M Y') }}, {{ $selected->bankLine->description }}{{ $selected->bankLine->reference ? ' · '.$selected->bankLine->reference : '' }}. Bank reference to record: {{ $selected->payload['reference'] ?? '' }}.</p>
            @endif
            <p>It is done at once, in your name, and shows on the customer's account.</p>
        @endif
    </x-ui.confirm>

    <flux:modal name="reject-request" class="w-full max-w-lg">
        <form wire:submit="reject" class="space-y-5">
            @if ($selected && $selected->requested_by === $meId)
                <flux:heading level="2" size="lg">Withdraw this request?</flux:heading>
                <flux:text>{{ $selected->label() }} of <x-ui.money :amount="$selected->amount" /> for {{ $selected->customer?->name }}. Nothing changes on the account.</flux:text>
            @elseif ($selected)
                <flux:heading level="2" size="lg">Refuse this request?</flux:heading>
                <flux:text>{{ $selected->label() }} of <x-ui.money :amount="$selected->amount" /> for {{ $selected->customer?->name }}, asked for by {{ $selected->requester?->name }}. Nothing changes on the account.</flux:text>
                <flux:textarea wire:model="decisionNote" label="Why it is refused" rows="2" />
            @endif
            <flux:error name="approval" />
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">Go back</flux:button></flux:modal.close>
                <flux:button type="submit" variant="danger">{{ $selected && $selected->requested_by === $meId ? 'Withdraw' : 'Refuse' }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
