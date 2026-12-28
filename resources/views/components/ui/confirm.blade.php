{{--
    Confirmation step for consequential actions. Open it with Flux::modal($name)->show() from the
    component (after validation) or $flux.modal(name).show() in the browser. The slot restates
    exactly what will happen; the confirm button calls the existing Livewire action.
--}}
@props(['name', 'title', 'action', 'confirmLabel' => 'Confirm', 'danger' => false])

{{-- While it saves, neither Escape nor "Go back" closes it: a refusal would go unseen. --}}
<flux:modal :name="$name" class="w-full max-w-lg" x-on:cancel="$el.querySelector('[data-confirm-action]')?.disabled && $event.preventDefault()">
    <div class="space-y-5">
        <flux:heading level="2" size="lg">{{ $title }}</flux:heading>
        <div class="space-y-3 text-sm text-zinc-700">{{ $slot }}</div>
        @if ($errors->any())
            {{-- A rule the service rejected at save time; without this it would sit hidden behind the dialog. --}}
            <div role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">
                @foreach ($errors->all() as $message)<p>{{ $message }}</p>@endforeach
            </div>
        @endif
        <div class="flex justify-end gap-2">
            <flux:modal.close>
                <flux:button variant="ghost" wire:loading.attr="disabled" wire:target="{{ $action }}">Go back</flux:button>
            </flux:modal.close>
            <flux:button data-confirm-action :variant="$danger ? 'danger' : 'primary'" wire:click="{{ $action }}" wire:loading.attr="disabled" wire:target="{{ $action }}">
                {{ $confirmLabel }}
            </flux:button>
        </div>
    </div>
</flux:modal>
