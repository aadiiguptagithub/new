<?php

namespace App\Domain\Crm;

use App\Domain\Crm\Models\Client;
use App\Domain\Crm\Models\Project;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\DisplayTime;
use App\Support\FriendlyUrl;
use App\Support\ListFilters;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ClientProjects
{
    /** Clients and projects whose lead nobody handles. */
    public const NOBODY = 'none';

    /** The saved views of the Clients list. The Projects list has only the first one. */
    public const VIEWS = ['new' => 'New this month', 'follow_up' => 'Follow-up planned', 'repeat' => 'More than one project'];

    public function __construct(private TenantContext $tenant, private ClientScope $scope) {}

    /** The clients the signed-in member may read. */
    public function clientQuery(): Builder
    {
        $clients = Client::query();
        $this->scope->limitClients($clients);

        return $clients;
    }

    /** The projects the signed-in member may read. */
    public function projectQuery(): Builder
    {
        $projects = Project::query();
        $this->scope->limitProjects($projects);

        return $projects;
    }

    public function clients(array $filter): Builder
    {
        $clients = $this->found($this->clientQuery(), $filter['search'] ?? null, ['clients.name', 'clients.phone', 'clients.email'])
            ->when($filter['city'] ?? null, fn (Builder $rows, string $city) => $rows->where('clients.city', $city))
            ->when($filter['owner'] ?? null, fn (Builder $rows, string $owner) => $rows->whereExists($this->handledBy($this->projectsOfClient(), $owner)->selectRaw('1')));
        match ($filter['view'] ?? null) {
            'new' => $clients->where('clients.created_at', '>=', self::monthStart()),
            'follow_up' => $clients->whereExists($this->followUps()->selectRaw('1')),
            'repeat' => $clients->whereIn('clients.id', $this->allProjects()->groupBy('project.client_id')->havingRaw('COUNT(*) > 1')->select('project.client_id')),
            default => null,
        };

        return ListFilters::between($clients, 'clients.created_at', $filter)->orderBy('clients.name')->orderBy('clients.id');
    }

    public function projects(array $filter): Builder
    {
        $projects = $this->projectQuery()->join('clients as client', function ($join): void {
            $join->on('client.id', '=', 'projects.client_id')->on('client.tenant_id', '=', 'projects.tenant_id');
        });
        $projects = $this->found($projects, $filter['search'] ?? null, ['projects.name', 'client.name', 'client.phone'])
            ->when($filter['client'] ?? null, fn (Builder $rows, string $client) => $rows->where('client.public_id', $client))
            ->when($filter['project_type'] ?? null, fn (Builder $rows, string $type) => $rows->where('projects.project_type', $type))
            ->when($filter['property_type'] ?? null, fn (Builder $rows, string $type) => $rows->where('projects.property_type', $type))
            ->when($filter['city'] ?? null, fn (Builder $rows, string $city) => $rows->where('projects.city', $city))
            ->when($filter['owner'] ?? null, fn (Builder $rows, string $owner) => $rows->whereIn('projects.id', $this->handledBy($this->allProjects(), $owner)->select('project.id')))
            ->when(($filter['view'] ?? null) === 'new', fn (Builder $rows) => $rows->where('projects.created_at', '>=', self::monthStart()));

        return ListFilters::between($projects, 'projects.created_at', $filter)->orderByDesc('projects.id');
    }

    /** The first moment of this month in the studio's time, as the tables hold it. */
    public static function monthStart(): CarbonImmutable
    {
        return DisplayTime::now()->startOfMonth()->utc();
    }

    /** The projects (as "project") of the client of the outer query, with their "lead". */
    public function projectsOfClient(): QueryBuilder
    {
        return $this->allProjects()->whereColumn('project.client_id', 'clients.id');
    }

    /** The open follow-ups (as "task") of the client of the outer query. */
    public function followUps(): QueryBuilder
    {
        return $this->projectsOfClient()->join('lead_tasks as task', fn (JoinClause $join) => $join->on('task.lead_id', '=', 'project.lead_id')->on('task.tenant_id', '=', 'project.tenant_id'))
            ->where('task.kind', 'follow_up')->where('task.state', 'open');
    }

    /**
     * How many clients stand in each of the VIEWS.
     *
     * @return array<string, int>
     */
    public function tally(): array
    {
        return array_map(fn (string $view): int => $this->clients(['view' => $view])->toBase()->getCountForPagination(), array_combine(array_keys(self::VIEWS), array_keys(self::VIEWS)));
    }

    /**
     * The members who handle the leads behind these projects, for a filter.
     *
     * @return array<string, string>
     */
    public function handlers(): array
    {
        return [self::NOBODY => 'Unassigned'] + DB::table('memberships as member')->join('users as account', 'account.id', '=', 'member.user_id')->where('member.tenant_id', $this->tenant->id())
            ->whereIn('member.id', $this->allProjects()->select('lead.assignee_id'))->orderBy('account.name')->limit(200)->pluck('account.name', 'member.public_id')->all();
    }

    /**
     * The values one column holds, for a filter.
     *
     * @return array<string, string>
     */
    public static function valuesOf(Builder $rows, string $column): array
    {
        $values = $rows->toBase()->whereNotNull($column)->where($column, '<>', '')->distinct()->orderBy($column)->limit(200)->pluck($column)->all();

        return array_combine($values, $values);
    }

    /** Every project the member may read, with its lead. */
    private function allProjects(): QueryBuilder
    {
        $projects = DB::table('projects as project')->where('project.tenant_id', $this->tenant->id())
            ->join('leads as lead', fn (JoinClause $join) => $join->on('lead.id', '=', 'project.lead_id')->on('lead.tenant_id', '=', 'project.tenant_id'));
        $this->scope->limitProjects($projects, 'project.lead_id');

        return $projects;
    }

    private function handledBy(QueryBuilder $projects, string $owner): QueryBuilder
    {
        return $owner === self::NOBODY ? $projects->whereNull('lead.assignee_id')
            : $projects->whereIn('lead.assignee_id', DB::table('memberships')->where('tenant_id', $this->tenant->id())->where('public_id', $owner)->select('id'));
    }

    /** @param  list<string>  $columns */
    private function found(Builder $rows, ?string $search, array $columns): Builder
    {
        $term = '%'.addcslashes(trim((string) $search), '%_\\').'%';

        return $term === '%%' ? $rows : $rows->where(function (Builder $matches) use ($columns, $term): void {
            foreach ($columns as $column) {
                $matches->orWhereLike($column, $term);
            }
        });
    }

    public function update(User $actor, string $kind, string $public, array $data): void
    {
        DB::transaction(function () use ($actor, $kind, $public, $data): void {
            DB::table('tenants')->where('id', $this->tenant->id())->where('status', 'active')->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize(Permission::FinalizeQuotation->value);
            $model = $kind === 'clients' ? Client::class : Project::class;
            $record = FriendlyUrl::where($model::query(), $public)->lockForUpdate()->firstOrFail();
            if ((int) $record->getAttribute('revision') !== (int) $data['revision']) {
                throw new PlanConflict('These details changed. Refresh before saving.');
            }
            $fields = array_intersect_key($data, array_flip($kind === 'clients' ? ['name', 'email', 'phone', 'address', 'city'] : ['name', 'address', 'city', 'project_type', 'property_type']));
            $model::query()->whereKey($record->getKey())->update($fields + ['revision' => $data['revision'] + 1]);
            $project = $kind === 'projects' ? $record : Project::query()->where('client_id', $record->getKey())->oldest('id')->first();
            if ($project !== null) {
                $lead = DB::table('leads')->where('tenant_id', $this->tenant->id())->where('id', $project->getAttribute('lead_id'))->firstOrFail();
                app(LeadDirectory::class)->activity($lead, $actor->id, 'project.metadata', details: ['resource' => $public, 'kind' => $kind, 'revision' => $data['revision'] + 1]);
            }
        }, 3);
    }
}
