<?php

namespace App\Domain\WhatsApp;

/** Who is looking: decides which numbers, chats and lead details are shown. See ChatAccess. */
final readonly class Viewer
{
    /** @param  object|null  $worker  the membership of somebody without the Leads module, who reaches only the clients they work for */
    public function __construct(public int $userId, public int $membershipId, public bool $seesAllLeads, public ?object $worker = null) {}
}
