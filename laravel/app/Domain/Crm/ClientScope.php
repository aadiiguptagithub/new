<?php

namespace App\Domain\Crm;

use App\Domain\Boq\BoqLeadScope;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Database\Query\Builder as AnyBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Which clients and projects the signed-in member may read.
 *
 * Owner and Manager (who see every lead), the BOQ Lead and a read-only viewer read all of them.
 * A salesperson reads those of their own leads and a BOQ Maker those of the leads given to them:
 * the client comes back to the same people, so they see what was agreed with their client and
 * nothing of anyone else's. Changing a client or a project stays with Owner and Manager.
 */
class ClientScope
{
    public function __construct(private TenantContext $context, private BoqLeadScope $makers) {}

    /** Whether the member can open Clients & Projects at all. */
    public static function canRead(): bool
    {
        return Gate::allows(Permission::ViewAllLeads->value) || Gate::allows(Permission::ViewBoq->value) || Gate::allows(Permission::EditLeads->value);
    }

    /** Whether the member reads only the clients and projects of their own leads. */
    public function limited(): bool
    {
        return $this->ownLeads() !== null;
    }

    /** Keep only the projects of the member's own leads. */
    public function limitProjects(AnyBuilder $projects, string $leadColumn = 'projects.lead_id'): AnyBuilder
    {
        $own = $this->ownLeads();

        return $own === null ? $projects : $projects->whereIn($leadColumn, $own);
    }

    /** Keep only the clients one of the member's own leads belongs to: converted into the client, or a later enquiry of it. */
    public function limitClients(AnyBuilder $clients, string $clientColumn = 'clients.id'): AnyBuilder
    {
        $own = $this->ownLeads();
        if ($own === null) {
            return $clients;
        }
        $tenantId = $this->context->id();

        return $clients->where(fn (AnyBuilder $mine) => $mine
            ->whereIn($clientColumn, DB::table('lead_conversions as won')->where('won.tenant_id', $tenantId)->whereIn('won.lead_id', clone $own)->select('won.client_id'))
            ->orWhereIn($clientColumn, DB::table('leads as again')->where('again.tenant_id', $tenantId)->whereNotNull('again.client_id')->whereIn('again.id', clone $own)->select('again.client_id')));
    }

    /** Whether the member may read the project made from this lead. */
    public function allowsLead(?int $leadId): bool
    {
        $own = $this->ownLeads();

        return $own === null || ($leadId !== null && $own->where('own.id', $leadId)->exists());
    }

    public function allowsClient(?int $clientId): bool
    {
        return ! $this->limited()
            || ($clientId !== null && $this->limitClients(DB::table('clients')->where('clients.tenant_id', $this->context->id()))->where('clients.id', $clientId)->exists());
    }

    /**
     * The ids of the leads that are the member's own, when they may read only those; null when every lead counts.
     * A salesperson's own leads are the ones assigned to them; a BOQ Maker's are the ones given to them.
     */
    private function ownLeads(): ?Builder
    {
        $membership = app()->bound('request') ? request()->attributes->get('membership') : null;
        if ($membership === null) {
            // Work done outside a member's page (a job, a command) is nobody's reading: the pages check the member first.
            return null;
        }
        if (Gate::allows(Permission::ViewAllLeads->value)) {
            return null;
        }
        $makerId = $this->makers->memberId();
        if ($makerId === null && Gate::allows(Permission::ViewBoq->value)) {
            // Whoever reads every BOQ (BOQ Lead, viewer) reads every client and project made from them.
            return null;
        }
        $memberId = (int) ($membership->membership_id ?? 0);
        $handlesLeads = $memberId > 0 && Gate::allows(Permission::EditLeads->value);
        $own = DB::table('leads as own')->where('own.tenant_id', $this->context->id())->select('own.id');
        if (! $handlesLeads && $makerId === null) {
            return $own->whereRaw('1 = 0');
        }

        return $own->where(function (Builder $mine) use ($handlesLeads, $memberId, $makerId): void {
            if ($handlesLeads) {
                $mine->orWhere('own.assignee_id', $memberId);
            }
            if ($makerId !== null) {
                $mine->orWhere(fn (Builder $given) => $this->makers->limit($given, 'own.id'));
            }
        });
    }
}
