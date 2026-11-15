<?php

use App\Models\Activity;
use App\Models\Connection;
use App\Models\MeterInstallation;
use App\Models\ServiceFee;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    #[Locked]
    public int $customerId;

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        $connections = Connection::query()->where('customer_id', $this->customerId)->pluck('id');
        $subjects = [
            'Customer' => [$this->customerId],
            'Connection' => $connections->all(),
            'MeterInstallation' => MeterInstallation::query()->whereIn('connection_id', $connections)->pluck('id')->all(),
            'ServiceFee' => ServiceFee::query()->whereIn('connection_id', $connections)->pluck('id')->all(),
        ];
        $entries = Activity::query()->with('actor:id,name')->where(function ($query) use ($subjects) {
            foreach ($subjects as $type => $ids) {
                if ($ids !== []) {
                    $query->orWhere(fn ($q) => $q->where('subject_type', $type)->whereIn('subject_id', array_map('strval', $ids)));
                }
            }
        })->latest('id')->paginate(20, pageName: 'historyPage');

        return ['entries' => $entries];
    }
};
?>

<section class="space-y-3" aria-labelledby="customer-history-heading">
    <flux:heading level="2" id="customer-history-heading" size="lg">Changes to this customer</flux:heading>
    <flux:text>Who changed the customer's details, connections, meters and new-service fees. Bills, payments and corrections have their own history on the other tabs.</flux:text>
    <ul class="divide-y rounded-xl border">
        @forelse ($entries as $entry)
            <li class="space-y-1 p-4 text-sm" wire:key="history-{{ $entry->id }}">
                <div class="text-xs text-zinc-500">{{ $entry->created_at->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }} · {{ $entry->actor?->name ?? 'System' }}</div>
                <div><span class="font-medium">{{ \Illuminate\Support\Str::headline($entry->subject_type) }}</span> {{ $entry->subject_label }} · {{ $entry->description ?? strtolower(\Illuminate\Support\Str::headline($entry->action)) }}</div>
                @if ($entry->changes && $entry->action === 'updated')
                    <ul class="text-xs text-zinc-600">
                        @foreach ($entry->changes as $field => [$before, $after])
                            <li>{{ \Illuminate\Support\Str::headline($field) }}: {{ is_scalar($before) ? $before : json_encode($before) }} → {{ is_scalar($after) ? $after : json_encode($after) }}</li>
                        @endforeach
                    </ul>
                @endif
            </li>
        @empty
            <li class="p-4 text-sm text-zinc-500">No changes recorded yet.</li>
        @endforelse
    </ul>
    {{ $entries->links() }}
</section>
