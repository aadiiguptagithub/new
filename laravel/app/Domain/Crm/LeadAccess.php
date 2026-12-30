<?php

namespace App\Domain\Crm;

use App\Domain\Identity\Permission;

/** Which leads a member may open: all of them, the ones they hold, or none. The pages of any other lead are refused. */
final readonly class LeadAccess
{
    private function __construct(private bool $leads, private bool $team, private int $memberId) {}

    public static function of(object $membership): self
    {
        return new self(
            Permission::EditLeads->allowedForMembership($membership),
            Permission::ViewAllLeads->allowedForMembership($membership),
            (int) ($membership->membership_id ?? $membership->id ?? 0),
        );
    }

    public function opens(?int $holderId): bool
    {
        return $this->leads && ($this->team || $holderId === $this->memberId);
    }
}
