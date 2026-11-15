<?php

use App\Models\CustomerNote;
use App\Support\BusinessDate;
use App\Support\Staff;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Staff notes on a customer: what was agreed on a call, where the meter is, who to ask for.
 * Pinned notes stay at the top and on the customer's page header.
 */
new class extends Component
{
    #[Locked]
    public int $customerId;

    public string $body = '';

    public bool $showAll = false;

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function add(): void
    {
        $actor = Staff::admin(Auth::user());
        $validated = $this->validate(['body' => ['required', 'string', 'max:2000']], ['body.required' => 'Write the note first.']);
        CustomerNote::query()->create(['customer_id' => $this->customerId, 'body' => trim($validated['body']), 'created_by' => $actor->id]);
        $this->reset('body');
        $this->dispatch('customer-notes-changed');
    }

    public function togglePin(int $noteId): void
    {
        Staff::admin(Auth::user());
        $note = $this->note($noteId);
        $note->update(['pinned' => ! $note->pinned]);
        $this->dispatch('customer-notes-changed');
    }

    /** The note waiting for the delete confirmation. */
    #[Locked]
    public ?int $deletingNoteId = null;

    public function askDelete(int $noteId): void
    {
        $this->note($noteId);
        $this->deletingNoteId = $noteId;
        Flux::modal('confirm-delete-note-'.$this->customerId)->show();
    }

    public function confirmDelete(): void
    {
        if ($this->deletingNoteId !== null) {
            $this->delete($this->deletingNoteId);
        }
        $this->deletingNoteId = null;
        Flux::modal('confirm-delete-note-'.$this->customerId)->close();
    }

    public function delete(int $noteId): void
    {
        Staff::admin(Auth::user());
        $this->note($noteId)->delete();
        $this->dispatch('customer-notes-changed');
    }

    private function note(int $noteId): CustomerNote
    {
        return CustomerNote::query()->where('customer_id', $this->customerId)->findOrFail($noteId);
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        $notes = CustomerNote::query()->with('author:id,name')->where('customer_id', $this->customerId)
            ->orderByDesc('pinned')->latest('id');

        return [
            'notes' => (clone $notes)->limit($this->showAll ? 200 : 4)->get(),
            'total' => $notes->count(),
            'tz' => BusinessDate::timezone(),
        ];
    }
};
?>

<section class="ba-card space-y-3 p-4" aria-labelledby="customer-notes-heading">
    <div class="flex items-center justify-between">
        <h3 id="customer-notes-heading" class="text-sm font-semibold text-zinc-900">Notes</h3>
        @if ($total > 0)<span class="text-xs text-zinc-500">{{ $total }}</span>@endif
    </div>

    <form wire:submit="add" class="space-y-2">
        <flux:textarea wire:model="body" rows="2" placeholder="Add a note, e.g. agreed to pay half on the 15th" aria-label="New note" />
        @error('body')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
        <div class="flex justify-end"><flux:button type="submit" size="sm" icon="plus">Add note</flux:button></div>
    </form>

    <ul class="space-y-2">
        @forelse ($notes as $note)
            <li wire:key="note-{{ $note->id }}" @class(['group rounded-lg border p-3 text-sm', 'border-amber-200 bg-amber-50' => $note->pinned, 'border-line' => ! $note->pinned])>
                <p class="whitespace-pre-line text-zinc-800">{{ $note->body }}</p>
                <div class="mt-2 flex items-center justify-between gap-2 text-xs text-zinc-500">
                    <span>@if ($note->pinned)<flux:icon name="bookmark" variant="micro" class="inline size-3.5 text-amber-600" /> @endif{{ $note->author?->name ?? 'Staff' }} · {{ $note->created_at->setTimezone($tz)->format('j M Y, H:i') }}</span>
                    <span class="flex gap-3">
                        <button type="button" class="ba-tap font-medium hover:text-zinc-900" wire:click="togglePin({{ $note->id }})">{{ $note->pinned ? 'Unpin' : 'Pin' }}</button>
                        <button type="button" class="ba-tap font-medium text-red-700 hover:text-red-900" wire:click="askDelete({{ $note->id }})">Delete</button>
                    </span>
                </div>
            </li>
        @empty
            <li><x-ui.empty title="No notes yet">Write what was agreed on a call, or where the meter is.</x-ui.empty></li>
        @endforelse
    </ul>
    @if ($total > $notes->count())
        <button type="button" class="ba-tap text-xs font-medium text-accent hover:underline" wire:click="$set('showAll', true)">Show all {{ $total }} notes</button>
    @endif

    @php($deletingNote = $deletingNoteId ? $notes->firstWhere('id', $deletingNoteId) : null)
    <x-ui.confirm :name="'confirm-delete-note-'.$customerId" title="Delete this note?" action="confirmDelete" confirmLabel="Delete note" danger>
        @if ($deletingNote)
            <p class="whitespace-pre-line rounded-lg bg-surface-subtle p-3">{{ \Illuminate\Support\Str::limit($deletingNote->body, 300) }}</p>
        @endif
        <p>The note is removed for everyone and cannot be brought back.</p>
    </x-ui.confirm>
</section>
