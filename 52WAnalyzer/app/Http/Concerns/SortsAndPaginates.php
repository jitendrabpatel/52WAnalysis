<?php

namespace App\Http\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Whitelisted ?sort=column&direction=asc|desc and ?per_page= handling so any
 * Eloquent query can feed a data grid without bespoke controller code.
 */
trait SortsAndPaginates
{
    /**
     * @param  Builder<Model>  $query
     * @param  list<string>  $sortableColumns
     * @return LengthAwarePaginator<int, Model>
     */
    protected function sortAndPaginate(
        Builder $query,
        Request $request,
        array $sortableColumns,
        string $defaultSort,
        string $defaultDirection = 'desc',
        int $defaultPerPage = 25,
    ): LengthAwarePaginator {
        $sort = $request->query('sort');
        $sort = is_string($sort) && in_array($sort, $sortableColumns, true) ? $sort : $defaultSort;
        $direction = strtolower((string) $request->query('direction', $defaultDirection)) === 'asc' ? 'asc' : 'desc';
        $perPage = max(5, min(100, (int) $request->query('per_page', $defaultPerPage)));

        return $query->orderBy($sort, $direction)->paginate($perPage)->withQueryString();
    }
}
