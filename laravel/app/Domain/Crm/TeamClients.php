<?php

namespace App\Domain\Crm;

use App\Domain\Boq\BoqLeadScope;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The clients a member of the BOQ team or of the site visit team works for right now: the ones they may call and chat with.
 * A BOQ Maker has the leads given to them, a site visitor the leads of their visits until the visit is approved.
 */
final class TeamClients
{
    public function __construct(private TenantContext $context, private BoqLeadScope $boqLeads, private SiteVisitWorkflow $visits) {}

    public function buildsBoqs(object $membership): bool
    {
        return Permission::EditBoq->allowedForMembership($membership);
    }

    public function visitsSites(object $membership): bool
    {
        return $this->visits->canAccessSiteVisits($membership);
    }

    /** The leads of those clients, as a query on "leads". */
    public function of(object $membership): Builder
    {
        $boq = $this->buildsBoqs($membership);
        $visits = $this->visitsSites($membership);
        $leads = DB::table('leads')->where('leads.tenant_id', $this->context->id())->whereNull('leads.archived_at');

        return ! $boq && ! $visits ? $leads->whereRaw('1 = 0') : $leads->where(fn (Builder $work) => $work
            ->when($boq, fn (Builder $any) => $any->orWhere(fn (Builder $given) => $this->ofBoqs($given)))
            ->when($visits, fn (Builder $any) => $any->orWhereExists(fn (Builder $visit) => $this->runningVisits($visit, $membership))));
    }

    /** Keeps the leads whose BOQ this member builds or runs. */
    public function ofBoqs(Builder $leads): Builder
    {
        return $this->boqLeads->limitLeads($leads->whereNotNull('leads.boq_transferred_at'));
    }

    /**
     * Which of these leads belong to a client this member works for.
     *
     * @param  list<int>  $leadIds
     * @return list<int>
     */
    public function among(object $membership, array $leadIds): array
    {
        return $leadIds === [] || (! $this->buildsBoqs($membership) && ! $this->visitsSites($membership)) ? []
            : $this->of($membership)->whereIn('leads.id', $leadIds)->pluck('leads.id')->map(intval(...))->values()->all();
    }

    /** Visits that are planned, under way or not approved yet. Whoever assigns visits has all of them. */
    private function runningVisits(Builder $visit, object $worker): void
    {
        $visit->selectRaw('1')->from('lead_tasks as visit')->whereColumn('visit.tenant_id', 'leads.tenant_id')->whereColumn('visit.lead_id', 'leads.id')
            ->where('visit.kind', 'site_visit')
            ->where(fn (Builder $running) => $running->where('visit.state', 'open')->orWhereIn('visit.visit_review_state', ['pending', 'needs_follow_up']))
            ->unless($this->visits->canAssign($worker), fn (Builder $some) => $some->where(fn (Builder $theirs) => $theirs
                ->where('visit.assignee_id', (int) ($worker->membership_id ?? $worker->id ?? 0))
                ->when($this->visits->canReview($worker), fn (Builder $review) => $review->orWhereNotNull('visit.visit_submitted_at'))));
    }
}
