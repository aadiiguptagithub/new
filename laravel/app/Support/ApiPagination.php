<?php

namespace App\Support;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final class ApiPagination
{
    public static function from(LengthAwarePaginator $page): array
    {
        return ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()];
    }
}
