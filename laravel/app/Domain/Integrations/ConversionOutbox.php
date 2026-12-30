<?php

namespace App\Domain\Integrations;

use App\Domain\Integrations\Jobs\DeliverConversionEventJob;
use App\Domain\Tenancy\TenantContext;
use App\Support\QueuePump;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ConversionOutbox
{
    public function __construct(private TenantContext $context) {}

    /**
     * Record & enqueue eligible outbound conversion deliveries inside an active tenant DB transaction.
     */
    public function recordStageTransition(int $leadId, string $statusName, string $stageKey, ?string $statusPublicId = null, ?int $tenantId = null, ?CarbonImmutable $happenedAt = null): void
    {
        try {
            $tenantId ??= $this->context->id();
        } catch (\LogicException) {
            return;
        }

        if (! IntegrationPlan::allows($tenantId, 'conversion_api')) {
            return;
        }

        $connections = DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->whereIn('provider', ['meta_capi', 'google_oci'])
            ->whereIn('status', ['connected', 'needs_attention'])
            ->get();

        if ($connections->isEmpty()) {
            return;
        }

        $lead = DB::table('leads')
            ->where('tenant_id', $tenantId)
            ->where('id', $leadId)
            ->first();

        if ($lead === null) {
            return;
        }

        $provenance = $this->resolveLeadProvenance($tenantId, $lead);
        $now = now();
        $at = $happenedAt ?? CarbonImmutable::instance($now);

        foreach ($connections as $connection) {
            $settings = json_decode((string) ($connection->settings ?? '{}'), true) ?: [];
            $destination = $this->resolveMappedDestination($settings['stage_mappings'] ?? [], $statusName, $stageKey, $statusPublicId);
            if ($destination === null || $destination === '') {
                continue;
            }

            $eventKey = $lead->public_id.':'.$destination;
            $alreadyExists = DB::table('integration_conversion_deliveries')
                ->where('tenant_id', $tenantId)
                ->where('connection_id', $connection->id)
                ->where('event_key', $eventKey)
                ->exists();

            if ($alreadyExists) {
                continue;
            }

            $eligibility = $this->evaluateEligibility($connection, $settings, $lead, $provenance);
            $deliveryPublicId = (string) Str::ulid();
            $payloadPreview = $this->buildPayload($connection, $settings, $lead, $provenance, $destination, $eventKey, $at, false);

            $added = DB::table('integration_conversion_deliveries')->insertOrIgnore([
                'public_id' => $deliveryPublicId,
                'tenant_id' => $tenantId,
                'connection_id' => (int) $connection->id,
                'lead_id' => (int) $lead->id,
                'provider' => (string) $connection->provider,
                'stage_name' => Str::limit($statusName, 80, ''),
                'destination_action' => Str::limit($destination, 120, ''),
                'event_key' => Str::limit($eventKey, 160, ''),
                'consent_state' => $provenance['consent'],
                'is_test' => false,
                'status' => $eligibility['eligible'] ? 'waiting' : 'skipped',
                'attempts' => 0,
                'diagnostics' => $eligibility['eligible'] ? 'Queued for outbound delivery' : $eligibility['reason'],
                'payload_preview' => json_encode($payloadPreview, JSON_THROW_ON_ERROR),
                'occurred_at' => $at,
                'sent_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($added === 1 && $eligibility['eligible']) {
                self::send($tenantId, [$deliveryPublicId]);
            }
        }
    }

    /** @param  iterable<string>  $deliveries */
    private static function send(int $tenantId, iterable $deliveries): void
    {
        foreach ($deliveries as $publicId) {
            DeliverConversionEventJob::dispatch($tenantId, $publicId);
        }
        // Sent right after this request, also on a server without a cron job.
        QueuePump::afterResponse('integrations');
    }

    /** Sends the events that waited for a working token. */
    public static function releaseWaiting(int $connectionId): void
    {
        $waiting = DB::table('integration_conversion_deliveries as delivery')
            ->join('integration_connections as connection', 'connection.id', '=', 'delivery.connection_id')
            ->where('connection.id', $connectionId)->where('connection.status', 'connected')
            ->where('delivery.tenant_id', DB::raw('connection.tenant_id'))
            ->where('delivery.status', 'waiting')->where('delivery.is_test', false)
            ->orderBy('delivery.id')->limit(500)->pluck('delivery.tenant_id', 'delivery.public_id');
        if ($waiting->isNotEmpty()) {
            self::send((int) $waiting->first(), $waiting->keys());
        }
    }

    /**
     * Enqueue or execute a staging test / validateOnly conversion event from the connector setup screen.
     */
    public function queueTestEvent(object $connection, string $stageName, string $destinationAction, string $consentState = 'granted'): string
    {
        $tenantId = (int) $connection->tenant_id;
        $settings = json_decode((string) ($connection->settings ?? '{}'), true) ?: [];
        $now = CarbonImmutable::now('UTC');
        $deliveryPublicId = (string) Str::ulid();
        $eventKey = 'test-'.$deliveryPublicId;

        $sampleLead = (object) [
            'id' => null,
            'public_id' => '01JTESTSAMPLELEAD000000001',
            'name' => 'Aarav Khanna',
            'email' => 'aarav.khanna@example.test',
            'phone' => '+919811223344',
            'source' => $connection->provider === 'meta_capi' ? 'meta' : 'google_ads',
            'intake' => json_encode(['city' => 'Gurugram', 'budget' => '1250000', 'contact_permission' => $consentState === 'granted' ? 'recorded' : null], JSON_THROW_ON_ERROR),
        ];

        $provenance = [
            'consent' => in_array($consentState, ['granted', 'refused', 'unknown'], true) ? $consentState : 'granted',
            'external_lead_id' => '100000000000006',
            'gclid' => 'TEST_GCLID_SAMPLE_001',
            'gbraid' => '',
            'wbraid' => '',
            'fbc' => 'fb.1.'.$now->getTimestampMs().'.TEST_FBCLID',
            'fbp' => 'fb.1.'.$now->getTimestampMs().'.1098765432',
        ];

        $payloadPreview = $this->buildPayload($connection, $settings, $sampleLead, $provenance, $destinationAction, $eventKey, $now, true);
        $eligible = $provenance['consent'] === 'granted';

        DB::table('integration_conversion_deliveries')->insert([
            'public_id' => $deliveryPublicId,
            'tenant_id' => $tenantId,
            'connection_id' => (int) $connection->id,
            'lead_id' => null,
            'provider' => (string) $connection->provider,
            'stage_name' => Str::limit($stageName, 80, ''),
            'destination_action' => Str::limit($destinationAction, 120, ''),
            'event_key' => $eventKey,
            'consent_state' => $provenance['consent'],
            'is_test' => true,
            'status' => $eligible ? 'waiting' : 'skipped',
            'attempts' => 0,
            'diagnostics' => $eligible ? 'Test payload queued' : 'Test skipped — ad data consent was '.$provenance['consent'].'.',
            'payload_preview' => json_encode($payloadPreview, JSON_THROW_ON_ERROR),
            'occurred_at' => $now->toDateTimeString(),
            'created_at' => $now->toDateTimeString(),
            'updated_at' => $now->toDateTimeString(),
        ]);

        if ($eligible) {
            DeliverConversionEventJob::dispatchSync($tenantId, $deliveryPublicId);
        }

        return $deliveryPublicId;
    }

    /**
     * Re-queue and execute failed/rejected outbound conversion deliveries using their immutable event_key.
     *
     * @param  list<string>|null  $allowedProviders
     */
    public function retryFailed(int $tenantId, ?int $connectionId = null, ?string $deliveryPublicId = null, ?array $allowedProviders = null): int
    {
        if ($allowedProviders !== null && $allowedProviders === []) {
            return 0;
        }
        $rows = DB::table('integration_conversion_deliveries')
            ->where('tenant_id', $tenantId)
            ->where('status', 'rejected')
            ->when($connectionId !== null, fn ($q) => $q->where('connection_id', $connectionId))
            ->when($deliveryPublicId !== null && $deliveryPublicId !== '', fn ($q) => $q->where('public_id', $deliveryPublicId))
            ->when($allowedProviders !== null, fn ($q) => $q->whereIn('provider', $allowedProviders))
            ->orderByDesc('id')
            ->limit(25)
            ->get(['id', 'public_id']);

        if ($rows->isEmpty()) {
            return 0;
        }

        DB::table('integration_conversion_deliveries')
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $rows->pluck('id')->all())
            ->update([
                'status' => 'waiting',
                'diagnostics' => 'Manual retry queued',
                'updated_at' => now(),
            ]);

        self::send($tenantId, $rows->pluck('public_id'));

        return $rows->count();
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, string>  $provenance
     * @return array<string, mixed>
     */
    public function buildPayload(
        object $connection,
        array $settings,
        object $lead,
        array $provenance,
        string $destinationAction,
        string $eventKey,
        CarbonImmutable $occurredAt,
        bool $isTest,
    ): array {
        $intake = json_decode((string) ($lead->intake ?? '{}'), true) ?: [];
        $currency = strtoupper(trim((string) ($settings['currency'] ?? 'INR'))) ?: 'INR';
        $sendValue = (bool) ($settings['send_lead_value'] ?? false);
        $rawBudget = isset($intake['budget']) && is_scalar($intake['budget'])
            ? preg_replace('/[^\d.]/', '', str_replace(['₹', ',', 'INR', 'Rs.', 'Rs', ' '], '', (string) $intake['budget']))
            : null;
        $budgetValue = is_string($rawBudget) && $rawBudget !== '' && is_numeric($rawBudget) ? (float) $rawBudget : null;
        $matchKeys = is_array($settings['match_keys'] ?? null)
            ? $settings['match_keys']
            : ($connection->provider === 'meta_capi'
                ? ['lead_id', 'email', 'phone', 'external_id', 'fbc', 'fbp']
                : ['gclid', 'email', 'phone']);

        if ($connection->provider === 'meta_capi') {
            $userData = [];
            // Meta's own lead IDs have 15 to 17 digits. Any other number would make it refuse the event.
            if (in_array('lead_id', $matchKeys, true) && preg_match('/\A\d{15,17}\z/', $provenance['external_lead_id'] ?? '') === 1) {
                $userData['lead_id'] = (int) $provenance['external_lead_id'];
            }
            if (in_array('email', $matchKeys, true) && ! empty($lead->email)) {
                $userData['em'] = [hash('sha256', strtolower(trim((string) $lead->email)))];
            }
            $phone = self::phoneDigits($lead->phone ?? null, (string) ($settings['country'] ?? 'in'));
            if (in_array('phone', $matchKeys, true) && $phone !== '') {
                $userData['ph'] = [hash('sha256', $phone)];
            }
            $nameParts = preg_split('/\s+/', trim((string) ($lead->name ?? '')), 2) ?: [];
            if (in_array('first_name', $matchKeys, true) && ! empty($nameParts[0])) {
                $userData['fn'] = [hash('sha256', strtolower($nameParts[0]))];
            }
            if (in_array('last_name', $matchKeys, true) && ! empty($nameParts[1])) {
                $userData['ln'] = [hash('sha256', strtolower($nameParts[1]))];
            }
            if (in_array('city', $matchKeys, true) && ! empty($intake['city'])) {
                $userData['ct'] = [hash('sha256', strtolower(preg_replace('/\s+/', '', (string) $intake['city']) ?? ''))];
            }
            if (in_array('country', $matchKeys, true)) {
                $country = strtolower(trim((string) ($settings['country'] ?? 'in'))) ?: 'in';
                $userData['country'] = [hash('sha256', $country)];
            }
            if (in_array('external_id', $matchKeys, true) && ! empty($lead->public_id)) {
                $userData['external_id'] = [hash('sha256', (string) $lead->public_id)];
            }
            if (in_array('fbc', $matchKeys, true) && ! empty($provenance['fbc'])) {
                $userData['fbc'] = $provenance['fbc'];
            }
            if (in_array('fbp', $matchKeys, true) && ! empty($provenance['fbp'])) {
                $userData['fbp'] = $provenance['fbp'];
            }

            $customData = [
                'event_source' => 'crm',
                'lead_event_source' => trim((string) ($settings['crm_source_name'] ?? 'Atelier BOQ')) ?: 'Atelier BOQ',
            ];
            if ($sendValue && $budgetValue !== null && $budgetValue > 0) {
                $customData['currency'] = $currency;
                $customData['value'] = round($budgetValue, 2);
            }

            return [
                'data' => [[
                    'event_name' => $destinationAction,
                    'event_time' => $occurredAt->timestamp,
                    'event_id' => $eventKey,
                    'action_source' => 'system_generated',
                    'user_data' => $userData,
                    'custom_data' => $customData,
                ]],
            ];
        }

        $customerId = preg_replace('/\D+/', '', (string) ($connection->external_account_id ?? $settings['customer_id'] ?? '')) ?? '';
        $managerId = preg_replace('/\D+/', '', (string) ($settings['manager_account_id'] ?? '')) ?? '';
        $operatingAccount = ['accountType' => 'GOOGLE_ADS', 'accountId' => $customerId];
        $loginAccount = $managerId !== '' ? ['accountType' => 'GOOGLE_ADS', 'accountId' => $managerId] : $operatingAccount;

        $event = [
            'transactionId' => $eventKey,
            'eventTimestamp' => $occurredAt->toIso8601String(),
            'eventSource' => 'OTHER',
            'consent' => [
                'adUserData' => $provenance['consent'] === 'granted' ? 'CONSENT_GRANTED' : 'CONSENT_DENIED',
            ],
        ];

        if (in_array('gclid', $matchKeys, true)) {
            $adIds = array_filter([
                'gclid' => $provenance['gclid'] ?? '',
                'gbraid' => $provenance['gbraid'] ?? '',
                'wbraid' => $provenance['wbraid'] ?? '',
            ], fn (string $v): bool => $v !== '');
            if ($adIds !== []) {
                $event['adIdentifiers'] = $adIds;
            }
        }

        $userIds = [];
        if (in_array('email', $matchKeys, true) && ! empty($lead->email)) {
            $userIds[] = ['emailAddress' => hash('sha256', strtolower(trim((string) $lead->email)))];
        }
        $phone = self::phoneDigits($lead->phone ?? null);
        if (in_array('phone', $matchKeys, true) && $phone !== '') {
            $userIds[] = ['phoneNumber' => hash('sha256', '+'.$phone)];
        }
        if ($userIds !== []) {
            $event['userData'] = ['userIdentifiers' => $userIds];
        }

        if ($sendValue && $budgetValue !== null && $budgetValue > 0) {
            $event['currency'] = $currency;
            $event['conversionValue'] = round($budgetValue, 2);
        }

        return [
            'validateOnly' => $isTest || (bool) ($settings['validate_only'] ?? false),
            'encoding' => 'HEX',
            'destinations' => [[
                'operatingAccount' => $operatingAccount,
                'loginAccount' => $loginAccount,
                'productDestinationId' => $destinationAction,
            ]],
            'events' => [$event],
        ];
    }

    /** The number with its country code and without leading zeros, as both ad platforms want it before hashing. */
    private static function phoneDigits(mixed $phone, string $country = 'in'): string
    {
        $digits = ltrim(preg_replace('/\D+/', '', (string) $phone) ?? '', '0');

        return strlen($digits) === 10 && strtolower($country) === 'in' ? '91'.$digits : $digits;
    }

    /**
     * Meta's click value: "fb.1.<milliseconds>.<click id>". Older leads were saved with seconds, and a lead with
     * only the click ID gets the time it came in.
     *
     * @param  array<string, mixed>  $attribution
     * @param  array<string, mixed>  $intake
     */
    private static function clickValue(array $attribution, array $intake, object $lead): string
    {
        $value = (string) (($attribution['fbc'] ?? '') ?: ($intake['fbc'] ?? ''));
        if ($value !== '') {
            return preg_replace('/\Afb\.(\d)\.(\d{10})\./', 'fb.$1.${2}000.', $value) ?? $value;
        }
        $click = (string) (($attribution['fbclid'] ?? '') ?: ($intake['fbclid'] ?? ''));

        return $click === '' ? '' : 'fb.1.'.CarbonImmutable::parse((string) ($lead->created_at ?? 'now'), 'UTC')->getTimestampMs().'.'.$click;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, string>  $provenance
     * @return array{eligible: bool, reason: string}
     */
    private function evaluateEligibility(object $connection, array $settings, object $lead, array $provenance): array
    {
        if ($provenance['consent'] === 'refused') {
            return ['eligible' => false, 'reason' => 'Skipped: Lead explicitly refused ad data consent.'];
        }
        $requireExplicitConsent = (bool) ($settings['require_consent'] ?? true);
        if ($requireExplicitConsent && $provenance['consent'] !== 'granted') {
            return ['eligible' => false, 'reason' => 'Skipped: Ad data consent is unknown and explicit consent is required.'];
        }

        $scope = (string) ($settings['lead_scope'] ?? 'provider_only');
        $leadSource = (string) ($lead->source ?? 'unknown');

        if ($scope === 'provider_only') {
            if ($connection->provider === 'meta_capi') {
                $isMetaLead = in_array($leadSource, ['meta', 'facebook', 'instagram'], true)
                    || ! empty($provenance['external_lead_id'])
                    || ! empty($provenance['fbc']);
                if (! $isMetaLead) {
                    return ['eligible' => false, 'reason' => 'Skipped: Lead is outside Meta ads scope.'];
                }
            } elseif ($connection->provider === 'google_oci') {
                $isGoogleLead = $leadSource === 'google_ads'
                    || ! empty($provenance['gclid'])
                    || ! empty($provenance['gbraid'])
                    || ! empty($provenance['wbraid']);
                if (! $isGoogleLead) {
                    return ['eligible' => false, 'reason' => 'Skipped: Lead is outside Google Ads scope.'];
                }
            }
        } elseif ($scope === 'selected_sources') {
            $allowedSources = is_array($settings['selected_sources'] ?? null) ? $settings['selected_sources'] : [];
            if (! in_array($leadSource, $allowedSources, true)) {
                return ['eligible' => false, 'reason' => 'Skipped: Lead source ('.$leadSource.') not selected for export.'];
            }
        }

        if (empty($lead->email) && empty($lead->phone) && empty($provenance['external_lead_id']) && empty($provenance['gclid'])) {
            return ['eligible' => false, 'reason' => 'Skipped: No match identifier (click ID, lead ID, email, or phone) on lead.'];
        }

        return ['eligible' => true, 'reason' => 'Eligible'];
    }

    private function resolveMappedDestination(mixed $rawMappings, string $statusName, string $stageKey, ?string $statusPublicId): ?string
    {
        if (! is_array($rawMappings)) {
            return null;
        }
        if ($statusPublicId !== null && isset($rawMappings[$statusPublicId]) && is_string($rawMappings[$statusPublicId]) && trim($rawMappings[$statusPublicId]) !== '') {
            return trim($rawMappings[$statusPublicId]);
        }
        foreach ($rawMappings as $key => $val) {
            if (! is_string($val) || trim($val) === '') {
                continue;
            }
            if (strcasecmp((string) $key, $statusName) === 0 || strcasecmp((string) $key, $stageKey) === 0) {
                return trim($val);
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    public function resolveLeadProvenance(int $tenantId, object $lead): array
    {
        $intake = json_decode((string) ($lead->intake ?? '{}'), true) ?: [];
        $receipt = DB::table('integration_webhook_receipts')
            ->where('tenant_id', $tenantId)
            ->where('lead_id', $lead->id)
            ->orderByDesc('id')
            ->first(['attribution', 'provider', 'external_event_id']);

        $attr = $receipt !== null && ! empty($receipt->attribution)
            ? (json_decode((string) $receipt->attribution, true) ?: [])
            : [];

        $consent = (string) ($attr['ad_data_consent'] ?? '');
        if (! in_array($consent, ['granted', 'refused', 'unknown'], true)) {
            $consent = ($intake['contact_permission'] ?? null) === 'recorded'
                || in_array((string) ($lead->source ?? ''), ['meta', 'facebook', 'instagram', 'google_ads'], true)
                ? 'granted'
                : 'unknown';
        }

        $externalLeadId = (string) ($attr['external_lead_id'] ?? ($intake['external_lead_id'] ?? ''));
        if ($externalLeadId === '' && $receipt !== null && $receipt->provider === 'meta_ads') {
            $externalLeadId = (string) $receipt->external_event_id;
        }

        return [
            'consent' => $consent,
            'external_lead_id' => $externalLeadId,
            'gclid' => (string) ($attr['gclid'] ?? ($intake['gclid'] ?? '')),
            'gbraid' => (string) ($attr['gbraid'] ?? ($intake['gbraid'] ?? '')),
            'wbraid' => (string) ($attr['wbraid'] ?? ($intake['wbraid'] ?? '')),
            'fbc' => self::clickValue($attr, $intake, $lead),
            'fbp' => (string) ($attr['fbp'] ?? ($intake['fbp'] ?? '')),
        ];
    }
}
