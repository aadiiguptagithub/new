<?php

namespace App\Domain\Crm;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The hand-over of a lead to BOQ work, asked for by whoever handles the lead.
 *
 * A request can be sent once the client has said yes: after an approved site visit, or without a visit
 * on the handler's word that the client confirmed by call or WhatsApp. While a visit is still open or
 * waiting for review the request waits too, so the BOQ is built on a checked report. An open request
 * lists the lead in the BOQ Builder; it can be cancelled, with a reason, until a BOQ has been made.
 */
final class BoqRequests
{
    /** How the client confirmed, when the sender has to say it. */
    public const CONFIRMED_BY = ['call' => 'Call', 'whatsapp' => 'WhatsApp'];

    public const VIA_LABELS = ['site_visit' => 'On site, during the visit', 'call' => 'Call', 'whatsapp' => 'WhatsApp'];

    public const SOURCE_LABELS = ['lead_page' => 'Lead page', 'call' => 'Call log'];

    private const LISTED_NOTICE = 'This lead is already in the BOQ Builder list.';

    /** Once the BOQ team has made a BOQ for the lead, the lead stays with them. */
    public const HAS_BOQ_NOTICE = 'A BOQ has been made for this lead, so BOQ can no longer be turned off.';

    public function __construct(private TenantContext $context, private LeadDirectory $leads) {}

    /** The lead's open request with who sent it, or null when none is open. */
    public function openFor(object $lead): ?object
    {
        return $this->requests($lead)->where('request.state', 'open')->orderByDesc('request.id')->first();
    }

    public function stateOf(object $lead): BoqRequestState
    {
        $open = $this->openFor($lead);
        $visit = $this->latestVisit($lead);
        $answer = SiteVisitWorkflow::boqDecision($visit);

        return new BoqRequestState(
            open: $open,
            lastCancelled: $open !== null ? null : $this->requests($lead)->where('request.state', 'cancelled')->orderByDesc('request.id')->first(),
            listed: $lead->boq_transferred_at !== null,
            blocker: $this->blocker($lead, $visit),
            needsConfirmation: ! (LeadVisitReport::isApproved($visit) && ($answer['answer'] ?? null) === 'yes'),
            hasBoq: $this->hasBoq($lead),
            visitAnswer: $answer,
        );
    }

    /**
     * Sends the request and lists the lead in the BOQ Builder.
     *
     * @param  array{confirmed_via?: string|null, remark?: string|null}  $data
     * @param  string  $source  where it was sent from: lead_page or call
     */
    public function send(string $leadId, int $actor, array $data, string $source): object
    {
        return DB::transaction(function () use ($leadId, $actor, $data, $source): object {
            $lead = $this->leads->find($leadId, lock: true);
            $state = $this->stateOf($lead);
            if ($state->blocker !== null) {
                throw ValidationException::withMessages(['boq_request' => $state->blocker]);
            }
            $via = $data['confirmed_via'] ?? null;
            $remark = trim((string) ($data['remark'] ?? '')) ?: null;
            if ($state->needsConfirmation) {
                if (! is_string($via) || ! isset(self::CONFIRMED_BY[$via])) {
                    throw ValidationException::withMessages(['confirmed_via' => 'Choose how the client confirmed: call or WhatsApp.']);
                }
                if ($remark === null) {
                    throw ValidationException::withMessages(['remark' => 'Write what the client said, so the BOQ team knows what was agreed.']);
                }
            } elseif (! is_string($via) || ! isset(self::CONFIRMED_BY[$via])) {
                $via = 'site_visit';
            }
            $visit = $this->latestVisit($lead);
            $publicId = (string) Str::ulid();
            DB::table('lead_boq_requests')->insert([
                'public_id' => $publicId, 'tenant_id' => $this->context->id(), 'lead_id' => $lead->id,
                'task_id' => LeadVisitReport::isApproved($visit) ? $visit->id : null, 'requested_by' => $actor,
                'confirmed_via' => $via, 'source' => $source, 'remark' => $remark,
                'state' => 'open', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('leads')->where('tenant_id', $this->context->id())->where('id', $lead->id)->update(['boq_transferred_at' => now()]);
            $this->leads->activity($lead, $actor, 'lead.boq_requested', 'BOQ turned on. Client confirmed: '.mb_strtolower(self::VIA_LABELS[$via]).'.', [
                'request' => $publicId, 'confirmed_via' => $via, 'source' => $source,
            ]);

            return $this->requests($lead)->where('request.public_id', $publicId)->firstOrFail();
        }, 3);
    }

    /** Takes the request back and removes the lead from the BOQ Builder list. Not possible once a BOQ exists. */
    public function cancel(string $leadId, int $actor, string $reason): void
    {
        DB::transaction(function () use ($leadId, $actor, $reason): void {
            $lead = $this->leads->find($leadId, lock: true);
            $open = $this->openFor($lead);
            if ($open === null) {
                throw ValidationException::withMessages(['boq_request' => 'BOQ is not on for this lead.']);
            }
            if ($this->hasBoq($lead)) {
                throw ValidationException::withMessages(['boq_request' => self::HAS_BOQ_NOTICE]);
            }
            $this->close($lead, $open, $actor, trim($reason));
            DB::table('leads')->where('tenant_id', $this->context->id())->where('id', $lead->id)->update(['boq_transferred_at' => null]);
        }, 3);
    }

    /**
     * The lead was taken off the BOQ Builder list by its switch, so an open request ends with it.
     * Called while the lead is locked.
     */
    public function closeAfterRemoval(object $lead, int $actor): void
    {
        $open = $this->openFor($lead);
        if ($open !== null) {
            $this->close($lead, $open, $actor, 'Removed from the BOQ Builder list.');
        }
    }

    /** The BOQ of the lead was deleted, so the lead is not work for the BOQ team any more. Called while the lead is locked. */
    public function closeAfterDeletion(object $lead, string $reason): void
    {
        $open = $this->openFor($lead);
        if ($open !== null) {
            $this->close($lead, $open, null, $reason);
        }
        DB::table('leads')->where('tenant_id', $this->context->id())->where('id', $lead->id)->update(['boq_transferred_at' => null]);
    }

    private function close(object $lead, object $request, ?int $actor, string $reason): void
    {
        DB::table('lead_boq_requests')->where('tenant_id', $this->context->id())->where('id', $request->id)->update([
            'state' => 'cancelled', 'cancelled_by' => $actor, 'cancelled_at' => now(),
            'cancel_reason' => mb_substr($reason, 0, 500), 'updated_at' => now(),
        ]);
        $this->leads->activity($lead, $actor, 'lead.boq_cancelled', 'BOQ turned off: '.mb_substr($reason, 0, 500), ['request' => $request->public_id]);
    }

    /** Why a request cannot be sent for this lead right now, or null when it can. */
    private function blocker(object $lead, ?object $visit): ?string
    {
        return match (true) {
            $lead->archived_at !== null => 'Restore this archived lead before turning BOQ on.',
            $lead->boq_transferred_at !== null => self::LISTED_NOTICE,
            DB::table('lead_conversions')->where('tenant_id', $this->context->id())->where('lead_id', $lead->id)->exists() => 'This enquiry is already converted to a client and project.',
            $this->leads->statuses()->where('id', $lead->status_id)->value('stage') === 'closed' => 'Reopen this closed lead before turning BOQ on.',
            $visit === null => null,
            $visit->state === 'open' => 'A site visit is open for this lead. BOQ can be turned on once the visit is submitted and approved.',
            $visit->visit_submitted_at === null => null,
            $visit->visit_review_state === 'needs_follow_up' => 'The reviewer asked for a follow-up visit. BOQ can be turned on once a visit is approved.',
            $visit->visit_review_state !== 'approved' => 'The site visit is waiting for review. BOQ can be turned on once it is approved.',
            default => null,
        };
    }

    /** The lead's newest visit that was not cancelled: the one a request has to wait for. */
    private function latestVisit(object $lead): ?object
    {
        return DB::table('lead_tasks')->where('tenant_id', $this->context->id())->where('lead_id', $lead->id)
            ->where('kind', 'site_visit')->where('state', '<>', 'cancelled')->orderByDesc('id')
            ->first(['id', 'public_id', 'state', 'visit_submitted_at', 'visit_review_state', 'visit_report']);
    }

    private function hasBoq(object $lead): bool
    {
        return DB::table('boq_templates')->where('tenant_id', $this->context->id())->where('lead_id', $lead->id)->where('kind', 'scope')->exists();
    }

    private function requests(object $lead): Builder
    {
        return DB::table('lead_boq_requests as request')
            ->leftJoin('users as sender', 'sender.id', '=', 'request.requested_by')
            ->leftJoin('users as canceller', 'canceller.id', '=', 'request.cancelled_by')
            ->where('request.tenant_id', $this->context->id())->where('request.lead_id', $lead->id)
            ->select(['request.id', 'request.public_id', 'request.task_id', 'request.confirmed_via', 'request.source', 'request.remark',
                'request.state', 'request.created_at', 'request.cancelled_at', 'request.cancel_reason',
                'sender.name as requested_by_name', 'canceller.name as cancelled_by_name']);
    }
}
