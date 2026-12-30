<?php

namespace App\Domain\Crm;

use App\Domain\Identity\Permission;
use App\Support\FriendlyUrl;
use Illuminate\Support\Facades\Gate;

/** Where "Open lead" takes a person: the lead itself, or the lead's page in the BOQ module for whoever only works there. */
final class LeadPage
{
    /** The same rule the lead's own page applies: all leads, or only those assigned to this member. */
    public static function mayOpen(object $lead, ?object $membership): bool
    {
        if (! Gate::allows(Permission::EditLeads->value)) {
            return false;
        }

        $member = (int) ($membership->membership_id ?? 0);

        return Gate::allows(Permission::ViewAllLeads->value)
            || ($member > 0 && (int) ($lead->assignee_id ?? 0) === $member);
    }

    public static function url(object $lead, ?object $membership): string
    {
        return route(
            self::mayOpen($lead, $membership) ? 'workspace.leads.show' : 'workspace.boq.lead',
            $lead->url_reference ?? FriendlyUrl::id($lead->public_id, $lead->name),
        );
    }
}
