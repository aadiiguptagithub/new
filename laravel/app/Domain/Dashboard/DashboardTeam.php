<?php

namespace App\Domain\Dashboard;

use App\Domain\Crm\LeadSource;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\WorkspaceRoles;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The tables that compare people and lead sources over the period. */
final class DashboardTeam
{
    /** What a member's role lets them do, as the leaderboard filter names it. */
    public const KINDS = ['calling' => 'Calling Only', 'survey' => 'Survey Only', 'both' => 'Both', 'boq' => 'BOQ Only'];

    /** Sources a studio advertises on: listed even in a period without a lead from them. */
    private const MAIN_SOURCES = ['whatsapp', 'instagram', 'meta', 'organic_website'];

    public function __construct(private DashboardRecords $records) {}

    /** Active co-workers with work the dashboard counts: calls, visits or BOQs. Whoever only reads is left out. */
    public function members(): Collection
    {
        return $this->memberships()->where('member.status', 'active')->where('account.status', 'active')
            ->orderBy('account.name')->orderBy('member.id')->get()
            ->map($this->describe(...))->where('kind', '<>', '')->values();
    }

    /** One co-worker, also one who has left: their work still counts in the tables. */
    public function member(string $publicId): ?object
    {
        $member = $this->memberships()->where('member.public_id', $publicId)->first();

        return $member === null ? null : $this->describe($member);
    }

    /** Each member's own work in the period, the best result first. $members come from members(). */
    public function leaderboard(DashboardScope $scope, Collection $members): Collection
    {
        $everybody = $scope->everybody();
        $period = $scope->period;
        $calls = $period->limit($this->records->calls($everybody), 'act.created_at')->groupBy('act.user_id')->selectRaw('act.user_id, COUNT(*) as made')->pluck('made', 'user_id');
        $visits = $period->limit($this->records->visits($everybody), 'task.starts_at')->whereNotNull('task.assignee_id')->groupBy('task.assignee_id')
            ->selectRaw('task.assignee_id, COUNT(*) as total, SUM('.DashboardRecords::DONE.') as done')->get()->keyBy('assignee_id');
        $boqs = $this->records->shares($period->limit($this->records->boqs($everybody), 'work.created_at'));
        $wins = $this->records->shares($period->limit($this->records->wins($everybody), 'work.created_at'), 'quote.grand_total_minor');

        return $members->map(fn (object $member): object => (object) [
            'member' => $member,
            'calls' => (int) ($calls[$member->user_id] ?? 0),
            'visits' => (int) ($visits[$member->id]->total ?? 0),
            'visits_done' => (int) ($visits[$member->id]->done ?? 0),
            'boqs' => $boqs[$member->id]->pieces ?? 0,
            'approved' => $wins[$member->id]->amount ?? 0,
        ])->sortBy([['approved', 'desc'], ['visits_done', 'desc'], ['calls', 'desc'], ['boqs', 'desc'], ['visits', 'desc']])->values();
    }

    /** Visits of the period by the person sent on them. The visits nobody was sent on yet have no name and come last. */
    public function visitors(DashboardScope $scope): Collection
    {
        return $this->named($scope->period->limit($this->records->visits($scope), 'task.starts_at'), 'task.assignee_id')
            ->leftJoin('lead_conversions as won', fn (JoinClause $join) => $join->on('won.lead_id', '=', 'lead.id')->on('won.tenant_id', '=', 'lead.tenant_id'))
            ->addSelect(DB::raw('COUNT(*) as scheduled'))
            ->selectRaw('SUM('.DashboardRecords::CONFIRMED.') as confirmed, SUM('.DashboardRecords::DONE.') as done, SUM('.DashboardRecords::REPORTED.') as reported')
            ->selectRaw("COALESCE(SUM(task.visit_review_state = 'approved'), 0) as approved, COUNT(DISTINCT won.lead_id) as converted")
            ->get()->map($this->counts(...))
            ->sortBy('name')->sortByDesc('scheduled')->sortBy(fn (object $row): bool => $row->name === null)->values();
    }

    /**
     * What became of the leads received in the period, by source and by the member who holds them.
     * One set of leads for every column, so a share never passes 100%.
     */
    public function enquiries(DashboardScope $scope): Collection
    {
        $has = fn (string $table, string $condition): string => "SUM(EXISTS (SELECT 1 FROM $table WHERE x.tenant_id = lead.tenant_id AND x.lead_id = lead.id$condition))";

        return $this->named($scope->period->limit($this->records->leads($scope), 'lead.created_at'), 'lead.assignee_id')
            ->groupBy('lead.source')->addSelect('lead.source')->selectRaw('COUNT(*) as leads')
            ->selectRaw($has('lead_activity x', " AND x.kind = 'lead.call'").' as called')
            ->selectRaw($has('lead_tasks x', " AND x.kind = 'site_visit' AND x.state <> 'cancelled'").' as booked')
            ->selectRaw($has('lead_tasks x', " AND x.kind = 'site_visit' AND x.state = 'complete'").' as visited')
            ->selectRaw($has('lead_conversions x', '').' as converted')
            ->get()->map($this->counts(...));
    }

    /** The enquiries() added up by lead source, most leads first. */
    public function sources(Collection $enquiries): Collection
    {
        $found = $enquiries->groupBy('source');

        return $found->keys()->merge(self::MAIN_SOURCES)->unique()->map(fn (string $source): object => (object) ([
            'source' => $source,
            'label' => $source === 'organic_website' ? 'Website' : (LeadSource::tryFrom($source)?->label() ?? ucfirst($source)),
        ] + self::sums($found->get($source, collect()))))->sortBy([['leads', 'desc'], ['label', 'asc']])->values();
    }

    /** The enquiries() added up by the member who holds the leads, most leads first. */
    public function callers(Collection $enquiries): Collection
    {
        return $enquiries->whereNotNull('member_id')->groupBy('member_id')
            ->map(fn (Collection $rows): object => (object) (['public_id' => $rows->first()->public_id, 'name' => $rows->first()->name] + self::sums($rows)))
            ->sortBy([['leads', 'desc'], ['name', 'asc']])->values();
    }

    /**
     * Lines of enquiries() in one.
     *
     * @return array{leads: int, called: int, booked: int, visited: int, converted: int}
     */
    public static function sums(Collection $rows): array
    {
        return ['leads' => (int) $rows->sum('leads'), 'called' => (int) $rows->sum('called'), 'booked' => (int) $rows->sum('booked'),
            'visited' => (int) $rows->sum('visited'), 'converted' => (int) $rows->sum('converted')];
    }

    /** A part of the whole as the tables print it: "5.9%", or a dash when there is nothing to divide. */
    public static function percent(int $part, int $whole): string
    {
        return $whole === 0 ? '—' : number_format($part / $whole * 100, 1).'%';
    }

    private function memberships(): Builder
    {
        return DB::table('memberships as member')->join('users as account', 'account.id', '=', 'member.user_id')
            ->leftJoin('workspace_roles as role', fn (JoinClause $join) => $join->on('role.id', '=', 'member.custom_role_id')->on('role.tenant_id', '=', 'member.tenant_id'))
            ->where('member.tenant_id', $this->records->tenantId())
            ->select(['member.id', 'member.public_id', 'member.user_id', 'member.role', 'account.name', 'role.name as custom_role_name', 'role.permissions as custom_role_permissions']);
    }

    /** A row of memberships() as the dashboard speaks of a co-worker. */
    private function describe(object $member): object
    {
        $calls = Permission::EditLeads->allowedForMembership($member);
        $visits = Permission::EditSiteVisits->allowedForMembership($member);
        $boqs = Permission::EditBoq->allowedForMembership($member);

        return (object) [
            'id' => (int) $member->id, 'public_id' => $member->public_id, 'user_id' => (int) $member->user_id, 'name' => $member->name,
            'role' => $member->custom_role_name ?: WorkspaceRoles::label($member->role),
            'kind' => match (true) {
                $calls && $visits => 'both',
                $calls => 'calling',
                $visits => 'survey',
                $boqs => 'boq',
                default => '',
            },
            'boqs' => $boqs,
        ];
    }

    /** Groups rows by a member column and brings in the member's name, also of someone who has left. */
    private function named(Builder $rows, string $column): Builder
    {
        return $rows->leftJoin('memberships as holder', fn (JoinClause $join) => $join->on('holder.id', '=', $column)->on('holder.tenant_id', '=', 'lead.tenant_id'))
            ->leftJoin('users as person', 'person.id', '=', 'holder.user_id')
            ->groupBy($column, 'holder.public_id', 'person.name')->select([$column.' as member_id', 'holder.public_id', 'person.name']);
    }

    /** Sums come back from MySQL as text. */
    private function counts(object $row): object
    {
        foreach ((array) $row as $key => $value) {
            if (! in_array($key, ['public_id', 'name', 'source'], true) && $value !== null) {
                $row->{$key} = (int) $value;
            }
        }

        return $row;
    }
}
