{{--
    Livewire's page links, published (php artisan livewire:publish --pagination) and redrawn in the app's tokens:
    44px buttons, the current page marked, and the disabled arrows as plain text a screen reader can read (the
    original put aria-label on a bare span, which axe flagged, and read out "&laquo;" literally).
--}}
@php
    if (! isset($scrollTo)) {
        $scrollTo = 'body';
    }
    $scrollIntoViewJsSnippet = ($scrollTo !== false)
        ? "(\$el.closest('{$scrollTo}') || document.querySelector('{$scrollTo}')).scrollIntoView()"
        : '';
    $pageName = $paginator->getPageName();
    $button = 'inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg border border-line bg-white px-3 text-sm font-medium text-ink hover:bg-surface-subtle focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent';
    $inert = 'inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg border border-line bg-surface-subtle px-3 text-sm text-zinc-500';
@endphp

<div>
    @if ($paginator->hasPages())
        <nav aria-label="Pages" class="flex flex-wrap items-center justify-between gap-3" x-on:click="if ($event.target.closest('button')) window.baTurnedPage = '{{ $pageName }}'">
            {{-- The button pressed is often gone once the page turns, which sent the keyboard back to the top: it comes here. --}}
            <p class="text-sm text-zinc-600 outline-none" tabindex="-1" wire:key="paginator-{{ $pageName }}-showing-{{ $paginator->currentPage() }}"
                x-init="if (window.baTurnedPage === '{{ $pageName }}') { window.baTurnedPage = null; $nextTick(() => $el.focus({ preventScroll: true })) }">
                Showing <span class="font-medium text-ink">{{ number_format($paginator->firstItem()) }}</span>
                to <span class="font-medium text-ink">{{ number_format($paginator->lastItem()) }}</span>
                of <span class="font-medium text-ink">{{ number_format($paginator->total()) }}</span> results
            </p>

            <div class="flex flex-wrap items-center gap-1">
                @if ($paginator->onFirstPage())
                    <span class="{{ $inert }}"><flux:icon.chevron-left variant="mini" class="size-4" aria-hidden="true" /><span class="sr-only">Previous page (this is the first)</span></span>
                @else
                    <button type="button" wire:click="previousPage('{{ $pageName }}')" x-on:click="{{ $scrollIntoViewJsSnippet }}" wire:loading.attr="disabled" class="{{ $button }}">
                        <flux:icon.chevron-left variant="mini" class="size-4" aria-hidden="true" /><span class="sr-only">Previous page</span>
                    </button>
                @endif

                {{-- Page numbers only from sm up; on a phone the arrows and the count above are enough. --}}
                @foreach ($elements as $element)
                    @if (is_string($element))
                        <span class="hidden px-1 text-sm text-zinc-500 sm:inline" aria-hidden="true">{{ $element }}</span>
                    @endif
                    @if (is_array($element))
                        @foreach ($element as $page => $url)
                            <span wire:key="paginator-{{ $pageName }}-page{{ $page }}" class="hidden sm:inline">
                                @if ($page == $paginator->currentPage())
                                    <span aria-current="page" class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg bg-accent px-3 text-sm font-semibold text-white">{{ $page }}</span>
                                @else
                                    <button type="button" wire:click="gotoPage({{ $page }}, '{{ $pageName }}')" x-on:click="{{ $scrollIntoViewJsSnippet }}" class="{{ $button }}" aria-label="Page {{ $page }}">{{ $page }}</button>
                                @endif
                            </span>
                        @endforeach
                    @endif
                @endforeach

                @if ($paginator->hasMorePages())
                    <button type="button" wire:click="nextPage('{{ $pageName }}')" x-on:click="{{ $scrollIntoViewJsSnippet }}" wire:loading.attr="disabled" class="{{ $button }}">
                        <span class="sr-only">Next page</span><flux:icon.chevron-right variant="mini" class="size-4" aria-hidden="true" />
                    </button>
                @else
                    <span class="{{ $inert }}"><span class="sr-only">Next page (this is the last)</span><flux:icon.chevron-right variant="mini" class="size-4" aria-hidden="true" /></span>
                @endif
            </div>
        </nav>
    @endif
</div>
