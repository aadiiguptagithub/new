<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * What is chosen on a list page: its search, its saved view and its filters. The bar above the table (x-list-toolbar) and
 * the filter drawer (x-list-filters) are drawn from it, so both always offer the same and every link keeps the rest.
 */
final readonly class ListFilters
{
    /**
     * @param  array<string, mixed>  $chosen  the checked input of the page
     * @param  array<string, array{0: string, 1: int|null}>  $views  label and number of lines, by view; '' is the whole list
     * @param  array<string, array{0: string, 1: array<string, array{0: string, 1: array<string, string>|string}>}>  $sections  icon and fields of the drawer by heading; a field has a label and its choices, or 'date' or 'number'
     * @param  array<string, string>  $always  what every address of the page carries
     */
    public function __construct(
        public string $route,
        private array $chosen,
        public array $views,
        public array $sections,
        public string $viewName = 'view',
        public string $searchName = 'search',
        public array $always = [],
    ) {}

    public function value(string $name): string
    {
        return trim((string) ($this->chosen[$name] ?? ''));
    }

    /** The address of the list with some choices changed. It starts on the first page again. @param  array<string, string|null>  $changes */
    public function url(array $changes = []): string
    {
        $query = array_filter(array_replace($this->picked(), $changes), static fn (?string $value): bool => filled($value));
        if (request()->filled('per_page')) {
            $query['per_page'] = (string) request()->query('per_page');
        }

        return route($this->route, $this->always + $query);
    }

    /** @return array{key: string, label: string, count: int|null} */
    public function view(): array
    {
        $key = isset($this->views[$this->value($this->viewName)]) ? $this->value($this->viewName) : '';

        return ['key' => $key, 'label' => $this->views[$key][0], 'count' => $this->views[$key][1]];
    }

    /** @return list<array{label: string, value: string, url: string}> the filters in use, each with the address without it */
    public function chips(): array
    {
        $chips = [];
        foreach ($this->fields() as $name => [$label, $choices]) {
            $value = $this->value($name);
            if ($value !== '') {
                $chips[] = ['label' => $label, 'value' => is_array($choices) ? ($choices[$value] ?? $value) : ($choices === 'date' ? CarbonImmutable::parse($value)->format('d M Y') : $value), 'url' => $this->url([$name => null])];
            }
        }

        return $chips;
    }

    /** The address with the view and the search, but without a filter. */
    public function plain(): string
    {
        return $this->url(array_fill_keys(array_keys($this->fields()), null));
    }

    /** What a form of the page sends along, apart from the named field. @return array<string, string> */
    public function hidden(string $except): array
    {
        return $this->always + array_diff_key($this->picked(), [$except => 1]);
    }

    /** Whether anything narrows the list. */
    public function active(): bool
    {
        return $this->picked() !== [];
    }

    /**
     * Keeps the days "from" … "to", whichever way round they were picked. The column holds UTC.
     *
     * @template TRows of Builder
     *
     * @param  TRows  $rows
     * @param  array<string, mixed>  $filters
     * @return TRows
     */
    public static function between(Builder $rows, string $column, array $filters): Builder
    {
        [$from, $to] = [$filters['from'] ?? null, $filters['to'] ?? null];
        if ($from !== null && $to !== null && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        return $rows->when($from, fn (Builder $some, string $day) => $some->where($column, '>=', DisplayTime::dayStartUtc($day)))
            ->when($to, fn (Builder $some, string $day) => $some->where($column, '<', DisplayTime::dayEndUtc($day)));
    }

    /** @return array<string, array{0: string, 1: array<string, string>|string}> */
    private function fields(): array
    {
        return array_merge(...array_map(static fn (array $section): array => $section[1], array_values($this->sections)));
    }

    /** @return array<string, string> */
    private function picked(): array
    {
        $names = [$this->searchName, $this->viewName, ...array_keys($this->fields())];

        return array_filter(array_combine($names, array_map($this->value(...), $names)), static fn (string $value): bool => $value !== '');
    }
}
