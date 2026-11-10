<?php

use App\Imports\Customers\CustomerServiceImportExecution;
use App\Imports\Customers\CustomerServiceImportPlanning;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportRun;
use App\Models\CustomerServiceImportApproval;
use App\Models\CustomerServiceImportPlan;
use App\Models\CustomerServiceImportReconciliation;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    #[Locked]
    public ?string $batchId = null;

    #[Locked]
    public ?string $identityPlanId = null;

    #[Locked]
    public ?string $servicePlanId = null;

    #[Locked]
    public bool $embedded = false;

    public string $expectedHash = '';

    public string $approvalReason = '';

    public bool $serviceAcknowledged = false;

    public function boot(): void
    {
        $this->administrator();
    }

    public function mount(): void
    {
        foreach (['batch' => 'batchId', 'identityPlan' => 'identityPlanId', 'servicePlan' => 'servicePlanId'] as $query => $property) {
            $value = request()->query($query);
            if ($value !== null) {
                abort_unless(is_string($value) && Str::isUuid($value), 404);
                $this->{$property} = $value;
            }
        }
        if ($this->batchId !== null) {
            CustomerImportBatch::query()->findOrFail($this->batchId);
        }
        if ($this->identityPlanId !== null) {
            CustomerImportRun::query()->where('batch_id', $this->batchId)->where('stage', 'IDENTITY')->findOrFail($this->identityPlanId);
        }
        if ($this->servicePlanId !== null) {
            CustomerServiceImportPlan::query()->where('batch_id', $this->batchId)->findOrFail($this->servicePlanId);
        }
    }

    public function selectBatch(string $id): void
    {
        abort_unless(Str::isUuid($id), 404);
        $batch = CustomerImportBatch::query()->findOrFail($id);
        $this->batchId = (string) $batch->id;
        $this->identityPlanId = null;
        $this->servicePlanId = null;
        $this->resetPage();
    }

    public function selectIdentityPlan(string $id): void
    {
        abort_unless($this->batchId !== null && Str::isUuid($id), 404);
        $plan = CustomerImportRun::query()->where('batch_id', $this->batchId)->where('stage', 'IDENTITY')->findOrFail($id);
        $this->identityPlanId = (string) $plan->id;
        $this->servicePlanId = null;
        $this->resetPage();
    }

    public function prepareServicePlan(CustomerServiceImportPlanning $planning): void
    {
        $this->administrator();
        $identity = CustomerImportRun::query()->where('batch_id', $this->batchId)->where('stage', 'IDENTITY')->findOrFail($this->identityPlanId);
        $plan = $planning->prepare($identity, $this->administrator());
        $this->servicePlanId = (string) $plan->id;
        $this->expectedHash = $plan->plan_hash;
        $this->resetPage();
    }

    public function selectServicePlan(string $id): void
    {
        abort_unless($this->batchId !== null && Str::isUuid($id), 404);
        $plan = CustomerServiceImportPlan::query()->where('batch_id', $this->batchId)->findOrFail($id);
        $this->servicePlanId = (string) $plan->id;
        $this->expectedHash = $plan->plan_hash;
        $this->resetPage();
    }

    public function approveServicePlan(CustomerServiceImportExecution $execution): void
    {
        $this->administrator();
        $plan = CustomerServiceImportPlan::query()->where('batch_id', $this->batchId)->findOrFail($this->servicePlanId);
        $execution->approve($plan, $this->administrator(), $this->expectedHash, $this->approvalReason, $this->serviceAcknowledged);
        $this->approvalReason = '';
        $this->serviceAcknowledged = false;
    }

    public function executeServiceChunk(CustomerServiceImportExecution $execution): void
    {
        $this->administrator();
        $plan = CustomerServiceImportPlan::query()->where('batch_id', $this->batchId)->findOrFail($this->servicePlanId);
        $approval = CustomerServiceImportApproval::query()->where('plan_id', $plan->id)->orderByDesc('approved_at')->firstOrFail();
        $execution->execute($plan, $approval, $this->administrator(), 25);
        $this->resetPage();
    }

    public function reconcileServicePlan(CustomerServiceImportExecution $execution): void
    {
        $this->administrator();
        $plan = CustomerServiceImportPlan::query()->where('batch_id', $this->batchId)->findOrFail($this->servicePlanId);
        $approval = CustomerServiceImportApproval::query()->where('plan_id', $plan->id)->orderByDesc('approved_at')->firstOrFail();
        $execution->reconcile($plan, $approval, $this->administrator());
    }

    public function with(CustomerServiceImportPlanning $planning, CustomerServiceImportExecution $execution): array
    {
        $batches = CustomerImportBatch::query()->where('status', 'PREVIEWED')->orderByDesc('created_at')->paginate(10, pageName: 'serviceBatchesPage');
        $identityPlans = $this->batchId === null ? collect() : CustomerImportRun::query()
            ->where('batch_id', $this->batchId)->where('stage', 'IDENTITY')->orderByDesc('created_at')->get();
        $plans = $this->batchId === null ? collect() : CustomerServiceImportPlan::query()
            ->where('batch_id', $this->batchId)->orderByDesc('planned_at')->get();
        $plan = $this->servicePlanId === null ? null : CustomerServiceImportPlan::query()
            ->where('batch_id', $this->batchId)->find($this->servicePlanId);
        $items = $plan?->items()->orderBy('id')->paginate(50, pageName: 'serviceItemsPage');
        $approval = $plan?->approvals()->orderByDesc('approved_at')->first();
        $summary = $plan === null ? null : $execution->summary($plan, $approval);
        $reconciliation = $approval === null ? null : CustomerServiceImportReconciliation::query()
            ->where('approval_id', $approval->id)->orderByDesc('recorded_at')->first();

        return [
            'batches' => $batches,
            'identityPlans' => $identityPlans,
            'plans' => $plans,
            'plan' => $plan,
            'items' => $items,
            'approval' => $approval,
            'summary' => $summary,
            'reconciliation' => $reconciliation,
            'administrator' => $this->administrator(),
            'executionEnabled' => config('customer-imports.service_execution_enabled') === true,
        ];
    }

    private function administrator(): User
    {
        $user = Auth::user();
        if (! $user instanceof User || ! $user->active || $user->role !== 'ADMIN') {
            throw new AuthorizationException('Only an active administrator may access customer service imports.');
        }

        return $user;
    }
};
?>

<div class="space-y-6">
    @unless ($embedded)
    <header class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <flux:heading size="xl">Customer service import</flux:heading>
            <flux:text class="mt-2">Review an immutable Stage B plan for connections, meters, installation baselines and source status history.</flux:text>
        </div>
        <flux:button :href="route('admin.customers.import')" wire:navigate>Identity import</flux:button>
    </header>
    @endunless

    <section class="space-y-2 rounded-xl border border-amber-300 bg-amber-50 p-5 text-amber-950 dark:bg-amber-950 dark:text-amber-100" aria-labelledby="service-import-safety">
        <h2 id="service-import-safety" class="font-semibold">Connection and meter review</h2>
        <p class="text-sm">ConnectionDate is used as the established connection date and meter installation date. OpeningReading is used as the meter installation baseline. Valid disconnection/reconnection dates are retained as status-event history.</p>
        <p class="text-sm">Identity bindings and active migration holds are required. Ambiguous or conflicting service rows are review-only. Financial balances, fees, payments, bills, readings after installation, billing activation and hold release are excluded.</p>
        <p role="status" class="text-sm font-medium">{{ $executionEnabled ? 'Connection and meter import is available after exact plan approval and target authorization.' : 'Connection and meter execution is disabled. Review does not write service records.' }}</p>
        @error('service_import')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
        @error('service_plan')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
    </section>

    @unless ($embedded)
    <section class="space-y-4 rounded-xl border p-5">
        <flux:heading size="lg">Select a saved customer file</flux:heading>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <caption class="sr-only">Available source previews</caption>
                <thead><tr><th class="p-2 text-left">Source</th><th class="p-2 text-left">Rows</th><th class="p-2 text-left">Created</th><th class="p-2 text-left">Action</th></tr></thead>
                <tbody>
                    @forelse ($batches as $batch)
                        <tr class="border-t">
                            <td class="p-2">{{ $batch->source_name }}</td>
                            <td class="p-2">{{ $batch->summary['total'] ?? 0 }}</td>
                            <td class="p-2">{{ $batch->created_at?->format('Y-m-d H:i') }}</td>
                            <td class="p-2"><flux:button size="sm" wire:click="selectBatch('{{ $batch->id }}')">Select preview</flux:button></td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="p-3">No saved previews are available.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $batches->links() }}
    </section>

    @if ($batchId && ! $embedded)
        <section class="space-y-4 rounded-xl border p-5">
            <flux:heading size="lg">Select the reviewed customer import</flux:heading>
            <p class="text-sm">Service records are linked only to customers created and bound by the selected identity plan.</p>
            <div class="flex flex-wrap gap-2">
                @forelse ($identityPlans as $identityPlan)
                    <flux:button size="sm" wire:click="selectIdentityPlan('{{ $identityPlan->id }}')">Plan {{ substr($identityPlan->id, 0, 8) }} · {{ $identityPlan->summary['total'] }} identities</flux:button>
                @empty
                    <p>No identity plans exist for this preview.</p>
                @endforelse
            </div>
            @if ($identityPlanId)
                <flux:button wire:click="prepareServicePlan">Prepare immutable service plan</flux:button>
            @endif
        </section>
    @endif
    @endunless

    @if ($plans->isNotEmpty())
        <section class="space-y-4 rounded-xl border p-5">
            <flux:heading size="lg">Saved connection and meter plans</flux:heading>
            <div class="flex flex-wrap gap-2">
                @foreach ($plans as $savedPlan)
                    <flux:button size="sm" wire:click="selectServicePlan('{{ $savedPlan->id }}')">{{ substr($savedPlan->id, 0, 8) }} · {{ $savedPlan->planned_payload['summary']['ready'] }} ready</flux:button>
                @endforeach
            </div>
        </section>
    @endif

    @if ($plan && $items)
        <section class="space-y-4 rounded-xl border p-5">
            <flux:heading size="lg">Review connection and meter records</flux:heading>
            <dl class="grid gap-3 sm:grid-cols-4">
                <div><dt class="text-sm text-zinc-500">Total</dt><dd class="font-semibold">{{ $plan->planned_payload['summary']['total'] }}</dd></div>
                <div><dt class="text-sm text-zinc-500">Ready</dt><dd class="font-semibold">{{ $plan->planned_payload['summary']['ready'] }}</dd></div>
                <div><dt class="text-sm text-zinc-500">Review required</dt><dd class="font-semibold">{{ $plan->planned_payload['summary']['review_required'] }}</dd></div>
                <div><dt class="text-sm text-zinc-500">Blocked</dt><dd class="font-semibold">{{ $plan->planned_payload['summary']['blocked'] }}</dd></div>
            </dl>
            <p class="break-all font-mono text-xs">Plan SHA-256: {{ $plan->plan_hash }}</p>
            <p class="break-all font-mono text-xs">Local authorization selection SHA-256: {{ $plan->planned_payload['selection_hash'] }}</p>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <caption class="sr-only">Paginated service import plan rows</caption>
                    <thead><tr><th class="p-2 text-left">Source row</th><th class="p-2 text-left">Customer</th><th class="p-2 text-left">Service status</th><th class="p-2 text-left">Meter</th><th class="p-2 text-left">Baseline</th><th class="p-2 text-left">Issues</th></tr></thead>
                    <tbody>
                        @foreach ($items as $item)
                            @php($data = $item->planned_payload)
                            @php($payload = $data['payload'] ?? [])
                            <tr class="border-t align-top">
                                <th class="p-2">{{ $data['source_row'] }}</th>
                                <td class="p-2">{{ $data['customer_id'] ? 'Bound customer #'.$data['customer_id'] : 'Unbound' }}</td>
                                <td class="p-2">{{ $payload['connection_status'] ?? '—' }}</td>
                                <td class="p-2">{{ $payload['meter_number'] ?? '—' }}</td>
                                <td class="p-2">{{ $payload['initial_reading'] ?? '—' }}</td>
                                <td class="p-2">@foreach ($data['issues'] as $issue)<p>{{ $issue['field'] }}: {{ $issue['message'] }}</p>@endforeach @if ($data['issues'] === [])—@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $items->links() }}

            <h3 class="font-semibold">Execution summary</h3>
            <p>Created {{ $summary['created'] }} · Identical retries {{ $summary['identical_retry'] }} · Conflicts {{ $summary['conflict'] }} · Skipped {{ $summary['skipped'] }} · Pending {{ $summary['pending'] }}</p>

            @if ($approval)
                <section class="space-y-2 rounded-lg border p-4" aria-labelledby="service-reconciliation">
                    <h3 id="service-reconciliation" class="font-semibold">Latest reconciliation</h3>
                    @if ($reconciliation)
                        <p role="status" class="font-medium">{{ $reconciliation->status }} · recorded {{ $reconciliation->recorded_at->format('Y-m-d H:i:s T') }}</p>
                        <p class="break-all font-mono text-xs">Report SHA-256: {{ $reconciliation->report_hash }}</p>
                        <dl class="grid gap-2 text-sm sm:grid-cols-3">
                            <div><dt>Service mismatches</dt><dd>{{ $reconciliation->report['service_mismatches'] ?? '—' }}</dd></div>
                            <div><dt>Hold mismatches</dt><dd>{{ $reconciliation->report['held_customer_mismatches'] ?? '—' }}</dd></div>
                            <div><dt>Unexpected financial/service records</dt><dd>{{ $reconciliation->report['unexpected_financial_records'] ?? '—' }}</dd></div>
                        </dl>
                    @else
                        <p>No reconciliation has been recorded for this approval yet.</p>
                    @endif
                    <flux:button size="sm" wire:click="reconcileServicePlan">Record reconciliation</flux:button>
                </section>
            @endif

            @if (! $approval || ! $approval->expires_at->isFuture())
                <form wire:submit="approveServicePlan" class="space-y-3 rounded-lg border p-4">
                    <flux:heading size="md">Approve this exact immutable plan</flux:heading>
                    <p class="text-sm">Approval expires after 60 minutes. Execution remains subject to the server gate and local target authorization.</p>
                    <flux:textarea wire:model="approvalReason" label="Approval reason" required maxlength="1000" />
                    <label class="flex items-start gap-2 text-sm"><input type="checkbox" wire:model="serviceAcknowledged" required><span>I reviewed this plan and authorize only eligible connection, meter, installation and status-history records. Financial records remain excluded; all customer holds remain in place.</span></label>
                    <flux:button type="submit" variant="primary">Approve service plan</flux:button>
                </form>
            @elseif ($summary['pending'] > 0)
                <div class="space-y-2 rounded-lg border border-amber-300 p-4">
                    <p>Approved by administrator #{{ $approval->approved_by }} until {{ $approval->expires_at->format('Y-m-d H:i:s T') }}.</p>
                    <flux:button wire:click="executeServiceChunk" variant="primary">Execute next 25 eligible rows</flux:button>
                    <p class="text-xs">Rows commit independently. Conflicts stop neither unrelated rows nor the system, but never overwrite existing records. Review reconciliation before continuing.</p>
                </div>
            @endif
        </section>
    @endif
</div>
