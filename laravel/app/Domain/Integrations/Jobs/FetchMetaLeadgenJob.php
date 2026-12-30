<?php

namespace App\Domain\Integrations\Jobs;

use App\Domain\Entitlements\PlanConflict;
use App\Domain\Integrations\InboundLeadProcessor;
use App\Domain\Integrations\IntegrationCredentialVault;
use App\Domain\Integrations\IntegrationPlan;
use App\Domain\Integrations\MetaAutoSync;
use App\Domain\Integrations\MetaGraph;
use App\Domain\Integrations\MetaPages;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Fetches the one lead a Meta notification is about. Should it fail, the regular check still finds the lead. */
final class FetchMetaLeadgenJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public int $uniqueFor = 300;

    /**
     * @param  array<string, string>  $webhookMeta
     */
    public function __construct(
        public int $tenantId,
        public int $connectionId,
        public string $leadgenId,
        public string $formId,
        public string $pageId,
        public array $webhookMeta = [],
    ) {
        $this->onQueue('integrations');
        if (! app()->runningUnitTests()) {
            $this->afterCommit();
        }
    }

    public function uniqueId(): string
    {
        return 'meta-leadgen:'.$this->tenantId.':'.$this->connectionId.':'.$this->leadgenId;
    }

    public function uniqueVia(): Repository
    {
        return Cache::store('database');
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 45];
    }

    public function handle(InboundLeadProcessor $processor, IntegrationCredentialVault $vault, TenantContext $context): void
    {
        $context->clear();
        try {
            $this->process($processor, $vault);
        } finally {
            $context->clear();
        }
    }

    private function process(InboundLeadProcessor $processor, IntegrationCredentialVault $vault): void
    {
        $connection = DB::table('integration_connections')
            ->join('tenants', 'tenants.id', '=', 'integration_connections.tenant_id')
            ->where('tenants.status', 'active')
            ->where('integration_connections.tenant_id', $this->tenantId)
            ->where('integration_connections.id', $this->connectionId)
            ->first(['integration_connections.*']);

        if ($connection === null || $connection->status !== 'connected' || IntegrationPlan::leavesOut($this->tenantId, 'meta_integration')) {
            return;
        }

        $token = MetaPages::token($vault->decrypt($connection->credentials_encrypted), $this->pageId);
        if ($token === '') {
            MetaAutoSync::tokenRefused($connection, $vault->unreadable($connection->credentials_encrypted)
                ? IntegrationCredentialVault::UNREADABLE : 'The access token is missing, so Meta leads cannot be fetched.');

            return;
        }
        $address = MetaGraph::url($this->leadgenId);
        $response = MetaGraph::client($token)->get($address, PullMetaLeads::leadQuery());
        if (! $response->successful() && in_array(MetaGraph::trouble($response)['kind'], ['other', 'permission'], true)) {
            $response = MetaGraph::client($token)->get($address, PullMetaLeads::leadQuery(everything: false));
        }
        if (! $response->successful()) {
            $trouble = MetaGraph::trouble($response);
            // "other" is about this one lead, such as the made-up lead of Meta's own test button.
            if ($trouble['kind'] !== 'other') {
                MetaAutoSync::noteFetch($connection, $this->pageId, $trouble);
            }
            if ($trouble['kind'] !== 'token') {
                throw new RuntimeException($trouble['message']);
            }

            return;
        }
        $lead = ['id' => $this->leadgenId] + (is_array($response->json()) ? $response->json() : []) + $this->webhookMeta;
        $formId = (string) ($lead['form_id'] ?? $this->formId);
        try {
            $processor->ingest(
                connection: $connection,
                externalEventId: $this->leadgenId,
                externalFormId: $formId,
                rawFields: PullMetaLeads::answers($lead),
                rawAttribution: PullMetaLeads::attribution($lead, $this->pageId, $formId),
                consentState: 'granted',
                autoCreateMapping: true,
                discoveredStatus: 'creating_leads',
                submittedAt: PullMetaLeads::filledInAt($lead),
            );
        } catch (PlanConflict) {
            // Meta sent this lead before with other answers: the first one stays.
        }
    }
}
