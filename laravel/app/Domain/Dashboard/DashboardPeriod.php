<?php

namespace App\Domain\Dashboard;

use App\Support\DisplayTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/** The stretch of time the dashboard counts, in the display timezone. The end is the first moment after it. */
final readonly class DashboardPeriod
{
    public const DEFAULT = 'month';

    public const OPTIONS = [
        'month' => 'This Month',
        'last_month' => 'Last Month',
        'quarter' => 'Last 3 Months',
        'year' => 'This Year',
    ];

    private function __construct(
        public string $key,
        public CarbonImmutable $from,
        public CarbonImmutable $until,
        public CarbonImmutable $previousFrom,
    ) {}

    public static function of(?string $key): self
    {
        $month = DisplayTime::now()->startOfMonth();

        return match ($key) {
            'last_month' => new self('last_month', $month->subMonth(), $month, $month->subMonths(2)),
            'quarter' => new self('quarter', $month->subMonths(2), $month->addMonth(), $month->subMonths(5)),
            'year' => new self('year', $month->startOfYear(), $month->startOfYear()->addYear(), $month->startOfYear()->subYear()),
            default => new self('month', $month, $month->addMonth(), $month->subMonth()),
        };
    }

    public function label(): string
    {
        return self::OPTIONS[$this->key];
    }

    /** The stretch before this one, as a comparison names it. */
    public function previousLabel(): string
    {
        return match ($this->key) {
            'quarter' => 'the 3 months before',
            'year' => 'last year',
            'last_month' => 'the month before',
            default => 'last month',
        };
    }

    /** The last day of the period, for a list filter that includes its end date. */
    public function lastDay(): string
    {
        return $this->until->subDay()->toDateString();
    }

    /** Keep only the rows whose stored (UTC) time falls in the period. */
    public function limit(Builder $rows, string $column): Builder
    {
        return $rows->where($column, '>=', $this->from->utc())->where($column, '<', $this->until->utc());
    }

    /** @return list<string> the parts the period is drawn in: weeks, months or quarters */
    public function parts(): array
    {
        return match ($this->key) {
            'quarter' => [$this->from->format('M'), $this->from->addMonth()->format('M'), $this->from->addMonths(2)->format('M')],
            'year' => ['Q1', 'Q2', 'Q3', 'Q4'],
            default => ['W1', 'W2', 'W3', 'W4', 'W5'],
        };
    }

    /** Which of the parts a moment of the period falls in. */
    public function partOf(CarbonImmutable $moment): int
    {
        return match ($this->key) {
            'quarter' => ($moment->year - $this->from->year) * 12 + $moment->month - $this->from->month,
            'year' => intdiv($moment->month - 1, 3),
            default => intdiv($moment->day - 1, 7),
        };
    }
}
