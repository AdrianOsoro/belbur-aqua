<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\ReconnectionRequest;
use App\Models\WorkOrder;
use App\Models\Zone;
use App\Queries\CustomerDirectory;
use App\Services\ConnectionStatusService;
use App\Services\ReconnectionService;
use App\Services\WorkOrderService;
use App\Support\BusinessDate;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

new #[Title('Jobs')] class extends Component
{
    use WithFileUploads, WithPagination;

    #[Url]
    public string $show = 'open';

    #[Url]
    public string $type = '';

    #[Url]
    public string $zone = '';

    #[Url]
    public string $search = '';

    #[Url(as: 'job')]
    public ?int $openId = null;

    /** The job window is open. */
    public bool $showDetail = false;

    public function closeJob(): void
    {
        $this->openId = null;
        $this->showDetail = false;
    }

    /** @var array{type: string, priority: string, title: string, description: string, customer_id: int|null, connection_id: int|null, zone: string, assignee: string, due_on: string} new job form */
    public array $form = ['type' => '', 'priority' => 'NORMAL', 'title' => '', 'description' => '', 'customer_id' => null, 'connection_id' => null, 'zone' => '', 'assignee' => '', 'due_on' => ''];

    public string $customerSearch = '';

    /** Closing a job. */
    public string $outcome = '';

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $photo = null;

    /** The day the water was turned on or off, for a reconnection or disconnection job. */
    public string $doneOn = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function mount(): void
    {
        $this->showDetail = $this->openId !== null;
        $this->doneOn = BusinessDate::today()->toDateString();
        if ($this->openId === null && request()->boolean('start')) {
            $this->startQueue();
        }
        // Raised from another page: /admin/jobs?new=1&customer=..&connection=..&type=..&title=..
        if (request()->boolean('new')) {
            $this->startNew(
                request()->integer('customer') ?: null,
                request()->integer('connection') ?: null,
                (string) request()->query('type', ''),
                (string) request()->query('title', ''),
            );
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['show', 'type', 'zone', 'search'], true)) {
            $this->resetPage();
        }
    }

    public function startNew(?int $customerId = null, ?int $connectionId = null, string $type = '', string $title = ''): void
    {
        $this->resetValidation();
        $connection = $connectionId ? Connection::query()->find($connectionId) : null;
        $this->form = [
            'type' => array_key_exists($type, WorkOrder::TYPES) ? $type : '', 'priority' => 'NORMAL', 'title' => mb_substr($title, 0, 200), 'description' => '',
            'customer_id' => $connection->customer_id ?? $customerId, 'connection_id' => $connection?->id,
            'zone' => (string) ($connection->zone ?? ''), 'assignee' => '', 'due_on' => '',
        ];
        $this->customerSearch = '';
        if ($connection === null && $customerId !== null) {
            $this->chooseCustomer($customerId);
        }
        Flux::modal('job-new')->show();
    }

    public function chooseCustomer(?int $customerId): void
    {
        $this->form['customer_id'] = $customerId;
        $this->form['connection_id'] = $customerId ? Connection::query()->where('customer_id', $customerId)->orderByRaw("status = 'ACTIVE' DESC")->value('id') : null;
        $this->form['zone'] = (string) ($this->form['connection_id'] ? Connection::query()->whereKey($this->form['connection_id'])->value('zone') : '');
    }

    /** @var array{id: int|null, type: string, title: string, description: string, zone: string, assignee: string, every_days: int|string, next_due_on: string} repeating maintenance (raised as jobs by itself on each due date) */
    public array $repeat = ['id' => null, 'type' => 'MAINTENANCE', 'title' => '', 'description' => '', 'zone' => '', 'assignee' => '', 'every_days' => '30', 'next_due_on' => ''];

    public function openRepeating(): void
    {
        $this->editRepeating(null);
        Flux::modal('jobs-repeating')->show();
    }

    public function editRepeating(?int $id): void
    {
        $this->resetValidation();
        $job = $id ? \App\Models\RecurringJob::query()->findOrFail($id) : null;
        $this->repeat = $job === null
            ? ['id' => null, 'type' => 'MAINTENANCE', 'title' => '', 'description' => '', 'zone' => '', 'assignee' => '', 'every_days' => '30', 'next_due_on' => BusinessDate::today()->toDateString()]
            : ['id' => $job->id, 'type' => $job->type, 'title' => $job->title, 'description' => (string) $job->description, 'zone' => (string) $job->zone,
                'assignee' => (string) $job->assignee, 'every_days' => (string) $job->every_days, 'next_due_on' => $job->next_due_on->toDateString()];
    }

    public function saveRepeating(\App\Services\RecurringJobService $service): void
    {
        $existing = $this->repeat['id'] ? \App\Models\RecurringJob::query()->findOrFail($this->repeat['id']) : null;
        try {
            $service->save($this->repeat, Auth::user(), $existing);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($messages, $key) => ['repeat.'.$key => $messages])->all());
        }
        $this->dispatch('toast', message: $existing ? 'Repeating job saved.' : 'Repeating job added: it is raised by itself on each due date.', type: 'success');
        $this->editRepeating(null);
    }

    public function toggleRepeating(int $id, \App\Services\RecurringJobService $service): void
    {
        $job = \App\Models\RecurringJob::query()->findOrFail($id);
        $service->setActive($job, ! $job->active, Auth::user());
    }

    public function create(WorkOrderService $service): void
    {
        $order = $service->create($this->form, Auth::user());
        Flux::modal('job-new')->close();
        $this->openId = $order->id;
        $this->doneOn = BusinessDate::today()->toDateString();
        $this->showDetail = true;
        $this->dispatch('toast', message: $order->number().' raised.', type: 'success');
    }

    public function open(int $id): void
    {
        $this->openId = $id;
        $this->showDetail = true;
        $this->doneMessage = null;
        $this->reset('outcome', 'photo');
        $this->doneOn = BusinessDate::today()->toDateString();
        $this->resetValidation();
    }

    public function setStatus(string $status, WorkOrderService $service): void
    {
        $service->update(WorkOrder::query()->findOrFail($this->openId), ['status' => $status], Auth::user());
    }

    /** @param  array<string, string>|null  $seen  the job's details as the panel showed them */
    public function saveDetails(string $assignee, string $dueOn, string $priority, ?array $seen = null): void
    {
        try {
            app(WorkOrderService::class)->update(WorkOrder::query()->findOrFail($this->openId), ['assignee' => trim($assignee) ?: null, 'due_on' => $dueOn ?: null, 'priority' => $priority], Auth::user(), $seen);
        } catch (\Illuminate\Validation\ValidationException $e) {
            // (The details row has no place for a field message: a refusal showed nothing, or an error page.)
            $this->dispatch('toast', message: (string) collect($e->errors())->flatten()->first(), type: 'error');

            return;
        }
        $this->dispatch('toast', message: 'Job updated.', type: 'success');
    }

    public function complete(WorkOrderService $service): void
    {
        $queue = $this->queue();
        $this->validate(['photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192']]);
        $path = $this->photo ? \App\Support\Photos::store($this->photo, 'jobs/'.now()->format('Y/m')) : null;
        try {
            $this->sayIfClosedMeanwhile(fn () => $service->complete(WorkOrder::query()->findOrFail($this->openId), $this->outcome, Auth::user(), $path));
            $path = null;
            $this->reset('outcome', 'photo');
            $this->advance($queue, 'Job done.');
        } finally {
            if ($path) {
                Storage::disk('reading-photos')->delete($path);
            }
        }
        $this->reset('outcome', 'photo');
    }

    /**
     * A reconnection or disconnection job done in the field: records the actual result here (the water is on, or
     * off), which also closes the job. Before, the job sent the admin to another page to do it.
     */
    /** @var array{job: int, type: string, connection: string, customer: string, date: string}|array{} what the field-result dialog is about */
    #[\Livewire\Attributes\Locked]
    public array $fieldConfirm = [];

    /** Checks the date first, then asks: the water going on or off changes the connection and closes the job. */
    public function confirmFieldResult(): void
    {
        $this->validate([
            'doneOn' => ['required', 'date', 'before_or_equal:'.BusinessDate::today()->toDateString()],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
        ], ['doneOn.before_or_equal' => 'The date cannot be in the future.'], ['doneOn' => 'date']);
        $job = WorkOrder::query()->with('connection', 'customer')->findOrFail($this->openId);
        $this->fieldConfirm = ['job' => $job->id, 'type' => $job->type, 'connection' => (string) $job->connection?->connection_number,
            'customer' => (string) ($job->customer->name ?? ''), 'date' => \Carbon\CarbonImmutable::parse($this->doneOn)->format('j M Y')];
        Flux::modal('confirm-field-result')->show();
    }

    public function fieldResultConfirmed(ReconnectionService $reconnections, ConnectionStatusService $statuses): void
    {
        $job = (int) ($this->fieldConfirm['job'] ?? 0);
        $this->fieldConfirm = [];
        Flux::modal('confirm-field-result')->close();
        // (The dialog was about one job: moved on to another meanwhile, nothing is recorded.)
        if ($job === 0 || $job !== $this->openId) {
            return;
        }
        $this->recordFieldResult($reconnections, $statuses);
    }

    public function recordFieldResult(ReconnectionService $reconnections, ConnectionStatusService $statuses): void
    {
        $this->validate([
            'doneOn' => ['required', 'date', 'before_or_equal:'.BusinessDate::today()->toDateString()],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
        ], ['doneOn.before_or_equal' => 'The date cannot be in the future.'], ['doneOn' => 'date']);
        $queue = $this->queue();
        $job = WorkOrder::query()->with('connection')->findOrFail($this->openId);
        $connection = $job->connection ?? throw ValidationException::withMessages(['outcome' => 'This job has no connection.']);
        $date = \Carbon\CarbonImmutable::parse($this->doneOn);
        $note = trim($this->outcome) ?: null;
        // The photo is stored before the water is recorded on or off (as complete() and record-reading do): stored
        // after, a failed write said "Try again" about a change already made, and staff redid it in the field.
        $photoPath = $this->photo ? \App\Support\Photos::store($this->photo, 'jobs/'.now()->format('Y/m')) : null;
        try {
            $this->sayIfClosedMeanwhile(function () use ($job, $connection, $date, $note, $reconnections, $statuses) {
                if ($job->type === 'RECONNECTION' && $connection->status === 'DISCONNECTED') {
                    $request = ReconnectionRequest::query()->where('connection_id', $connection->id)->where('status', 'APPROVED')->latest('id')->first()
                        ?? throw ValidationException::withMessages(['outcome' => 'This reconnection is not approved (the customer may still owe, or the approval was withdrawn). Check the account before turning the water on.']);
                    $reconnections->confirm($request, $date, Auth::user(), $note);
                } elseif ($job->type === 'DISCONNECTION' && $connection->status === 'ACTIVE') {
                    $statuses->disconnect($connection, $date, 'Non-payment of bills', Auth::user(), $note, (string) Str::uuid(), $connection->statusEvents()->orderByDesc('id')->value('id'));
                } else {
                    throw ValidationException::withMessages(['outcome' => 'The connection is already '.strtolower($connection->status).': complete the job instead.']);
                }
            });
        } catch (\Throwable $e) {
            // Nothing was recorded: the stored photo would be left with no job pointing at it.
            $photoPath !== null && \Illuminate\Support\Facades\Storage::disk('reading-photos')->delete($photoPath);
            throw $e;
        }
        if ($photoPath !== null) {
            WorkOrder::query()->whereKey($job->id)->update(['photo_path' => $photoPath]);
        }
        $this->reset('outcome', 'photo');
        $this->advance($queue, ($job->type === 'RECONNECTION' ? 'Reconnected ' : 'Disconnected ').$connection->connection_number.': job done.');
    }

    public function cancel(WorkOrderService $service): void
    {
        $queue = $this->queue();
        $this->sayIfClosedMeanwhile(fn () => $service->cancel(WorkOrder::query()->findOrFail($this->openId), $this->outcome, Auth::user()));
        $this->reset('outcome');
        $this->advance($queue, 'Job cancelled.');
    }

    public function reopen(WorkOrderService $service): void
    {
        try {
            $service->reopen(WorkOrder::query()->findOrFail($this->openId), Auth::user());
            $this->dispatch('toast', message: 'Job reopened.', type: 'success');
        } catch (ValidationException $e) {
            $this->dispatch('toast', message: (string) collect($e->errors())->flatten()->first(), type: 'error');
        }
    }

    /**
     * A job closed by another administrator meanwhile: its outcome box is gone, so the refusal beside it was never
     * seen. Say it as a toast.
     */
    private function sayIfClosedMeanwhile(callable $action): void
    {
        try {
            $action();
        } catch (ValidationException $e) {
            if (! (WorkOrder::query()->find($this->openId)?->isOpen() ?? false)) {
                $this->dispatch('toast', message: (string) collect($e->errors())->flatten()->first().' Another administrator closed it meanwhile.', type: 'error');
            }
            throw $e;
        }
    }

    /** @return \Illuminate\Database\Eloquent\Builder<WorkOrder> the jobs listed, in list order */
    private function filtered(): \Illuminate\Database\Eloquent\Builder
    {
        $today = BusinessDate::today()->toDateString();

        return WorkOrder::query()
            ->when($this->show === 'open', fn ($q) => $q->open())
            ->when($this->show === 'overdue', fn ($q) => $q->open()->where('due_on', '<', $today))
            ->when($this->show === 'urgent', fn ($q) => $q->open()->where(fn ($q) => $q->where('priority', 'URGENT')->orWhere('due_on', '<', $today)))
            ->when($this->show === 'closed', fn ($q) => $q->whereNotIn('status', WorkOrder::OPEN_STATUSES))
            ->when($this->type !== '', fn ($q) => $q->where('type', $this->type))
            ->when($this->zone !== '', fn ($q) => $q->where('zone', $this->zone))
            ->when(trim($this->search) !== '', function ($q) {
                $like = '%'.trim($this->search).'%';
                $q->where(fn ($q) => $q->where('title', 'ilike', $like)->orWhere('assignee', 'ilike', $like)
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'ilike', $like)->orWhere('customer_number', 'ilike', $like))
                    ->orWhereRaw("CONCAT('JOB-', LPAD(id::text, 5, '0')) ILIKE ?", [$like]));
            })
            ->orderByRaw("CASE priority WHEN 'URGENT' THEN 0 WHEN 'NORMAL' THEN 1 ELSE 2 END")
            ->orderByRaw('due_on NULLS LAST')->orderBy('id');
    }

    /** @return list<int> */
    private function queue(): array
    {
        return array_values(array_map('intval', $this->filtered()->limit(500)->pluck('id')->all()));
    }

    public function startQueue(): void
    {
        $first = $this->queue()[0] ?? null;
        if ($first !== null) {
            $this->open($first);
        }
    }

    public function step(int $direction): void
    {
        $queue = $this->queue();
        $index = array_search($this->openId, $queue, true);
        $target = $index === false ? ($queue[0] ?? null) : ($queue[$index + $direction] ?? null);
        if ($target !== null) {
            $this->open($target);
        }
    }

    public ?string $doneMessage = null;

    /**
     * After closing a job: open the next one in the list, or close the window when there is none.
     *
     * @param  list<int>  $queue
     */
    private function advance(array $queue, string $done): void
    {
        $remaining = $this->queue();
        $index = array_search($this->openId, $queue, true);
        $next = null;
        foreach ($index === false ? [] : array_slice($queue, $index + 1) as $candidate) {
            if (in_array($candidate, $remaining, true)) {
                $next = $candidate;
                break;
            }
        }
        if ($next !== null) {
            $this->open($next);
            $this->doneMessage = $done.' Now showing the next one ('.(array_search($next, $remaining, true) + 1).' of '.count($remaining).').';
        } else {
            $this->closeJob();
            $this->doneMessage = $done.' All done: nothing left in this list.';
        }
        $this->dispatch('toast', message: $this->doneMessage, type: 'success');
    }

    /** @return array<string, mixed> */
    public function with(CustomerDirectory $directory): array
    {
        $today = BusinessDate::today()->toDateString();
        $orders = \App\Support\Paging::within($this, fn () => $this->filtered()->with(['customer:id,name,customer_number', 'connection:id,connection_number'])
            ->paginate(25));

        return [
            'orders' => $orders,
            'counts' => [
                'open' => WorkOrder::query()->open()->count(),
                'overdue' => WorkOrder::query()->open()->where('due_on', '<', $today)->count(),
                // As the list it opens: urgent, or late.
                'urgent' => WorkOrder::query()->open()->where(fn ($q) => $q->where('priority', 'URGENT')->orWhere('due_on', '<', $today))->count(),
            ],
            'jobQueue' => $this->openId ? $this->queue() : [],
            'selected' => $this->openId ? WorkOrder::query()->with(['customer', 'connection', 'creator:id,name', 'completer:id,name'])->find($this->openId) : null,
            'zones' => Zone::names(),
            'matches' => $this->form['customer_id'] === null ? $directory->quickSearch($this->customerSearch, 6) : collect(),
            'formCustomer' => $this->form['customer_id'] ? Customer::query()->find($this->form['customer_id']) : null,
            'formConnections' => $this->form['customer_id'] ? Connection::query()->where('customer_id', $this->form['customer_id'])->orderBy('connection_number')->get() : collect(),
            'today' => $today,
        ];
    }
};

?>

<div class="space-y-8">
    <x-ui.page-header title="Jobs" description="Field work and customer requests: leaks, no water, meters to check, disconnections and reconnections to carry out.">
        <x-slot:actions>
            <flux:button :href="route('admin.jobs.print', array_filter(['zone' => $zone, 'type' => $type]))" target="_blank" icon="printer">Print field list</flux:button>
            <flux:button icon="arrow-path" wire:click="openRepeating">Repeating jobs</flux:button>
            <flux:button variant="primary" icon="plus" wire:click="startNew">New job</flux:button>
        </x-slot:actions>
    </x-ui.page-header>

    @if ($doneMessage && ! $showDetail)
        <x-ui.notice>{{ $doneMessage }}</x-ui.notice>
    @endif

    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
        <x-ui.stat label="Open" :pressed="$show === 'open'" wire:click="$set('show', 'open')">{{ number_format($counts['open']) }}</x-ui.stat>
        <x-ui.stat label="Past their date" :tone="$counts['overdue'] > 0 ? 'danger' : null" :pressed="$show === 'overdue'" wire:click="$set('show', 'overdue')">{{ number_format($counts['overdue']) }}</x-ui.stat>
        <x-ui.stat label="Urgent" hint="Shows urgent or late jobs" :tone="$counts['urgent'] > 0 ? 'warning' : null" :pressed="$show === 'urgent'" wire:click="$set('show', 'urgent')">{{ number_format($counts['urgent']) }}</x-ui.stat>
    </div>

    <x-ui.filter-bar id="job-filters" :active="(int) ($show !== 'open') + (int) ($type !== '') + (int) ($zone !== '')">
        <x-slot:search><flux:input wire:model.live.debounce.300ms="search" label="Search" icon="magnifying-glass" placeholder="Job, customer or who" /></x-slot:search>
        <flux:select wire:model.live="show" label="Show" class="w-40">
            <flux:select.option value="open">Open</flux:select.option>
            <flux:select.option value="overdue">Past their date</flux:select.option>
            <flux:select.option value="urgent">Urgent or late</flux:select.option>
            <flux:select.option value="closed">Closed</flux:select.option>
            <flux:select.option value="all">All</flux:select.option>
        </flux:select>
        <flux:select wire:model.live="type" label="Type" class="w-56">
            <flux:select.option value="">All types</flux:select.option>
            @foreach (WorkOrder::TYPES as $value => $label)<flux:select.option :value="$value">{{ $label }}</flux:select.option>@endforeach
        </flux:select>
        @if ($zones !== [])
            <flux:select wire:model.live="zone" label="Zone" class="w-44">
                <flux:select.option value="">All zones</flux:select.option>
                @foreach ($zones as $option)<flux:select.option :value="$option">{{ $option }}</flux:select.option>@endforeach
            </flux:select>
        @endif
    </x-ui.filter-bar>

    <div>
        <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
            <table class="ba-table ba-table-stack w-full text-sm">
                <thead><tr><th scope="col">Job</th><th scope="col">Customer</th><th scope="col">Who</th><th scope="col">By</th><th scope="col">Status</th></tr></thead>
                <tbody>
                    @forelse ($orders as $order)
                        <tr wire:key="job-{{ $order->id }}" wire:click="open({{ $order->id }})" @class(['cursor-pointer hover:bg-surface-subtle', 'bg-accent-soft' => $openId === $order->id])>
                            <td data-label="Job">
                                {{-- A real button, so the job opens from the keyboard too (the row click is a mouse shortcut). --}}
                                <button type="button" class="ba-touch-link text-left font-medium text-zinc-900 hover:underline" wire:click.stop="open({{ $order->id }})">{{ $order->title }}</button>
                                <span class="block text-xs text-zinc-500">{{ $order->number() }} · {{ $order->typeLabel() }}@if ($order->zone) · {{ $order->zone }}@endif</span>
                            </td>
                            <td data-label="Customer">{{ $order->customer?->name ?? 'No customer' }}@if ($order->connection)<span class="block text-xs text-zinc-500">{{ $order->connection->connection_number }}</span>@endif</td>
                            <td data-label="Who">{{ $order->assignee ?? 'Not assigned' }}</td>
                            <td data-label="By" @class(['whitespace-nowrap', 'font-medium text-red-700' => $order->isOpen() && $order->due_on && $order->due_on->toDateString() < $today])>{{ $order->due_on?->format('j M') ?? '—' }}</td>
                            <td data-label="Status" class="ba-stack-key">
                                @if ($order->priority === 'URGENT' && $order->isOpen())<flux:badge size="sm" color="red" class="mr-1">Urgent</flux:badge>@endif
                                <x-ui.status-badge :status="$order->status" />
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="p-0"><x-ui.empty title="No jobs here.">Try another filter, or raise a new job.</x-ui.empty></td></tr>
                    @endforelse
                </tbody>
            </table>
            @if ($orders->hasPages())<div class="p-3">{{ $orders->links() }}</div>@endif
        </div>

        <flux:modal name="job-detail" variant="flyout" class="w-full max-w-xl" wire:model.self="showDetail" wire:close="closeJob">
        @if ($selected)
                @if ($doneMessage)
                    <x-ui.notice class="mb-4">{{ $doneMessage }}</x-ui.notice>
                @endif
            @php($jobPosition = array_search($selected->id, $jobQueue, true))
            @if ($jobPosition !== false)
                <div class="mb-4 mr-8 flex items-center justify-between gap-2 rounded-lg bg-surface-subtle px-3 py-2 text-sm">
                    <flux:button size="sm" variant="ghost" icon="chevron-left" wire:click="step(-1)" :disabled="$jobPosition === 0">Previous</flux:button>
                    <span class="font-medium">{{ $jobPosition + 1 }} of {{ count($jobQueue) }}</span>
                    <flux:button size="sm" variant="ghost" icon:trailing="chevron-right" wire:click="step(1)" :disabled="$jobPosition >= count($jobQueue) - 1">Next</flux:button>
                </div>
            @endif
            <div class="space-y-4" aria-label="Job {{ $selected->number() }}" x-data="{ assignee: @js((string) $selected->assignee), dueOn: @js((string) $selected->due_on?->toDateString()), priority: @js($selected->priority), dueBad: false }">
                <div class="flex items-start justify-between gap-2">
                    <div>
                        <flux:heading level="2" size="lg">{{ $selected->title }}</flux:heading>
                        <flux:text>{{ $selected->number() }} · {{ $selected->typeLabel() }} · {{ WorkOrder::STATUSES[$selected->status] }}</flux:text>
                    </div>
                </div>
                @if ($selected->customer)
                    <p class="text-sm"><a class="font-medium text-accent hover:underline" href="{{ route('admin.billing.accounts.show', $selected->customer_id) }}" wire:navigate>{{ $selected->customer->name }} · {{ $selected->customer->customer_number }}</a>
                        @if ($selected->connection)<span class="block text-zinc-500">{{ $selected->connection->connection_number }}@if ($address = \App\Models\Connection::usableAddress($selected->connection->address)) · {{ $address }}@endif @if ($selected->zone) · {{ $selected->zone }}@endif</span>@endif
                        @if ($selected->customer->phone)<a class="block text-zinc-600" href="tel:{{ $selected->customer->phone }}">{{ $selected->customer->phone }}</a>@endif
                    </p>
                @endif
                @if ($selected->description)<p class="whitespace-pre-line text-sm text-zinc-700">{{ $selected->description }}</p>@endif
                <p class="text-xs text-zinc-500">Raised {{ $selected->created_at->timezone(BusinessDate::timezone())->format('j M Y H:i') }} by {{ $selected->creator?->name }}@if ($selected->source) (automatically) @endif</p>

                @php($fieldResult = $selected->isOpen() && $selected->connection && (($selected->type === 'RECONNECTION' && $selected->connection->status === 'DISCONNECTED') || ($selected->type === 'DISCONNECTION' && $selected->connection->status === 'ACTIVE')))
                @if ($fieldResult)
                    {{-- Recorded here: the job used to send the admin to Reconnections or Disconnections to do it. --}}
                    <div class="space-y-2 rounded-lg border border-accent-line bg-accent-soft/50 p-3">
                        <flux:heading size="sm">{{ $selected->type === 'RECONNECTION' ? 'Water back on?' : 'Water turned off?' }}</flux:heading>
                        <flux:input type="date" wire:model="doneOn" label="{{ $selected->type === 'RECONNECTION' ? 'Reconnected on' : 'Disconnected on' }}" size="sm" :max="$today" />
                        <flux:textarea wire:model="outcome" label="Note (optional)" rows="2" />
                        <flux:input type="file" wire:model="photo" accept="image/*" capture="environment" label="Photo (optional)" size="sm" />
                        <p wire:loading wire:target="photo" class="text-xs text-zinc-600" role="status">The photo is uploading…</p>
                        <flux:error name="outcome" />
                        <flux:button size="sm" variant="primary" wire:click="confirmFieldResult" wire:loading.attr="disabled" wire:target="photo, confirmFieldResult">
                            {{ $selected->type === 'RECONNECTION' ? 'Record reconnection' : 'Record disconnection' }}
                        </flux:button>
                    </div>
                @elseif ($selected->type === 'METER_FAULT' && $selected->customer_id && $selected->isOpen())
                    <flux:button size="sm" :href="route('admin.billing.accounts.show', ['customer' => $selected->customer_id, 'tab' => 'connections'])" wire:navigate>Replace meter</flux:button>
                @elseif ($selected->isOpen() && $selected->type === 'METER_CHECK' && $selected->connection?->status === 'ACTIVE')
                    {{-- Straight to this meter: the job said "record a reading on the reading page" and the customer had to be searched for. --}}
                    <flux:button size="sm" variant="primary" :href="route('readings.record', ['connection' => $selected->connection_id])" wire:navigate>Record reading</flux:button>
                @elseif ($selected->isOpen() && str_starts_with((string) $selected->source, 'read-round:'))
                    <flux:button size="sm" variant="primary" :href="route('readings.record')" wire:navigate>Record readings</flux:button>
                @elseif ($selected->isOpen() && $selected->customer_id && str_starts_with((string) $selected->source, 'health:duplicate_payment_reference:'))
                    <flux:button size="sm" variant="primary" :href="route('admin.billing.accounts.show', ['customer' => $selected->customer_id, 'tab' => 'payments'])" wire:navigate>Open their payments</flux:button>
                @elseif ($selected->isOpen() && str_starts_with((string) $selected->source, 'health:'))
                    <flux:button size="sm" variant="primary" :href="route('admin.reports.data-health')" wire:navigate>Open Data health</flux:button>
                @endif

                @if ($selected->isOpen())
                    <div class="grid gap-3 sm:grid-cols-2">
                        <flux:input x-model="assignee" label="Who" size="sm" placeholder="Name of staff or plumber" />
                        {{-- (A day the browser cannot read, 30/02 typed in, left the value empty: Save wiped the date with "Job updated.") --}}
                        <flux:input x-model="dueOn" type="date" label="Do by" size="sm" x-on:input="dueBad = $event.target.validity?.badInput === true" x-on:change="dueBad = $event.target.validity?.badInput === true" />
                        <flux:select x-model="priority" label="Priority" size="sm">
                            @foreach (WorkOrder::PRIORITIES as $value => $label)<flux:select.option :value="$value">{{ $label }}</flux:select.option>@endforeach
                        </flux:select>
                        <div class="flex items-end"><flux:button size="sm" x-on:click="if (dueBad) { window.baToast('Enter a real date, with a four-figure year.', 'error'); return; } $wire.saveDetails(assignee, dueOn, priority, @js(['assignee' => (string) $selected->assignee, 'due_on' => (string) $selected->due_on?->toDateString(), 'priority' => (string) $selected->priority]))">Save</flux:button></div>
                    </div>
                    @if ($selected->status === 'OPEN')
                        <flux:button size="sm" variant="ghost" wire:click="setStatus('IN_PROGRESS')">Mark in progress</flux:button>
                    @endif
                    <div class="space-y-2 border-t pt-3">
                        @if ($fieldResult)<flux:text class="text-xs">Not done? Cancel the job with a reason:</flux:text>@endif
                        @unless ($fieldResult)<flux:textarea wire:model="outcome" label="What was done" rows="2" />@endunless
                        @unless ($fieldResult)
                        <flux:input type="file" wire:model="photo" accept="image/*" capture="environment" label="Photo (optional)" size="sm" />
                        <p wire:loading wire:target="photo" class="text-xs text-zinc-600" role="status">The photo is uploading…</p>
                        <flux:error name="outcome" />
                        @endunless
                        <div class="flex gap-2">
                            @unless ($fieldResult)<flux:button size="sm" variant="primary" wire:click="complete" wire:loading.attr="disabled" wire:target="photo, complete">Complete</flux:button>@endunless
                            <flux:button size="sm" variant="ghost" wire:click="cancel">Cancel this job</flux:button>
                        </div>
                    </div>
                @else
                    <div class="rounded-lg bg-surface-subtle p-3 text-sm">
                        <p class="font-medium">{{ WorkOrder::STATUSES[$selected->status] }} {{ $selected->completed_at?->timezone(BusinessDate::timezone())->format('j M Y') }} by {{ $selected->completer?->name ?? '—' }}</p>
                        <p class="text-zinc-700">{{ $selected->outcome }}</p>
                        @if ($selected->photo_path)<a class="text-accent underline" href="{{ route('admin.jobs.photo', $selected) }}" target="_blank">Photo</a>@endif
                    </div>
                    @unless ($selected->connection?->status === 'CLOSED')
                        <flux:button size="sm" variant="ghost" wire:click="reopen">Reopen</flux:button>
                    @endunless
                    <flux:error name="status" />
                @endif
            </div>
        @endif
        </flux:modal>
    </div>

    <x-ui.confirm name="confirm-field-result" :title="($fieldConfirm['type'] ?? '') === 'RECONNECTION' ? 'Record that the water is back on?' : 'Record that the water is off?'" action="fieldResultConfirmed" :confirmLabel="($fieldConfirm['type'] ?? '') === 'RECONNECTION' ? 'Record reconnection' : 'Record disconnection'" :danger="($fieldConfirm['type'] ?? '') === 'DISCONNECTION'">
        @if ($fieldConfirm !== [])
            <p>Connection <strong>{{ $fieldConfirm['connection'] }}</strong>@if ($fieldConfirm['customer'] !== '') ({{ $fieldConfirm['customer'] }})@endif becomes <strong>{{ $fieldConfirm['type'] === 'RECONNECTION' ? 'active' : 'disconnected' }}</strong> from {{ $fieldConfirm['date'] }}, and this job closes.</p>
        @endif
    </x-ui.confirm>

    <flux:modal name="job-new" class="w-full max-w-lg">
        <form wire:submit="create" class="space-y-4">
            <flux:heading level="2" size="lg">New job</flux:heading>
            <flux:select wire:model="form.type" label="Type" placeholder="Choose">
                @foreach (WorkOrder::TYPES as $value => $label)<flux:select.option :value="$value">{{ $label }}</flux:select.option>@endforeach
            </flux:select>
            <flux:error name="type" />
            <flux:input wire:model="form.title" label="Short title (optional)" placeholder="e.g. Burst pipe outside plot 12" />
            @if ($formCustomer)
                <div class="flex items-center justify-between rounded-lg border bg-surface-subtle px-3 py-2 text-sm">
                    <span><strong>{{ $formCustomer->name }}</strong> · {{ $formCustomer->customer_number }}</span>
                    <flux:button size="sm" variant="ghost" wire:click="chooseCustomer(null)">Change</flux:button>
                </div>
                @if ($formConnections->count() > 1)
                    <flux:select wire:model="form.connection_id" label="Connection">
                        @foreach ($formConnections as $c)<flux:select.option :value="$c->id">{{ $c->connection_number }} {{ $c->zone ? '· '.$c->zone : '' }}</flux:select.option>@endforeach
                    </flux:select>
                @endif
            @else
                <flux:input wire:model.live.debounce.300ms="customerSearch" label="Customer (optional)" icon="magnifying-glass" placeholder="Leave empty for network work" />
                @if ($matches->isNotEmpty())
                    <ul class="divide-y rounded-lg border">
                        @foreach ($matches as $m)<li><button type="button" class="w-full px-3 py-2 text-left text-sm hover:bg-surface-subtle" wire:click="chooseCustomer({{ $m->id }})">{{ $m->name }} · {{ $m->customer_number }}</button></li>@endforeach
                    </ul>
                @endif
                @if ($zones !== [])
                    <flux:select wire:model="form.zone" label="Zone (optional)" placeholder="No zone">
                        @foreach ($zones as $option)<flux:select.option :value="$option">{{ $option }}</flux:select.option>@endforeach
                    </flux:select>
                @endif
            @endif
            <flux:textarea wire:model="form.description" label="Details" rows="3" />
            <div class="grid gap-3 sm:grid-cols-3">
                <flux:select wire:model="form.priority" label="Priority">
                    @foreach (WorkOrder::PRIORITIES as $value => $label)<flux:select.option :value="$value">{{ $label }}</flux:select.option>@endforeach
                </flux:select>
                <flux:input wire:model="form.assignee" label="Who" />
                <flux:input wire:model="form.due_on" type="date" label="Do by" />
            </div>
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">Cancel</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">Raise job</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="jobs-repeating" class="w-full max-w-2xl">
        <div class="space-y-4">
            <flux:heading level="2" size="lg">Repeating jobs</flux:heading>
            <flux:text>Regular maintenance, such as flushing a tank or servicing a pump. Each becomes a job by itself on its due date.</flux:text>
            @php($repeating = \App\Models\RecurringJob::query()->orderByDesc('active')->orderBy('next_due_on')->get())
            @if ($repeating->isNotEmpty())
                <div class="divide-y rounded-lg border text-sm">
                    @foreach ($repeating as $r)
                        <div class="flex items-center justify-between gap-2 px-3 py-2" wire:key="repeat-{{ $r->id }}">
                            <div @class(['opacity-50' => ! $r->active])>
                                <p class="font-medium">{{ $r->title }}</p>
                                <p class="text-xs text-zinc-500">Every {{ $r->every_days }} days{{ $r->zone ? ' · '.$r->zone : '' }}{{ $r->assignee ? ' · '.$r->assignee : '' }} · {{ $r->active ? 'next '.$r->next_due_on->format('j M Y') : 'paused' }}</p>
                            </div>
                            <div class="flex gap-1">
                                <flux:button size="sm" variant="ghost" wire:click="editRepeating({{ $r->id }})">Edit</flux:button>
                                <flux:button size="sm" variant="ghost" wire:click="toggleRepeating({{ $r->id }})">{{ $r->active ? 'Pause' : 'Resume' }}</flux:button>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
            <form wire:submit="saveRepeating" class="space-y-3 rounded-lg border bg-surface-subtle p-3">
                <flux:heading size="sm">{{ $repeat['id'] ? 'Edit repeating job' : 'Add a repeating job' }}</flux:heading>
                <div class="grid gap-3 sm:grid-cols-2">
                    <flux:select wire:model="repeat.type" label="Type">
                        @foreach (\App\Services\RecurringJobService::typeOptions() as $value => $label)<flux:select.option :value="$value">{{ $label }}</flux:select.option>@endforeach
                    </flux:select>
                    <flux:input wire:model="repeat.title" label="What is done" placeholder="e.g. Flush the main tank" />
                    <flux:input wire:model="repeat.every_days" type="number" min="1" max="366" label="Every (days)" />
                    <flux:input wire:model="repeat.next_due_on" type="date" label="Next due" />
                    <flux:select wire:model="repeat.zone" label="Zone (optional)">
                        <flux:select.option value="">Whole network</flux:select.option>
                        @foreach ($zones as $z)<flux:select.option :value="$z">{{ $z }}</flux:select.option>@endforeach
                    </flux:select>
                    <flux:input wire:model="repeat.assignee" label="Who (optional)" />
                </div>
                <flux:textarea wire:model="repeat.description" label="Notes (optional)" rows="2" />
                <div class="flex justify-end gap-2">
                    @if ($repeat['id'])<flux:button variant="ghost" wire:click="editRepeating(null)">New instead</flux:button>@endif
                    <flux:button type="submit" variant="primary">{{ $repeat['id'] ? 'Save' : 'Add' }}</flux:button>
                </div>
            </form>
        </div>
    </flux:modal>
</div>
