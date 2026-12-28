{{-- The heading of one of the overview's sections: a soft icon tile, the title (a link when it has a page, over the whole card with 'whole') and a note. --}}
<div class="mb-3 flex items-center gap-2.5">
    <span class="grid size-7 shrink-0 place-items-center rounded-lg {{ $tile }}" aria-hidden="true"><flux:icon :name="$icon" class="size-4" /></span>
    <flux:heading level="2" id="{{ $id }}" class="min-w-0 flex-1 text-base! font-semibold!">@isset($url)<a href="{{ $url }}" wire:navigate @class(['hover:underline', 'after:absolute after:inset-0' => $whole ?? false])>{{ $title }}</a>@else{{ $title }}@endisset</flux:heading>
    @isset($note)<span class="text-xs text-zinc-500">{{ $note }}</span>@endisset
</div>
