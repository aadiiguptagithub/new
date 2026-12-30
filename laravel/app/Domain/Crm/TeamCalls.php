<?php

namespace App\Domain\Crm;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Calls of the BOQ team and of the site visit team with the clients they work for: picked or not, how it went, a remark.
 *
 * They have their own kinds of lead history, so they never count as a call of Sales, never move the lead to another
 * status and never plan a follow-up. Sales, Manager and Owner keep the full "Log call" of the lead.
 */
final class TeamCalls
{
    public const BOQ = 'lead.boq_call';

    public const VISIT = 'lead.visit_call';

    public const TITLES = [self::BOQ => 'BOQ team call', self::VISIT => 'Site visit call'];

    public const PICKED = [
        self::BOQ => ['Details confirmed', 'Will send details', 'Wants changes', 'Quotation discussed', 'Call back later'],
        self::VISIT => ['Visit time agreed', 'Wants another time', 'Address confirmed', 'Not ready for a visit', 'Call back later'],
    ];

    public const NOT_PICKED = ['No answer', 'Busy', 'Switched off', 'Wrong number'];

    public function __construct(private TenantContext $context, private TeamClients $clients, private LeadDirectory $leads) {}

    /** Whether this member logs calls of their own team at all. */
    public function has(?object $membership): bool
    {
        return $membership !== null && ($this->clients->buildsBoqs($membership) || $this->clients->visitsSites($membership));
    }

    /**
     * The team a member calls for, or null when the client is not theirs. Somebody who works in both teams calls for the
     * site visit from the Site Visit pages and for the BOQ from everywhere else.
     */
    public function kindFor(object $membership, object $lead, string $from): ?string
    {
        if ($this->clients->among($membership, [(int) $lead->id]) === []) {
            return null;
        }
        $boq = $this->clients->buildsBoqs($membership) && $this->clients->ofBoqs(
            DB::table('leads')->where('leads.tenant_id', $this->context->id())->where('leads.id', $lead->id)
        )->exists();

        return $boq && ! ($from === 'visits' && $this->clients->visitsSites($membership)) ? self::BOQ : self::VISIT;
    }

    /** The calls of one team with this client, newest first. */
    public function recent(object $lead, string $kind, int $limit = 10): Collection
    {
        return $this->leads->history($lead)->where('kind', $kind)
            ->leftJoin('users as author', 'author.id', '=', 'lead_activity.user_id')
            ->orderByDesc('lead_activity.id')->limit($limit)
            ->get(['lead_activity.body', 'lead_activity.details', 'lead_activity.created_at', 'author.name as author_name'])
            ->map(function (object $call): object {
                $details = json_decode((string) $call->details, true) ?: [];
                $call->picked = (bool) ($details['picked'] ?? false);
                $call->status = (string) ($details['status'] ?? '');

                return $call;
            });
    }

    public function log(object $lead, int $actor, string $kind, bool $picked, string $status, ?string $remark, string $key): bool
    {
        return $this->leads->note($lead->public_id, $actor, $kind, $remark, ['picked' => $picked, 'status' => $status], $key);
    }
}
