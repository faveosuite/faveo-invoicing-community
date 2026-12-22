<?php

namespace App\License\Controllers\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

trait PagesLoadedRows
{
    /**
     * One page of rows that are already loaded (a license or a version has few places), searched and sorted.
     *
     * @template T of Model
     *
     * @param  Collection<int, covariant T>  $rows
     * @param  list<string>  $searchable
     * @param  list<string>  $sortable
     * @return LengthAwarePaginator<int, T>
     */
    private function page(Request $request, Collection $rows, array $searchable, array $sortable): LengthAwarePaginator
    {
        $search = strtolower(trim((string) $request->input('search-query')));
        if ($search !== '') {
            $rows = $rows->filter(fn ($row): bool => str_contains(strtolower(implode(' ', $row->only($searchable))), $search));
        }
        if (in_array($request->input('sort-field'), $sortable, true)) {
            $rows = $rows->sortBy(fn ($row): string => (string) $row->getAttribute($request->input('sort-field')), SORT_NATURAL | SORT_FLAG_CASE, $request->input('sort-order') !== 'asc');
        }
        $perPage = min(100, max(1, (int) $request->input('limit', 10)));
        $page = max(1, (int) $request->input('page', 1));

        /** @var Collection<int, T> $shown */
        $shown = $rows->forPage($page, $perPage)->values();

        return new LengthAwarePaginator($shown, $rows->count(), $perPage, $page);
    }
}
