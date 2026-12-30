<?php

namespace App\Domain\Dashboard;

use Illuminate\Support\Collection;

/** One opened dashboard: who looks at it, which view, over which period and narrowed to whom. */
final readonly class DashboardPage
{
    /**
     * @param  array<string, string>  $views  the views the member can switch between
     * @param  string|null  $view  null when the member's role has no work the dashboard shows
     * @param  Collection  $members  the team, when the view compares it
     * @param  Collection  $choices  the co-workers the view can be narrowed to
     * @param  object|null  $picked  the one it is narrowed to now
     */
    private function __construct(
        public DashboardAccess $access,
        public DashboardPeriod $period,
        public array $views,
        public ?string $view,
        public Collection $members,
        public Collection $choices,
        public ?object $picked,
        public ?DashboardScope $scope,
    ) {}

    /** @param  array{view?: string|null, period?: string|null, member?: string|null}  $wanted */
    public static function open(DashboardAccess $access, DashboardTeam $team, array $wanted): self
    {
        $period = DashboardPeriod::of($wanted['period'] ?? null);
        $views = $access->views();
        // A bookmark of a view the role no longer has opens the member's own first view.
        $view = array_key_exists($wanted['view'] ?? '', $views) ? $wanted['view'] : array_key_first($views);
        $members = $view !== null && $access->seesTeam($view) ? $team->members() : collect();
        $choices = $view === null ? $members : self::choices($access, $view, $members);
        $picked = $choices->firstWhere('public_id', $wanted['member'] ?? null);

        return new self($access, $period, $views, $view, $members, $choices, $picked, $view === null ? null : $access->scope($view, $period, $picked));
    }

    /**
     * What every link of the page carries along, so that the next page shows the same choice.
     *
     * @return array<string, string>
     */
    public function query(): array
    {
        return array_filter([
            'view' => $this->view,
            'period' => $this->period->key === DashboardPeriod::DEFAULT ? null : $this->period->key,
            'member' => $this->picked?->public_id,
        ]);
    }

    /** Only co-workers with work this member may see in the view. */
    private static function choices(DashboardAccess $access, string $view, Collection $members): Collection
    {
        return $members->filter(fn (object $member): bool => match ($view) {
            'calling' => in_array($member->kind, ['calling', 'both'], true),
            'site' => ($access->seesAllVisits() && in_array($member->kind, ['survey', 'both'], true)) || ($access->desk && $member->boqs),
            default => true,
        })->values();
    }
}
