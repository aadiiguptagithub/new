<?php

namespace App\Domain\WhatsApp\Jobs;

use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Campaigns;
use App\Domain\WhatsApp\WhatsAppModule;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/** Sends one part of a campaign, then lines up the next. */
final class SendCampaignBatch implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** The last one a worker looks at: quotations, scans and single messages never wait behind a big campaign. */
    public const QUEUE = 'campaigns';

    public int $tries = 3;

    public int $timeout = 90;

    public int $uniqueFor = 300;

    public function __construct(public int $tenantId, public int $campaignId)
    {
        $this->onQueue(self::QUEUE);
    }

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->campaignId;
    }

    public function handle(Campaigns $campaigns, TenantContext $context): void
    {
        if (! WhatsAppModule::enabled()) {
            return;
        }
        // One worker per campaign keeps the daily limit exact.
        $lock = Cache::lock('whatsapp-campaign:'.$this->campaignId, 120);
        if (! $lock->get()) {
            return;
        }
        $context->set($this->tenantId);
        try {
            $wait = $campaigns->sendBatch($this->campaignId);
        } finally {
            $context->clear();
            $lock->release();
        }
        if ($wait !== null) {
            self::dispatch($this->tenantId, $this->campaignId)->delay($wait);
        }
    }
}
