<?php

namespace App\Domain\Dashboard;

use App\Support\DisplayTime;
use Illuminate\Database\Query\Builder;

/** The three charts, as the points and lengths their SVG is drawn from. */
final class DashboardCharts
{
    /** The kinds of interior work, by the words a project or an enquiry is described with. The first match counts. */
    private const TYPES = [
        'Commercial' => 'commercial|office|studio|retail|hospitality',
        'Modular' => 'kitchen|wardrobe|modular',
        'Renovation' => 'renov|civil|makeover',
    ];

    /** Circumference of the donut ring: 2 × pi × radius 40. */
    private const RING = 251.33;

    public function __construct(private DashboardRecords $records) {}

    /**
     * Enquiries and conversions of the last 12 months, whatever the period is.
     *
     * @return array{points: list<array{short: string, full: string, enquiries: int, conversions: int, x: float, ey: float, cy: float}>, ticks: list<int>, enquiries: string, area: string, conversions: string}
     */
    public function trend(DashboardScope $scope): array
    {
        $first = DisplayTime::now()->startOfMonth()->subMonths(11);
        $perMonth = fn (Builder $rows, string $column): array => $rows->where($column, '>=', $first->utc())
            ->selectRaw("DATE_FORMAT(CONVERT_TZ($column, '+00:00', ?), '%Y-%m') as month, COUNT(*) as total", [DisplayTime::mysqlOffset()])
            ->groupBy('month')->pluck('total', 'month')->all();
        $enquiries = $perMonth($this->records->leads($scope), 'lead.created_at');
        $conversions = $perMonth($this->records->wins($scope), 'work.created_at');

        $top = self::roundUp(max([4, ...array_values($enquiries), ...array_values($conversions)]));
        $y = static fn (int $value): float => round(164 - $value / $top * 148, 1);
        $points = [];
        for ($i = 0; $i < 12; $i++) {
            $month = $first->addMonths($i);
            $received = (int) ($enquiries[$month->format('Y-m')] ?? 0);
            $won = (int) ($conversions[$month->format('Y-m')] ?? 0);
            $points[] = ['short' => $month->format('M'), 'full' => $month->format('M Y'), 'enquiries' => $received, 'conversions' => $won,
                'x' => round(40 + $i * 44, 1), 'ey' => $y($received), 'cy' => $y($won)];
        }
        $line = static fn (string $key): string => 'M '.implode(' L ', array_map(static fn (array $point): string => $point['x'].' '.$point[$key], $points));

        return [
            'points' => $points,
            'ticks' => [$top, intdiv($top * 3, 4), intdiv($top, 2), intdiv($top, 4), 0],
            'enquiries' => $line('ey'),
            'area' => $line('ey').' L '.$points[11]['x'].' 164 L '.$points[0]['x'].' 164 Z',
            'conversions' => $line('cy'),
        ];
    }

    /**
     * Projects by the kind of work. Until there is a project, the enquiries of the period.
     *
     * @return array{total: int, unit: string, segments: list<array{label: string, count: int, percent: int, tone: string, dash: string, offset: float}>}
     */
    public function distribution(DashboardScope $scope): array
    {
        $projects = $this->records->wins($scope)->join('projects as project', 'project.id', '=', 'work.project_id')->where('project.status', 'confirmed');
        $counts = $this->types($projects, "CONCAT_WS(' ', project.project_type, project.property_type, project.name)");
        $unit = 'Projects';
        if ($counts === []) {
            $unit = 'Enquiries';
            $said = "NULLIF(JSON_UNQUOTE(JSON_EXTRACT(lead.intake, '$.%s')), 'null')";
            $counts = $this->types($scope->period->limit($this->records->leads($scope), 'lead.created_at'),
                "CONCAT_WS(' ', COALESCE(".implode(', ', array_map(static fn (string $key): string => sprintf($said, $key), ['service', 'property_type', 'project_type'])).'), lead.name)');
        }

        $total = array_sum($counts);
        $segments = [];
        $start = 0.0;
        foreach (['Residential' => 'first', 'Commercial' => 'second', 'Modular' => 'third', 'Renovation' => 'fourth'] as $label => $tone) {
            $count = $counts[$label] ?? 0;
            $length = $total > 0 ? $count / $total * self::RING : 0;
            // A thin gap keeps neighbouring colours apart. A single kind fills the whole ring.
            $drawn = $count === $total ? $length : max(1, $length - 2);
            $segments[] = ['label' => $label, 'count' => $count, 'percent' => $total > 0 ? (int) round($count / $total * 100) : 0, 'tone' => $tone,
                'dash' => round($drawn, 2).' '.self::RING, 'offset' => round(-$start, 2)];
            $start += $length;
        }

        return ['total' => $total, 'unit' => $total === 1 ? rtrim($unit, 's') : $unit, 'segments' => $segments];
    }

    /**
     * What was quoted in the period: the newest quotation of each BOQ, so a second version does not count twice.
     *
     * @return array{amount: int, note: string, bars: list<array{label: string, amount: int, height: float}>}
     */
    public function performance(DashboardScope $scope): array
    {
        $period = $scope->period;
        $quotes = $this->records->quotations($scope)->where('work.created_at', '>=', $period->previousFrom->utc())->where('work.created_at', '<', $period->until->utc())
            ->orderByDesc('work.id')->get(['work.template_id', 'work.grand_total_minor', 'work.created_at']);
        $parts = array_fill(0, count($period->parts()), 0);
        $before = 0;
        $counted = [];
        foreach ($quotes as $quote) {
            $made = DisplayTime::parse($quote->created_at);
            $current = $made->greaterThanOrEqualTo($period->from);
            $key = ($current ? 'now' : 'before').$quote->template_id;
            if (isset($counted[$key])) {
                continue;
            }
            $counted[$key] = true;
            $current ? $parts[$period->partOf($made)] += (int) $quote->grand_total_minor : $before += (int) $quote->grand_total_minor;
        }
        $amount = array_sum($parts);
        $highest = max(1, ...$parts);

        return [
            'amount' => $amount,
            'note' => self::change($amount, $before, $period),
            // An empty part keeps a short stump, so the eye still counts all of them.
            'bars' => array_map(static fn (string $label, int $part): array => ['label' => $label, 'amount' => $part, 'height' => round(max(5, $part / $highest * 78), 1)],
                $period->parts(), $parts),
        ];
    }

    private static function change(int $amount, int $before, DashboardPeriod $period): string
    {
        if ($before > 0) {
            $percent = (int) round(($amount - $before) / $before * 100);

            return ($percent >= 0 ? '↑ +' : '↓ ').$percent.'% vs '.$period->previousLabel();
        }

        return $amount > 0 ? '↑ Quoted value active this period' : 'Nothing quoted in this period';
    }

    /** @return array<string, int> type => how many rows, only the types that occur */
    private function types(Builder $rows, string $text): array
    {
        $case = 'CASE';
        foreach (self::TYPES as $type => $words) {
            $case .= " WHEN LOWER($text) REGEXP '$words' THEN '$type'";
        }

        return $rows->selectRaw($case." ELSE 'Residential' END as type, COUNT(*) as total")->groupBy('type')->pluck('total', 'type')
            ->map(static fn ($total): int => (int) $total)->all();
    }

    /** The next number that divides into four readable steps: 436 becomes 600, 7 becomes 8. */
    private static function roundUp(int $highest): int
    {
        $unit = max(1, 10 ** (strlen((string) $highest) - 2));
        foreach ([4, 8, 12, 16, 20, 24, 32, 40, 60, 80, 100] as $step) {
            if ($step * $unit >= $highest) {
                return $step * $unit;
            }
        }

        return $highest;
    }
}
