{{--
    An empty state: what is missing (title) and one line on what to do about it (the slot).
    Put buttons or links in the actions slot. Inside a table, place it in a single <td colspan="…">.
    Plain Tailwind on purpose, so it works in the admin, agent and sign-in layouts alike.
--}}
@props(['title'])

<div data-empty {{ $attributes->class('flex w-full flex-col items-center justify-center gap-2 rounded-xl border border-dashed border-line bg-surface-subtle px-6 py-10 text-center text-sm text-zinc-500') }}>
    <strong class="text-sm font-semibold text-ink">{{ $title }}</strong>
    @if (trim($slot) !== '')
        <span class="max-w-md text-balance">{{ $slot }}</span>
    @endif
    @isset($actions)
        <div class="mt-2 flex flex-wrap justify-center gap-2">{{ $actions }}</div>
    @endisset
</div>
