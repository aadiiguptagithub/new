<?php

namespace App\Domain\Boq;

use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Which leads' BOQs and quotations the signed-in member may open.
 *
 * Whoever runs the BOQ desk (BOQ Lead, Manager, Owner) sees every lead, and so does a read-only viewer.
 * A BOQ Maker builds BOQs without running the desk: they see only the leads given to them, and stop
 * seeing a lead the moment it is given to someone else. The template and rate libraries are shared
 * tools and are not limited here.
 */
class BoqLeadScope
{
    public function __construct(private TenantContext $context) {}

    /** Whether this member is a BOQ Maker: builds BOQs, but only for the leads given to them. */
    public static function appliesTo(?object $membership): bool
    {
        return $membership !== null
            && Permission::EditBoq->allowedForMembership($membership)
            && ! Permission::LeadBoq->allowedForMembership($membership);
    }

    /** Membership id of the signed-in member when they are a BOQ Maker, otherwise null. */
    public function memberId(): ?int
    {
        $membership = app()->bound('request') ? request()->attributes->get('membership') : null;
        if (! self::appliesTo($membership)) {
            return null;
        }
        try {
            $tenantId = $this->context->id();
        } catch (\LogicException) {
            return null;
        }

        return (int) ($membership->tenant_id ?? 0) === $tenantId ? (int) ($membership->membership_id ?? 0) : null;
    }

    public function limited(): bool
    {
        return $this->memberId() !== null;
    }

    /** Whether the signed-in member may do BOQ work on this lead. */
    public function allowsLead(?int $leadId): bool
    {
        $memberId = $this->memberId();

        return $memberId === null || ($leadId !== null && $this->givenLeads($memberId)->where('given.lead_id', $leadId)->exists());
    }

    /** Keep only the rows whose lead was given to the BOQ Maker. */
    public function limit(Builder $query, string $leadColumn): Builder
    {
        $memberId = $this->memberId();

        return $memberId === null ? $query : $query->whereIn($leadColumn, $this->givenLeads($memberId)->select('given.lead_id'));
    }

    public function limitLeads(Builder $leads, string $table = 'leads'): Builder
    {
        return $this->limit($leads, $table.'.id');
    }

    /** BOQ documents: lead BOQs only for the leads given to the BOQ Maker; templates stay open to them. */
    public function limitDocuments(Builder $documents): Builder
    {
        $memberId = $this->memberId();
        if ($memberId === null) {
            return $documents;
        }

        return $documents->where(fn (Builder $visible) => $visible
            ->where('boq_templates.kind', '<>', 'scope')
            ->orWhereIn('boq_templates.lead_id', $this->givenLeads($memberId)->select('given.lead_id')));
    }

    private function givenLeads(int $memberId): Builder
    {
        return DB::table('lead_boq_assignments as given')->where('given.tenant_id', $this->context->id())->where('given.maker_id', $memberId);
    }
}
