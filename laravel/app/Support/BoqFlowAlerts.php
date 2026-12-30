<?php

namespace App\Support;

use App\Domain\Boq\BoqDesk;
use App\Domain\Crm\BoqRequests;
use App\Domain\Entitlements\PlanPrice;
use App\Domain\Identity\Permission;
use App\Policies\LeadConversionPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Bell events of the road from a BOQ request to the project. Each event goes to the people it concerns:
 *
 *  - the BOQ desk (BOQ Lead, Manager; the Owner while the studio has nobody else for it): a request waits
 *    for a BOQ Maker, a quotation waits for approval;
 *  - the BOQ Maker of the lead: the BOQ was given to them, their quotation was approved or sent back;
 *  - whoever handles the lead: the quotation went to their client;
 *  - desk, Maker and handler: the client opened the quotation, wrote a remark, said no, or said yes;
 *  - members who create projects: a quotation became final;
 *  - handler, desk, Maker and the visit desk (when the lead had a site visit): the project was created.
 *
 * Nobody is told about a step they took themselves, and every line is read from what is saved, so it goes
 * away by itself once it no longer applies (a request that got its Maker is no longer "to assign").
 */
final class BoqFlowAlerts
{
    private const EVENT_DAYS = WorkflowAlerts::EVENT_DAYS;

    /** An event rings only this long after it happened, so an old one never rings late. */
    private const ALERT_MINUTES = 120;

    private const SENT_EVENTS = ['marked_sent', 'link_shared', 'whatsapp_shared', 'email_queued', 'email_sent'];

    /**
     * @param  object  $membership  the signed-in member (membership_id, tenant_id, role, custom role fields)
     * @param  bool  $atVisitDesk  whether the visit desk rings for this member
     * @return list<array<string, mixed>> each with "at" (when it happened) for sorting
     */
    public function for(object $membership, int $userId, bool $atVisitDesk = false): array
    {
        $viewer = self::viewer($membership, $userId);
        $viewer->atVisitDesk = $atVisitDesk;
        // The Owner may do everything, but the daily BOQ desk rings for the Owner only while nobody else runs it.
        $viewer->atDesk = $viewer->runsDesk && (($membership->role ?? null) !== 'owner' || ! BoqDesk::staffed($viewer->tenant));
        if (! $viewer->runsDesk && ! $viewer->builds && ! $viewer->handles && ! $viewer->finalizes && ! $atVisitDesk) {
            return [];
        }

        return [
            ...($viewer->atDesk ? $this->requestsToAssign($viewer) : []),
            ...($viewer->builds ? $this->boqsGiven($viewer) : []),
            ...($viewer->atDesk ? $this->quotationsToApprove($viewer) : []),
            ...($viewer->builds ? $this->reviewsDone($viewer) : []),
            ...($viewer->handles ? $this->quotationsSent($viewer) : []),
            ...$this->opens($viewer),
            ...$this->remarks($viewer),
            ...$this->answers($viewer),
            ...$this->projects($viewer),
        ];
    }

    /**
     * Quotations the client opened, for the members they concern: newest opening first.
     * Null when quotation openings are none of this member's business.
     */
    public static function opensQuery(object $membership): ?Builder
    {
        return self::opensFor(self::viewer($membership, 0));
    }

    private static function opensFor(object $viewer): ?Builder
    {
        if (! $viewer->runsDesk && ! $viewer->builds && ! $viewer->handles) {
            return null;
        }
        $rows = DB::table('boq_quotation_deliveries as delivery')
            ->join('boq_quotations as quote', fn ($join) => $join->on('quote.id', '=', 'delivery.quotation_id')->on('quote.tenant_id', '=', 'delivery.tenant_id'))
            ->join('leads as lead', fn ($join) => $join->on('lead.id', '=', 'quote.lead_id')->on('lead.tenant_id', '=', 'quote.tenant_id'))
            ->leftJoin('lead_boq_assignments as given', fn ($join) => $join->on('given.lead_id', '=', 'lead.id')->on('given.tenant_id', '=', 'lead.tenant_id'))
            ->where('delivery.tenant_id', $viewer->tenant)->where('delivery.open_count', '>', 0)->whereNull('lead.archived_at');

        return self::concerning($rows, $viewer, ['desk', 'maker', 'handler'])->orderByDesc('delivery.last_opened_at')->orderByDesc('delivery.id');
    }

    /** Where this member opens a quotation: the BOQ side when they work there, otherwise from the lead. */
    public static function quotationUrl(object $row, object $membership): string
    {
        return self::href($row, self::viewer($membership, 0));
    }

    private static function viewer(object $membership, int $userId): object
    {
        return (object) [
            'tenant' => (int) $membership->tenant_id,
            'member' => (int) ($membership->membership_id ?? 0),
            'user' => $userId,
            'runsDesk' => Permission::LeadBoq->allowedForMembership($membership),
            'atDesk' => false,
            'builds' => Permission::EditBoq->allowedForMembership($membership),
            'readsBoq' => Permission::ViewBoq->allowedForMembership($membership),
            'handles' => Permission::EditLeads->allowedForMembership($membership),
            'finalizes' => Permission::FinalizeQuotation->allowedForMembership($membership),
            'converts' => LeadConversionPolicy::mayConvert($membership),
            'atVisitDesk' => false,
        ];
    }

    /**
     * Keeps the rows that concern this member in one of the named ways. "desk" is everyone who runs the
     * BOQ desk, "maker" the BOQ Maker of the lead, "handler" whoever handles the lead, "finalizer" the
     * members who create projects.
     *
     * @param  list<string>  $audience
     */
    private static function concerning(Builder $rows, object $viewer, array $audience): Builder
    {
        return $rows->where(function (Builder $mine) use ($viewer, $audience): void {
            $mine->whereRaw('1 = 0');
            if ((in_array('desk', $audience, true) && $viewer->runsDesk) || (in_array('finalizer', $audience, true) && $viewer->finalizes)) {
                $mine->orWhereRaw('1 = 1');
            }
            if (in_array('maker', $audience, true) && $viewer->builds) {
                $mine->orWhere('given.maker_id', $viewer->member);
            }
            if (in_array('handler', $audience, true) && $viewer->handles) {
                $mine->orWhere('lead.assignee_id', $viewer->member);
            }
        });
    }

    private function quotes(object $viewer): Builder
    {
        return DB::table('boq_quotations as quote')
            ->join('leads as lead', fn ($join) => $join->on('lead.id', '=', 'quote.lead_id')->on('lead.tenant_id', '=', 'quote.tenant_id'))
            ->leftJoin('lead_boq_assignments as given', fn ($join) => $join->on('given.lead_id', '=', 'lead.id')->on('given.tenant_id', '=', 'lead.tenant_id'))
            ->where('quote.tenant_id', $viewer->tenant)->whereNull('lead.archived_at');
    }

    /** @return list<string> */
    private function quoteColumns(string ...$more): array
    {
        return ['quote.id', 'quote.public_id', 'quote.number', 'quote.grand_total_minor', 'lead.public_id as lead_id', 'lead.url_reference as lead_url_reference',
            'lead.name as lead_name', 'lead.assignee_id as handler_id', 'given.maker_id', ...$more];
    }

    /** BOQ requests that wait for the desk to name a BOQ Maker. */
    private function requestsToAssign(object $viewer): array
    {
        return DB::table('lead_boq_requests as request')
            ->join('leads as lead', fn ($join) => $join->on('lead.id', '=', 'request.lead_id')->on('lead.tenant_id', '=', 'request.tenant_id'))
            ->leftJoin('lead_boq_assignments as given', fn ($join) => $join->on('given.lead_id', '=', 'lead.id')->on('given.tenant_id', '=', 'lead.tenant_id'))
            ->leftJoin('users as sender', 'sender.id', '=', 'request.requested_by')
            ->where('request.tenant_id', $viewer->tenant)->where('request.state', 'open')
            ->where('request.created_at', '>', $this->since())
            ->where(fn (Builder $others) => $others->whereNull('request.requested_by')->orWhere('request.requested_by', '<>', $viewer->user))
            ->whereNull('lead.archived_at')->whereNull('given.maker_id')
            ->orderByDesc('request.id')->limit(5)
            ->get(['request.public_id', 'request.confirmed_via', 'request.created_at', 'sender.name as sender_name', 'lead.public_id as lead_id', 'lead.url_reference as lead_url_reference', 'lead.name as lead_name'])
            ->map(fn (object $request): array => $this->item('boq-request:'.$request->public_id, $request->created_at, 'layers', 'BOQ request',
                'New BOQ request: '.$request->lead_name,
                'Sent by '.($request->sender_name ?: 'a former team member').' · client confirmed: '.Str::lower(BoqRequests::VIA_LABELS[$request->confirmed_via] ?? (string) $request->confirmed_via).' · give it to a BOQ Maker',
                $this->boqPage($request)))->all();
    }

    /** Leads whose BOQ was given to this member by somebody else. */
    private function boqsGiven(object $viewer): array
    {
        return DB::table('lead_boq_assignments as given')
            ->join('leads as lead', fn ($join) => $join->on('lead.id', '=', 'given.lead_id')->on('lead.tenant_id', '=', 'given.tenant_id'))
            ->leftJoin('users as giver', 'giver.id', '=', 'given.assigned_by')
            ->where('given.tenant_id', $viewer->tenant)->where('given.maker_id', $viewer->member)
            ->where('given.assigned_at', '>', $this->since())
            ->where(fn (Builder $others) => $others->whereNull('given.assigned_by')->orWhere('given.assigned_by', '<>', $viewer->user))
            ->whereNull('lead.archived_at')->whereNotNull('lead.boq_transferred_at')
            ->orderByDesc('given.assigned_at')->limit(5)
            ->get(['given.id', 'given.assigned_at', 'giver.name as giver_name', 'lead.public_id as lead_id', 'lead.url_reference as lead_url_reference', 'lead.name as lead_name'])
            ->map(fn (object $given): array => $this->item('boq-given:'.$given->id.':'.$this->stamp($given->assigned_at), $given->assigned_at, 'layers', 'BOQ assigned',
                'BOQ given to you: '.$given->lead_name,
                ($given->giver_name ? 'By '.$given->giver_name.' · ' : '').'Call the client and start the BOQ',
                $this->boqPage($given)))->all();
    }

    /** Drafts the BOQ Maker sent for review, still matching their BOQ. */
    private function quotationsToApprove(object $viewer): array
    {
        return $this->quotes($viewer)
            ->join('boq_templates as scope', fn ($join) => $join->on('scope.id', '=', 'quote.template_id')->on('scope.tenant_id', '=', 'quote.tenant_id'))
            ->leftJoin('users as asker', 'asker.id', '=', 'quote.review_requested_by')
            ->where('quote.status', 'draft')->where('quote.review_state', 'pending')
            ->where('quote.review_requested_at', '>', $this->since())
            ->where(fn (Builder $others) => $others->whereNull('quote.review_requested_by')->orWhere('quote.review_requested_by', '<>', $viewer->user))
            ->where('scope.status', 'active')->whereColumn('scope.revision', 'quote.source_revision')
            ->orderByDesc('quote.review_requested_at')->limit(5)
            ->get($this->quoteColumns('quote.review_requested_at', 'asker.name as asker_name'))
            ->map(fn (object $quote): array => $this->item('quote-review:'.$quote->public_id.':'.$this->stamp($quote->review_requested_at), $quote->review_requested_at, 'check', 'Quotation to approve',
                'Quotation to approve: '.$quote->lead_name,
                $quote->number.' · '.$this->money($quote).($quote->asker_name ? ' · from '.$quote->asker_name : ''),
                self::href($quote, $viewer)))->all();
    }

    /** The desk's verdict on a draft, for its BOQ Maker and for whoever asked for the review. */
    private function reviewsDone(object $viewer): array
    {
        return $this->quotes($viewer)
            ->leftJoin('users as reviewer', 'reviewer.id', '=', 'quote.reviewed_by')
            ->where('quote.status', 'draft')->whereIn('quote.review_state', ['approved', 'returned'])
            ->where('quote.reviewed_at', '>', $this->since())
            ->where(fn (Builder $others) => $others->whereNull('quote.reviewed_by')->orWhere('quote.reviewed_by', '<>', $viewer->user))
            ->where(fn (Builder $mine) => $mine->where('given.maker_id', $viewer->member)->orWhere('quote.review_requested_by', $viewer->user))
            ->orderByDesc('quote.reviewed_at')->limit(5)
            ->get($this->quoteColumns('quote.review_state', 'quote.review_remark', 'quote.reviewed_at', 'reviewer.name as reviewer_name'))
            ->map(function (object $quote) use ($viewer): array {
                $approved = $quote->review_state === 'approved';
                $by = $quote->reviewer_name ?: 'the BOQ Lead';

                return $this->item('quote-reviewed:'.$quote->public_id.':'.$this->stamp($quote->reviewed_at), $quote->reviewed_at, $approved ? 'check' : 'refresh',
                    $approved ? 'Quotation approved' : 'Quotation sent back',
                    ($approved ? 'Quotation approved: ' : 'Quotation sent back: ').$quote->lead_name,
                    $approved ? $quote->number.' · approved by '.$by.' · send it to the client'
                        : $quote->number.' · '.Str::limit(trim((string) $quote->review_remark) ?: 'Sent back by '.$by, 90),
                    self::href($quote, $viewer));
            })->all();
    }

    /** A quotation that went to the client of a lead this member handles. */
    private function quotationsSent(object $viewer): array
    {
        return $this->quotes($viewer)
            ->where('quote.status', 'sent')->where('quote.sent_at', '>', $this->since())
            ->where('lead.assignee_id', $viewer->member)
            ->whereNotExists(fn (Builder $own) => $own->from('boq_quotation_events as sent')->whereColumn('sent.quotation_id', 'quote.id')
                ->where('sent.tenant_id', $viewer->tenant)->whereIn('sent.kind', self::SENT_EVENTS)->where('sent.user_id', $viewer->user))
            ->orderByDesc('quote.sent_at')->limit(5)
            ->get($this->quoteColumns('quote.sent_at'))
            ->map(fn (object $quote): array => $this->item('quote-sent:'.$quote->public_id, $quote->sent_at, 'file', 'Quotation sent',
                'Quotation sent to your client: '.$quote->lead_name,
                $quote->number.' · '.$this->money($quote).' · call the client and record the answer',
                self::href($quote, $viewer)))->all();
    }

    /** The client looked at a quotation: one line per quotation, at most one ring a day. */
    private function opens(object $viewer): array
    {
        $rows = self::opensFor($viewer);
        if ($rows === null) {
            return [];
        }

        return $rows->where('delivery.last_opened_at', '>', $this->since())->limit(6)
            ->get($this->quoteColumns('delivery.open_count', 'delivery.last_opened_at'))
            // One quotation can have several links: the latest opening speaks for all of them.
            ->unique('id')->take(3)
            ->map(fn (object $open): array => $this->item('quote:'.$open->public_id.':'.DisplayTime::format($open->last_opened_at, 'Ymd'), $open->last_opened_at, 'eye', 'Quotation opened',
                $open->lead_name.' opened quotation '.$open->number,
                (int) $open->open_count === 1 ? 'Opened once' : 'Opened '.(int) $open->open_count.' times',
                self::href($open, $viewer)))->values()->all();
    }

    /** The change the client asked for on the private link. */
    private function remarks(object $viewer): array
    {
        if (! $viewer->runsDesk && ! $viewer->builds && ! $viewer->handles) {
            return [];
        }

        return self::concerning($this->quotes($viewer)
            ->join('boq_quotation_remarks as remark', fn ($join) => $join->on('remark.quotation_id', '=', 'quote.id')->on('remark.tenant_id', '=', 'quote.tenant_id'))
            ->where('remark.created_at', '>', $this->since()), $viewer, ['desk', 'maker', 'handler'])
            ->orderByDesc('remark.id')->limit(5)
            ->get($this->quoteColumns('remark.public_id as remark_id', 'remark.body', 'remark.created_at as remarked_at'))
            ->map(fn (object $remark): array => $this->item('quote-remark:'.$remark->remark_id, $remark->remarked_at, 'message', 'Client remark',
                'Client asked for a change: '.$remark->lead_name,
                $remark->number.' · '.Str::limit(preg_replace('/\s+/u', ' ', (string) $remark->body) ?? '', 90),
                self::href($remark, $viewer)))->all();
    }

    /** The client's yes or no, recorded by somebody else. A final quotation also goes to whoever creates projects, until the project exists. */
    private function answers(object $viewer): array
    {
        if (! $viewer->runsDesk && ! $viewer->builds && ! $viewer->handles && ! $viewer->finalizes) {
            return [];
        }
        $rows = $this->quotes($viewer)->leftJoin('users as decider', 'decider.id', '=', 'quote.decided_by')
            ->where(fn (Builder $others) => $others->whereNull('quote.decided_by')->orWhere('quote.decided_by', '<>', $viewer->user));
        $final = self::concerning((clone $rows)->where('quote.status', 'accepted')->where('quote.is_final', true)->where('quote.finalized_at', '>', $this->since())
            ->whereNotExists(fn (Builder $project) => $project->from('lead_conversions as made')->whereColumn('made.lead_id', 'quote.lead_id')->where('made.tenant_id', $viewer->tenant)),
            $viewer, ['desk', 'maker', 'handler', 'finalizer'])
            ->orderByDesc('quote.finalized_at')->limit(5)
            ->get($this->quoteColumns('quote.finalized_at', 'decider.name as decider_name'))
            ->map(fn (object $quote): array => $this->item('quote-final:'.$quote->public_id, $quote->finalized_at, 'check', 'Quotation final',
                'Quotation final: '.$quote->lead_name,
                $quote->number.' · '.$this->money($quote).($viewer->converts ? ' · create the client & project' : ($quote->decider_name ? ' · marked final by '.$quote->decider_name : '')),
                self::href($quote, $viewer)))->all();
        $rejected = self::concerning((clone $rows)->where('quote.status', 'rejected')->where('quote.updated_at', '>', $this->since()), $viewer, ['desk', 'maker', 'handler'])
            ->orderByDesc('quote.updated_at')->limit(5)
            ->get($this->quoteColumns('quote.updated_at', 'quote.rejection_reason'))
            ->map(fn (object $quote): array => $this->item('quote-rejected:'.$quote->public_id, $quote->updated_at, 'close', 'Quotation rejected',
                'Client said no to the quotation: '.$quote->lead_name,
                $quote->number.' · '.Str::limit(trim((string) $quote->rejection_reason) ?: 'No reason was written', 90),
                self::href($quote, $viewer)))->all();

        return [...$final, ...$rejected];
    }

    /** A lead became a project: for everyone who worked on it, except whoever created it. */
    private function projects(object $viewer): array
    {
        if (! $viewer->runsDesk && ! $viewer->builds && ! $viewer->handles && ! $viewer->atVisitDesk) {
            return [];
        }

        return DB::table('lead_conversions as made')
            ->join('leads as lead', fn ($join) => $join->on('lead.id', '=', 'made.lead_id')->on('lead.tenant_id', '=', 'made.tenant_id'))
            ->join('projects as project', fn ($join) => $join->on('project.id', '=', 'made.project_id')->on('project.tenant_id', '=', 'made.tenant_id'))
            ->join('boq_quotations as quote', fn ($join) => $join->on('quote.id', '=', 'made.quotation_id')->on('quote.tenant_id', '=', 'made.tenant_id'))
            ->leftJoin('lead_boq_assignments as given', fn ($join) => $join->on('given.lead_id', '=', 'lead.id')->on('given.tenant_id', '=', 'lead.tenant_id'))
            ->leftJoin('users as maker', 'maker.id', '=', 'made.created_by')
            ->where('made.tenant_id', $viewer->tenant)->where('made.created_at', '>', $this->since())
            ->where(fn (Builder $others) => $others->whereNull('made.created_by')->orWhere('made.created_by', '<>', $viewer->user))
            ->where(function (Builder $mine) use ($viewer): void {
                $mine->whereRaw('1 = 0');
                if ($viewer->runsDesk) {
                    $mine->orWhereRaw('1 = 1');
                }
                if ($viewer->builds) {
                    $mine->orWhere('given.maker_id', $viewer->member);
                }
                if ($viewer->handles) {
                    $mine->orWhere('lead.assignee_id', $viewer->member);
                }
                if ($viewer->atVisitDesk) {
                    // The visit desk hears about the leads its visitors went to.
                    $mine->orWhereExists(fn (Builder $visit) => $visit->from('lead_tasks as visit')->whereColumn('visit.lead_id', 'lead.id')
                        ->where('visit.tenant_id', $viewer->tenant)->where('visit.kind', 'site_visit')->where('visit.state', '<>', 'cancelled'));
                }
            })
            ->orderByDesc('made.id')->limit(5)
            ->get(['made.public_id', 'made.created_at', 'project.name as project_name', 'quote.number', 'maker.name as maker_name',
                'lead.public_id as lead_id', 'lead.url_reference as lead_url_reference', 'lead.name as lead_name'])
            ->map(fn (object $made): array => $this->item('project:'.$made->public_id, $made->created_at, 'folder', 'New project',
                'Project created: '.$made->project_name,
                'From '.$made->lead_name.' · quotation '.$made->number.($made->maker_name ? ' · by '.$made->maker_name : ''),
                match (true) {
                    $viewer->handles => route('workspace.leads.show', FriendlyUrl::ref($made->lead_url_reference ?? null, (string) $made->lead_id, (string) $made->lead_name)),
                    $viewer->readsBoq => route('workspace.conversions.show', FriendlyUrl::id((string) $made->public_id, (string) $made->lead_name)),
                    default => route('workspace.site-visits.client', FriendlyUrl::ref($made->lead_url_reference ?? null, (string) $made->lead_id, (string) $made->lead_name)),
                }))->all();
    }

    private static function href(object $row, object $viewer): string
    {
        $quote = FriendlyUrl::quote((string) $row->public_id, (string) $row->number);
        // A BOQ Maker opens only the quotations of leads given to them; everyone else with BOQ access opens any.
        $boqSide = $viewer->readsBoq && ($viewer->runsDesk || ! $viewer->builds || (int) ($row->maker_id ?? 0) === $viewer->member);

        return $boqSide ? route('workspace.quotations.show', $quote)
            : route('workspace.leads.quotation', [FriendlyUrl::ref($row->lead_url_reference ?? null, (string) $row->lead_id, (string) $row->lead_name), $quote]);
    }

    private function boqPage(object $row): string
    {
        return route('workspace.boq.lead', FriendlyUrl::ref($row->lead_url_reference ?? null, (string) $row->lead_id, (string) $row->lead_name));
    }

    /** @return array<string, mixed> */
    private function item(string $key, \DateTimeInterface|string|null $at, string $icon, string $tag, string $title, string $meta, string $href): array
    {
        return [
            'key' => $key,
            'alert' => $at !== null && CarbonImmutable::parse($at, 'UTC')->greaterThan(now()->subMinutes(self::ALERT_MINUTES)),
            'icon' => $icon,
            'tag' => $tag,
            'title' => $title,
            'meta' => $meta,
            'time' => DisplayTime::format($at, 'd M, g:i a'),
            'at' => (string) $at,
            'href' => $href,
        ];
    }

    private function money(object $quote): string
    {
        return '₹'.PlanPrice::formatIndian((int) $quote->grand_total_minor);
    }

    private function since(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->subDays(self::EVENT_DAYS);
    }

    private function stamp(\DateTimeInterface|string|null $at): int
    {
        return $at === null ? 0 : CarbonImmutable::parse($at, 'UTC')->getTimestamp();
    }
}
