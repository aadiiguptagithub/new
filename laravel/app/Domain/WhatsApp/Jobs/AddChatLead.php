<?php

namespace App\Domain\WhatsApp\Jobs;

use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\LeadLink;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Makes the lead of a new chat when that did not work the first time, for example because the database was busy. */
final class AddChatLead implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [60, 300, 1800, 7200];

    public function __construct(public int $tenantId, public int $conversationId)
    {
        $this->onQueue('whatsapp');
    }

    public function handle(TenantContext $context, LeadLink $leads): void
    {
        $context->set($this->tenantId);
        try {
            // Does nothing when somebody has decided about this contact meanwhile.
            $leads->addAutomatically($this->conversationId);
        } finally {
            $context->clear();
        }
    }
}
