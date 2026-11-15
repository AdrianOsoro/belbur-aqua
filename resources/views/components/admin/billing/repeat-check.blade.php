{{--
    Shown when the service asks whether a payment or adjustment repeats one made a few minutes ago.
    The checkbox shows the service's message under it; ticking it lets the same entry be saved again.
--}}
@props(['label'])

@error('confirmRepeat')
    <x-ui.notice variant="warning">
        <flux:checkbox wire:model="confirmRepeat" :label="$label" />
    </x-ui.notice>
@enderror
