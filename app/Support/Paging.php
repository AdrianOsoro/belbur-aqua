<?php

namespace App\Support;

use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\Component;

/**
 * A page number past the end (?page=999, or the last row on the last page deleted) used to show the
 * empty state, "Nobody owes money" or "No messages", although there were results. It now shows the
 * last page that has any.
 */
final class Paging
{
    /**
     * @template TPaginator of LengthAwarePaginator
     *
     * @param  Closure(): TPaginator  $query
     * @return TPaginator
     */
    public static function within(Component $component, Closure $query, string $pageName = 'page'): LengthAwarePaginator
    {
        $page = $query();
        if ($page->isEmpty() && $page->currentPage() > 1 && method_exists($component, 'setPage')) {
            $component->setPage($page->total() > 0 ? $page->lastPage() : 1, $pageName);
            $page = $query();
        }

        return $page;
    }
}
