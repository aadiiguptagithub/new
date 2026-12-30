<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * A page of a long list without reading the whole list: first only the ids of that page in their order, which
 * an index can answer by itself, then the full rows of those ids. The result is the same as paginate() gives.
 */
final class ListPage
{
    /**
     * @param  string  $key  the id column that names one row of the list, such as "lead.id"
     * @param  int|null  $total  how many rows the list holds, when that is already known
     */
    public static function of(Builder $rows, string $key, int $perPage, ?int $total = null): LengthAwarePaginator
    {
        $page = Paginator::resolveCurrentPage();
        $found = self::light($rows)->select($key)->forPage($page, $perPage)
            // Counted in the same pass, so a search does not read the list twice.
            ->when($total === null, fn (Builder $ids) => $ids->selectRaw('COUNT(*) OVER() AS rows_in_all'))->get();
        $total ??= $found->isNotEmpty() ? (int) $found[0]->rows_in_all : ($page === 1 ? 0 : self::light($rows)->reorder()->count());

        return new LengthAwarePaginator(self::full($rows, $key, $found), $total, $perPage, $page,
            ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'page']);
    }

    /** The first rows of a long list. */
    public static function first(Builder $rows, string $key, int $limit): Collection
    {
        return self::full($rows, $key, self::light($rows)->select($key)->limit($limit)->get());
    }

    /**
     * The same rows without the joins that only fetch names to print: nothing filters or sorts by them, and a left
     * join on an id never changes which rows there are.
     */
    public static function light(Builder $rows): Builder
    {
        $light = (clone $rows)->select([])->selectRaw('1');
        foreach (array_reverse(array_keys($light->joins ?? [])) as $at) {
            $join = $light->joins[$at];
            if ($join->type !== 'left' || ! is_string($join->table) || $join->getBindings() !== []) {
                continue;
            }
            $without = clone $light;
            unset($without->joins[$at]);
            $name = preg_quote(Str::afterLast($join->table, ' as '), '/');
            if (preg_match('/(?<![\w`])(?:`'.$name.'`|'.$name.')\./', $without->toSql()) !== 1) {
                $light = $without;
            }
        }

        return $light;
    }

    private static function full(Builder $rows, string $key, Collection $found): Collection
    {
        return $found->isEmpty() ? collect() : (clone $rows)->limit(null)->whereIntegerInRaw($key, $found->pluck(Str::afterLast($key, '.')))->get();
    }
}
