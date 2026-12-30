<?php

namespace App\Support;

use Carbon\CarbonImmutable;

final class AnalyticsDemo
{
    public static function data(array $filters, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $today = CarbonImmutable::today('Asia/Kolkata');
        $stages = collect(['New', 'In progress', 'Qualified', 'Closed'])
            ->mapWithKeys(fn (string $name, int $index) => [str_pad((string) ($index + 1), 26, '0', STR_PAD_LEFT) => $name]);
        $stageKeys = $stages->keys()->all();
        $samples = [
            [1_720_000, 0, 'google_ads', '3BHK Apartment', 'Mumbai', 'Full home interiors', 'Demo Sales North', 185_000_000],
            [1_170_000, 2, 'organic_website', 'Villa', 'Pune', 'Turnkey renovation', 'Demo Sales West', 145_000_000],
            [850_000, 1, 'facebook', 'Premium multi-level residential apartment', 'Bengaluru', 'Modular interiors', 'Demo Sales North', 85_000_000],
            [570_000, 0, 'manual', '2BHK Flat', 'Delhi NCR', 'Full home interiors', 'Demo Design Desk', 60_000_000],
            [350_000, 3, 'instagram', 'Office', 'Hyderabad', 'Commercial fit-out', 'Demo Sales West', 0],
            [200_000, 3, 'whatsapp', 'Villa', 'Mumbai', 'Turnkey renovation', 'Demo Design Desk', 0],
            [110_000, 2, 'referral', 'None', 'Pune', 'Modular interiors', 'Demo Sales West', 20_000_000],
            [29_000, 1, 'meta', '3BHK Apartment', 'Delhi NCR', 'Commercial fit-out', 'Demo Sales North', 4_999_900],
            [999, 2, 'instagram', 'Studio apartment', 'Bengaluru', 'Full home interiors', 'Demo Design Desk', 100],
            [1, 0, 'unknown', 'Micro apartment', 'Hyderabad', 'Modular interiors', 'Demo Sales North', 0],
        ];

        $batches = collect($samples)->map(function (array $sample, int $index) use ($stageKeys, $stages, $today): array {
            [$total, $stageIndex, $source, $property, $city, $service, $user, $pipeline] = $sample;
            $stage = $stageKeys[$stageIndex];
            $won = $stageIndex === 3 ? intdiv($total, 4) : 0;
            $closed = $stageIndex === 3 ? $total - $won : 0;
            $calls = intdiv($total, 3);

            return [
                'total' => $total, 'stage' => $stage, 'label' => $stages[$stage],
                'source' => $source, 'property_type' => $property, 'city' => $city, 'service' => $service, 'user' => $user,
                'date' => $today->subDays($index * 3), 'new_count' => $stageIndex === 0 ? $total : 0,
                'qualified' => $stageIndex === 2 ? $total : 0, 'won' => $won, 'closed' => $closed,
                'pipeline_minor' => $pipeline, 'booked_minor' => $won * 56_789,
                'calls' => $calls, 'connected' => intdiv($calls * 3, 4), 'whatsapp' => intdiv($total, 13),
            ];
        })->filter(fn (array $row) => (! isset($filters['stage']) || $row['stage'] === $filters['stage'])
            && (! isset($filters['source']) || $row['source'] === $filters['source'])
            && (! isset($filters['property']) || $row['property_type'] === $filters['property']));

        $cohort = $batches->filter(fn (array $row) => ($from === null || $row['date'] >= $from)
            && ($to === null || $row['date'] <= $to));
        $sum = fn ($rows): array => collect(['total', 'new_count', 'qualified', 'won', 'closed', 'pipeline_minor', 'booked_minor', 'calls', 'connected', 'whatsapp'])
            ->mapWithKeys(fn (string $key) => [$key => $rows->sum($key)])->all();
        $totals = (object) $sum($cohort);
        $groupCounts = fn (string $field) => $cohort->groupBy($field)
            ->map(fn ($rows, $key) => (object) ['key' => (string) $key, 'label' => (string) $key, 'total' => $rows->sum('total')])
            ->sortByDesc('total')->values();
        $stage = $groupCounts('stage')->each(function (object $row) use ($stages): void {
            $row->label = $stages[$row->key];
        });
        $users = $cohort->groupBy('user')->map(fn ($rows, $name) => (object) (['name' => $name, 'role' => 'sales'] + $sum($rows)))
            ->sortByDesc('total')->values();
        $live = $batches->groupBy('user')->map(function ($rows, $name): object {
            $scheduled = intdiv($rows->sum('total'), 18);
            $snoozed = intdiv($scheduled, 20);
            $open = $scheduled - $snoozed;
            $overdue = intdiv($open, 4);
            $today = intdiv($open, 5);
            $tomorrow = intdiv($open, 6);

            return (object) [
                'name' => $name, 'role' => 'sales', 'overdue' => $overdue, 'today' => $today, 'tomorrow' => $tomorrow,
                'snoozed' => $snoozed, 'upcoming' => $open - $overdue - $today - $tomorrow,
                'total' => $open,
            ];
        })->values();
        $dimension = $filters['dimension'] ?? 'property_type';
        $column = ($filters['columns'] ?? 'stage') === 'source' ? 'source' : 'label';
        $measure = match ($filters['measure'] ?? 'leads') {
            'won' => 'won',
            'closed' => 'closed',
            'value' => 'booked_minor',
            default => 'total',
        };
        $matrix = $cohort->groupBy([$dimension, $column])->flatMap(fn ($groups, $label) => $groups
            ->map(fn ($rows, $key) => (object) ['property' => (string) $label, 'stage' => (string) $key, 'total' => $rows->sum($measure)])
            ->values())->sortByDesc('total')->values();
        $daily = $cohort->groupBy(fn ($row) => match ($filters['grain']) {
            'week' => $row['date']->startOfWeek()->toDateString(),
            'month' => $row['date']->startOfMonth()->toDateString(),
            default => $row['date']->toDateString(),
        })->map(fn ($rows) => [
            'leads' => $rows->sum('total'), 'won' => $rows->sum('won'), 'closed' => $rows->sum('closed'),
            'calls' => $rows->sum('calls'), 'whatsapp' => $rows->sum('whatsapp'),
        ])->sortKeysDesc()->all();
        $unanswered = $totals->calls - $totals->connected;
        $openTasks = $live->sum('total');

        return [
            'totals' => $totals, 'milestones' => (object) [
                'contacted' => $totals->connected, 'visited' => intdiv($totals->connected, 2),
                'proposal' => intdiv($totals->connected, 3), 'untouched' => $totals->total - $totals->calls,
            ],
            'callTotals' => (object) ['total' => $totals->calls, 'connected' => $totals->connected, 'unanswered' => $unanswered],
            'callsByUser' => $users->map(fn (object $row) => (object) ['name' => $row->name, 'total' => $row->calls, 'connected' => $row->connected]),
            'whatsappCount' => $totals->whatsapp,
            'outcomes' => collect([(object) ['label' => 'connected', 'total' => $totals->connected], (object) ['label' => 'unanswered', 'total' => $unanswered]]),
            'priorities' => collect([
                (object) ['label' => 'normal', 'total' => $openTasks - intdiv($openTasks, 3) - intdiv($openTasks, 9)],
                (object) ['label' => 'high', 'total' => intdiv($openTasks, 3)], (object) ['label' => 'low', 'total' => intdiv($openTasks, 9)],
            ]),
            'source' => $groupCounts('source'), 'stage' => $stage, 'property' => $groupCounts('property_type'),
            'users' => $users, 'live' => $live, 'matrix' => $matrix, 'daily' => $daily,
            'fieldBreakdown' => $cohort->groupBy($dimension)->map(fn ($rows, $label) => (object) [
                'label' => (string) $label, 'total' => $rows->sum('total'), 'won' => $rows->sum('won'),
                'closed' => $rows->sum('closed'), 'value' => $rows->sum('booked_minor'),
            ])->sortByDesc('total')->values(),
        ];
    }
}
