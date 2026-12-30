<?php

namespace App\Domain\Crm;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * A lead that comes from someone who is already a client: the client it belongs to, which enquiry
 * of theirs it is, their earlier projects with the quotation each was won on, and who built the BOQ
 * last time. Shown on the lead page and on the lead's BOQ page, so nobody treats the client as new.
 */
final class ReturningClients
{
    /** Earlier projects listed; the count tells when there are more. */
    private const PROJECTS_SHOWN = 5;

    public function __construct(private TenantContext $context) {}

    /**
     * Null when the lead is not a new enquiry of an existing client.
     *
     * Keys: client (id, public_id, url_reference, name), enquiry_number, projects (newest first: public_id,
     * url_reference, name, status, created_at, quotation_number), project_count, last_maker (name or null).
     */
    public function forLead(object $lead): ?object
    {
        if (($lead->client_id ?? null) === null) {
            return null;
        }
        $tenantId = $this->context->id();
        $client = DB::table('clients')->where('tenant_id', $tenantId)->where('id', $lead->client_id)->first(['id', 'public_id', 'url_reference', 'name']);
        if ($client === null) {
            return null;
        }
        // The project made from this lead itself, once it is converted, is not an earlier one.
        $earlier = fn () => DB::table('projects as project')->where('project.tenant_id', $tenantId)
            ->where('project.client_id', $client->id)->where('project.lead_id', '<>', $lead->id);

        return (object) [
            'client' => $client,
            'enquiry_number' => 1 + DB::table('leads')->where('tenant_id', $tenantId)->where('id', '<', $lead->id)
                ->where(fn ($theirs) => $theirs->where('client_id', $client->id)
                    ->orWhereIn('id', DB::table('lead_conversions')->where('tenant_id', $tenantId)->where('client_id', $client->id)->select('lead_id')))
                ->count(),
            'projects' => $earlier()
                ->leftJoin('boq_quotations as quote', fn ($join) => $join->on('quote.id', '=', 'project.quotation_id')->on('quote.tenant_id', '=', 'project.tenant_id'))
                ->orderByDesc('project.id')->limit(self::PROJECTS_SHOWN)
                ->get(['project.public_id', 'project.url_reference', 'project.name', 'project.status', 'project.created_at', 'quote.number as quotation_number']),
            'project_count' => $earlier()->count(),
            'last_maker' => $earlier()
                ->join('lead_boq_assignments as given', fn ($join) => $join->on('given.lead_id', '=', 'project.lead_id')->on('given.tenant_id', '=', 'project.tenant_id'))
                ->join('memberships as member', fn ($join) => $join->on('member.id', '=', 'given.maker_id')->on('member.tenant_id', '=', 'given.tenant_id'))
                ->join('users as account', 'account.id', '=', 'member.user_id')
                ->orderByDesc('project.id')->value('account.name'),
        ];
    }
}
