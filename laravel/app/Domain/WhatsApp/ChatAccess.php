<?php

namespace App\Domain\WhatsApp;

use App\Domain\Crm\TeamClients;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Who uses Chats, and whose chats they reach:
 *
 *  - whoever works with leads: every chat on the numbers shared with them;
 *  - the BOQ team and the site visitors: only the clients they work for right now, on any number of the company. A BOQ Maker
 *    has the leads given to them, a site visitor the leads of their visits until the visit is approved.
 */
final class ChatAccess
{
    public function __construct(private TenantContext $context, private Channels $channels, private TeamClients $clients) {}

    /** Null when this member has nothing to do with chats, such as a read-only viewer. */
    public function viewer(object $membership, int $userId): ?Viewer
    {
        $memberId = (int) ($membership->membership_id ?? $membership->id ?? 0);
        if (Permission::EditLeads->allowedForMembership($membership)) {
            return new Viewer($userId, $memberId, Permission::ViewAllLeads->allowedForMembership($membership));
        }

        return $this->clients->buildsBoqs($membership) || $this->clients->visitsSites($membership)
            ? new Viewer($userId, $memberId, false, $membership) : null;
    }

    /** The numbers this member writes from. */
    public function numbers(Viewer $viewer): Builder
    {
        return $viewer->worker === null ? $this->channels->forMember($viewer->membershipId) : $this->channels->rows();
    }

    /** Keeps only the chats this member reaches. $chats is a query on whatsapp_conversations under the given name. */
    public function limit(Builder $chats, Viewer $viewer, string $table = 'conversation'): Builder
    {
        return $viewer->worker === null
            ? $chats->whereIn($table.'.channel_id', $this->numbers($viewer)->select('channel.id'))
            : $chats->joinSub($this->contacts($viewer->worker), 'client', 'client.id', '=', $table.'.contact_id');
    }

    public function covers(Viewer $viewer, object $lead): bool
    {
        return $viewer->worker === null ? LeadLink::visible($lead->assignee_id, $viewer)
            : $this->clients->of($viewer->worker)->where('leads.id', $lead->id)->exists();
    }

    /**
     * Which leads of a list have a chat this member may open.
     *
     * @param  array<int, int|string|null>  $holders  who handles the lead, by lead id
     * @return list<int>
     */
    public function among(object $membership, array $holders): array
    {
        $viewer = $holders !== [] && WhatsAppModule::enabled() ? $this->viewer($membership, 0) : null;

        return match (true) {
            $viewer === null => [],
            $viewer->worker === null => array_keys(array_filter($holders, static fn (mixed $holder): bool => LeadLink::visible($holder, $viewer))),
            default => $this->clients->among($viewer->worker, array_keys($holders)),
        };
    }

    /** The WhatsApp contacts of those clients: linked to the lead, or writing from its phone or WhatsApp number. */
    private function contacts(object $worker): Builder
    {
        $clients = $this->clients->of($worker);
        $contacts = fn (): Builder => DB::table('whatsapp_contacts as contact')->where('contact.tenant_id', $this->context->id())->select('contact.id');
        $numbers = static fn (string $column, string $sql): Builder => (clone $clients)->whereNotNull($column)->selectRaw(self::number($sql).' as number');

        return $contacts()->whereIn('contact.lead_id', (clone $clients)->select('leads.id'))
            ->union($contacts()->joinSub($numbers('leads.phone_normalized', 'leads.phone_normalized'), 'phone', 'phone.number', '=', 'contact.phone'))
            ->union($contacts()->joinSub($numbers('leads.intake->whatsapp', "JSON_UNQUOTE(JSON_EXTRACT(leads.intake, '$.whatsapp'))"), 'phone', 'phone.number', '=', 'contact.phone'));
    }

    /** A typed number as WhatsApp writes it, the same rule as WhatsAppModule::phone(). */
    private static function number(string $sql): string
    {
        $digits = "REGEXP_REPLACE({$sql}, '[^0-9]', '')";

        return "CASE WHEN {$digits} REGEXP '^(0|91|091|0091)?[0-9]{10}$' THEN CONCAT('91', RIGHT({$digits}, 10)) ELSE {$digits} END";
    }
}
