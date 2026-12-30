<?php

namespace App\Domain\Boq;

use App\Domain\Crm\LeadDirectory;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Tenancy\WorkspaceRoles;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The BOQ desk: every lead handed over for a BOQ, who builds it, and how far it has come.
 * Whoever runs the desk (BOQ Lead, Manager, Owner) gives each lead to a BOQ Maker; the Maker then
 * works on that lead until it is given to someone else.
 */
final class BoqDesk
{
    /** The stages a lead passes on the desk, with the badge tone of each. */
    public const STAGES = [
        'requested' => ['label' => 'Waiting for a BOQ Maker', 'tone' => 'warning'],
        'assigned' => ['label' => 'Assigned', 'tone' => 'neutral'],
        'building' => ['label' => 'Being built', 'tone' => 'neutral'],
        'review' => ['label' => 'In review', 'tone' => 'warning'],
        'returned' => ['label' => 'Sent back to the Maker', 'tone' => 'danger'],
        'approved' => ['label' => 'Approved, ready to send', 'tone' => 'success'],
        'sent' => ['label' => 'Quotation sent', 'tone' => 'success'],
        'rejected' => ['label' => 'Rejected by the client', 'tone' => 'danger'],
        'final' => ['label' => 'Final', 'tone' => 'success'],
        'project' => ['label' => 'Project created', 'tone' => 'success'],
    ];

    /** The parts of the desk somebody has to act on, as the BOQ Builder list filters them. */
    public const QUEUES = [
        'waiting' => 'Waiting for a BOQ Maker',
        'building' => 'To build',
        'review' => 'In review',
        'returned' => 'Sent back',
        'approved' => 'Ready to send',
        'final' => 'Final, no project yet',
    ];

    /** The saved views of the BOQ Builder list: the queues, and where a lead is out of the hands of the desk. */
    public const VIEWS = self::QUEUES + ['sent' => 'With the client', 'rejected' => 'Rejected by the client', 'project' => 'Project created'];

    public function __construct(private TenantContext $context, private LeadDirectory $leads) {}

    /** Whether this member runs the BOQ desk: gives leads to Makers, sees every BOQ, approves quotations. */
    public static function runs(?object $membership): bool
    {
        return $membership !== null && Permission::LeadBoq->allowedForMembership($membership);
    }

    /** Whether somebody other than the Owner runs the BOQ desk in this studio: a BOQ Lead, a Manager, or a role set up for it. */
    public static function staffed(int $tenantId): bool
    {
        return DB::table('memberships as member')->join('users as account', 'account.id', '=', 'member.user_id')
            ->leftJoin('workspace_roles as role', fn (JoinClause $join) => $join->on('role.id', '=', 'member.custom_role_id')->on('role.tenant_id', '=', 'member.tenant_id'))
            ->where('member.tenant_id', $tenantId)->where('member.role', '<>', 'owner')
            ->where('member.status', 'active')->where('account.status', 'active')
            ->get(['member.role', 'member.custom_role_id', 'role.permissions as custom_role_permissions'])
            ->contains(fn (object $other): bool => Permission::LeadBoq->allowedForMembership($other));
    }

    /** Active members who can build a BOQ, for the "give to" list. */
    public function makers(): Collection
    {
        return $this->makerQuery()->orderBy('account.name')->limit(200)
            ->get(['member.id', 'member.public_id', 'member.role', 'account.name', 'member_boq_role.name as custom_role_name'])
            ->each(function (object $maker): void {
                $maker->role_label = $maker->custom_role_name ?: (WorkspaceRoles::BUILTIN_ROLES[$maker->role]['name'] ?? ucfirst((string) $maker->role));
            });
    }

    /**
     * Gives the lead's BOQ to a maker, or takes it back when no maker is named. The lead must be in the
     * BOQ Builder list. Returns the maker's name, or null when the lead now waits for a maker.
     */
    public function assign(string $leadId, ?string $makerRef, int $actorId): ?string
    {
        return DB::transaction(function () use ($leadId, $makerRef, $actorId): ?string {
            app(BoqAccess::class)->lock();
            $lead = $this->leads->find($leadId, lock: true);
            if ($lead->archived_at !== null) {
                throw ValidationException::withMessages(['maker' => 'Restore this archived lead before giving its BOQ to someone.']);
            }
            if ($lead->boq_transferred_at === null) {
                throw ValidationException::withMessages(['maker' => 'This lead is not in the BOQ Builder list. BOQ has to be turned on for it first.']);
            }
            $maker = $makerRef === null ? null : $this->makerQuery()->where('member.public_id', $makerRef)->first(['member.id', 'member.public_id', 'account.name']);
            if ($makerRef !== null && $maker === null) {
                throw ValidationException::withMessages(['maker' => 'Choose an active team member who can build BOQs.']);
            }
            $current = $this->makerOf((int) $lead->id);
            if (($current->maker_id ?? null) === ($maker->id ?? null)) {
                return $maker->name ?? null;
            }
            DB::table('lead_boq_assignments')->updateOrInsert(
                ['tenant_id' => $this->context->id(), 'lead_id' => $lead->id],
                ['maker_id' => $maker?->id, 'assigned_by' => $actorId, 'assigned_at' => now(), 'updated_at' => now()]
                    + ($current === null ? ['created_at' => now()] : []),
            );
            $was = $current->maker_name ?? null;
            $this->leads->activity($lead, $actorId, 'lead.boq_assigned', match (true) {
                $maker === null => 'BOQ taken back from '.($was ?? 'the BOQ Maker').'.',
                $was !== null => 'BOQ moved from '.$was.' to '.$maker->name.'.',
                default => 'BOQ given to '.$maker->name.'.',
            }, ['maker' => $maker?->public_id, 'maker_name' => $maker?->name, 'previous_maker_name' => $was]);

            return $maker->name ?? null;
        }, 3);
    }

    /** Who builds this lead's BOQ: maker_id, maker_name, maker_active, assigned_at, assigned_by_name. Null when never assigned. */
    public function makerOf(int $leadId): ?object
    {
        return DB::table('lead_boq_assignments as given')
            ->leftJoin('memberships as member', fn (JoinClause $join) => $join->on('member.id', '=', 'given.maker_id')->on('member.tenant_id', '=', 'given.tenant_id'))
            ->leftJoin('users as account', 'account.id', '=', 'member.user_id')
            ->leftJoin('users as giver', 'giver.id', '=', 'given.assigned_by')
            ->where('given.tenant_id', $this->context->id())->where('given.lead_id', $leadId)
            ->first(['given.maker_id', 'member.public_id as maker_ref', 'account.name as maker_name', 'given.assigned_at', 'giver.name as assigned_by_name',
                DB::raw("(member.status = 'active' AND account.status = 'active') as maker_active")]);
    }

    /**
     * Adds what the desk list shows to a query on leads: the request behind the hand-over, the maker,
     * and the facts the stage is read from.
     */
    public function describe(Builder $leads): Builder
    {
        $tenantId = $this->context->id();
        $request = DB::table('lead_boq_requests as request')->whereColumn('request.lead_id', 'leads.id')
            ->where('request.tenant_id', $tenantId)->where('request.state', 'open')->orderByDesc('request.id')->limit(1);
        $quote = BoqQuotations::currentFirst(DB::table('boq_quotations as quote')->whereColumn('quote.lead_id', 'leads.id')
            ->where('quote.tenant_id', $tenantId)->where('quote.status', '<>', 'superseded'), 'quote')->limit(1);

        return $leads
            ->leftJoin('lead_boq_assignments as given', fn (JoinClause $join) => $join->on('given.lead_id', '=', 'leads.id')->on('given.tenant_id', '=', 'leads.tenant_id'))
            ->leftJoin('memberships as maker', fn (JoinClause $join) => $join->on('maker.id', '=', 'given.maker_id')->on('maker.tenant_id', '=', 'given.tenant_id'))
            ->leftJoin('users as maker_account', 'maker_account.id', '=', 'maker.user_id')
            ->addSelect(['given.maker_id', 'maker.public_id as maker_ref', 'maker_account.name as maker_name', 'given.assigned_at',
                DB::raw("(maker.status = 'active' AND maker_account.status = 'active') as maker_active")])
            ->selectSub((clone $request)->select('request.created_at'), 'requested_at')
            ->selectSub((clone $request)->select('request.confirmed_via'), 'confirmed_via')
            ->selectSub((clone $request)->join('users as sender', 'sender.id', '=', 'request.requested_by')->select('sender.name'), 'requested_by_name')
            ->selectSub((clone $quote)->select('quote.status'), 'quote_status')
            ->selectSub((clone $quote)->select('quote.review_state'), 'quote_review_state')
            ->selectSub((clone $quote)->select('quote.number'), 'quote_number')
            ->selectSub(DB::table('boq_quotations as final')->whereColumn('final.lead_id', 'leads.id')->where('final.tenant_id', $tenantId)
                ->where('final.is_final', true)->selectRaw('COUNT(*)'), 'final_count')
            ->selectSub(DB::table('lead_conversions as made')->whereColumn('made.lead_id', 'leads.id')->where('made.tenant_id', $tenantId)
                ->selectRaw('COUNT(*)'), 'project_count');
    }

    /** The leads of a board() that stand in one of the VIEWS. */
    public static function queue(Collection $board, string $queue): Collection
    {
        return match ($queue) {
            'waiting' => $board->whereNull('maker_id'),
            'building' => $board->whereIn('stage', ['assigned', 'building']),
            default => $board->where('stage', $queue),
        };
    }

    /**
     * How many leads stand in each of the views, of all the leads a board() was made from.
     *
     * @return array<string, int>
     */
    public static function tally(Collection $board, int $all): array
    {
        return array_map(static fn (string $view): int => $view === 'project' ? $all - $board->count() + self::queue($board, $view)->count() : self::queue($board, $view)->count(),
            array_combine(array_keys(self::VIEWS), array_keys(self::VIEWS)));
    }

    /** Keeps the leads of one view. A lead with a project is on no board. */
    public static function inView(Builder $leads, Collection $board, string $view): Builder
    {
        return $view === 'project' ? $leads->whereNotIn('leads.id', $board->where('stage', '<>', 'project')->pluck('lead_id'))
            : $leads->whereIn('leads.id', self::queue($board, $view)->pluck('lead_id'));
    }

    /** How many BOQs a lead has, as a sub-query on leads: the number stage() needs as "boq_count". */
    public function boqCount(): Builder
    {
        return DB::table('boq_templates as made')->whereColumn('made.lead_id', 'leads.id')
            ->where('made.tenant_id', $this->context->id())->where('made.kind', 'scope')->selectRaw('COUNT(*)');
    }

    /**
     * How far each lead of a query on leads has come: lead_id, maker_id, maker_ref, maker and stage.
     * Leads that became a project are finished and left out.
     */
    public function board(Builder $leads): Collection
    {
        return $this->describe($leads->select(['leads.id'])
            ->whereNotExists(fn (Builder $project) => $project->from('projects as done')->whereColumn('done.lead_id', 'leads.id')->whereColumn('done.tenant_id', 'leads.tenant_id')))
            ->selectSub($this->boqCount(), 'boq_count')->get()
            ->map(fn (object $row): object => (object) ['lead_id' => (int) $row->id, 'maker_id' => $row->maker_id === null ? null : (int) $row->maker_id,
                'maker_ref' => $row->maker_ref, 'maker' => $row->maker_name, 'stage' => self::stage($row)['key']]);
    }

    /**
     * Where a lead stands on the desk, read from a row of describe() that also carries boq_count.
     *
     * @return array{key: string, label: string, tone: string}
     */
    public static function stage(object $row): array
    {
        $key = match (true) {
            (int) ($row->project_count ?? 0) > 0 => 'project',
            (int) ($row->final_count ?? 0) > 0 => 'final',
            in_array($row->quote_status ?? null, ['sent', 'send_queued'], true) => 'sent',
            ($row->quote_status ?? null) === 'rejected' => 'rejected',
            ($row->quote_status ?? null) === 'draft' && ($row->quote_review_state ?? null) === 'pending' => 'review',
            ($row->quote_status ?? null) === 'draft' && ($row->quote_review_state ?? null) === 'returned' => 'returned',
            ($row->quote_status ?? null) === 'draft' && ($row->quote_review_state ?? null) === 'approved' => 'approved',
            (int) ($row->boq_count ?? 0) > 0 => 'building',
            ($row->maker_id ?? null) !== null => 'assigned',
            default => 'requested',
        };

        return ['key' => $key] + self::STAGES[$key];
    }

    /** Active members whose role lets them build BOQs. */
    private function makerQuery(): Builder
    {
        $builtin = array_values(array_filter(
            array_keys(WorkspaceRoles::BUILTIN_ROLES),
            static fn (string $role): bool => Permission::EditBoq->allowed(Panel::Workspace, $role),
        ));

        return DB::table('memberships as member')
            ->join('users as account', 'account.id', '=', 'member.user_id')
            ->leftJoin('workspace_roles as member_boq_role', fn (JoinClause $join) => $join
                ->on('member_boq_role.id', '=', 'member.custom_role_id')->on('member_boq_role.tenant_id', '=', 'member.tenant_id'))
            ->where('member.tenant_id', $this->context->id())->where('member.status', 'active')->where('account.status', 'active')
            ->where(fn (Builder $allowed) => $allowed
                ->where('member.role', 'owner')
                ->orWhere(fn (Builder $role) => $role->whereNull('member.custom_role_id')->whereIn('member.role', $builtin))
                ->orWhere(fn (Builder $custom) => $custom->whereNotNull('member.custom_role_id')
                    ->whereJsonContains('member_boq_role.permissions', Permission::EditBoq->value)));
    }
}
