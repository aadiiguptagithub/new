<?php

namespace App\Domain\Integrations;

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadDistributor;
use App\Domain\Crm\LeadIntake;
use App\Domain\Crm\LeadSource;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Tenancy\TenantContext;
use App\Support\PhoneDigits;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class InboundLeadProcessor
{
    /** @var list<string> */
    public const ALLOWED_ATTRIBUTION_KEYS = [
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_term',
        'utm_content',
        'utm_id',
        'gclid',
        'gbraid',
        'wbraid',
        'dclid',
        'msclkid',
        'ttclid',
        'li_fat_id',
        'fbclid',
        'fbc',
        'fbp',
        'gad_source',
        'gad_campaignid',
        'campaign_id',
        'campaignid',
        'ad_set_id',
        'adset_id',
        'adsetid',
        'adset_name',
        'ad_group_id',
        'adgroupid',
        'adgroupname',
        'ad_id',
        'creative',
        'keyword',
        'term',
        'matchtype',
        'network',
        'device',
        'devicemodel',
        'target',
        'placement',
        'site_source_name',
        'extension',
        'form_id',
        'form_name',
        'page_id',
        'page_name',
        'campaign_name',
        'ad_set_name',
        'ad_name',
        'ad_account_id',
        'platform',
        'is_organic',
        'external_lead_id',
        'landing_page',
        'referrer',
        'custom_params',
    ];

    /** @var list<string> */
    private const SENSITIVE_FIELD_PATTERNS = [
        'password',
        'passwd',
        'secret',
        'token',
        'csrf',
        'authenticity_token',
        'card_number',
        'credit_card',
        'cvv',
        'cvc',
        'otp',
        'pin_code_secret',
    ];

    /** @var list<string> */
    private const EXCLUDED_FORM_HINTS = [
        'login',
        'signin',
        'sign-in',
        'checkout',
        'cart',
        'search',
        'password-reset',
        'forgot-password',
    ];

    public function __construct(
        private TenantContext $context,
        private LeadDirectory $leads,
    ) {}

    /**
     * Normalize & ingest an inbound lead or test receipt from Website, WordPress, Meta Lead Ads, or Google Lead Forms.
     *
     * @param  array<string, mixed>  $rawFields
     * @param  array<string, mixed>  $rawAttribution
     * @param  ?CarbonImmutable  $submittedAt  when the form was filled in, if that is not right now
     * @return array{status: string, receipt_id: string, lead_id: ?string, duplicate: bool, message: string}
     */
    public function ingest(
        object $connection,
        string $externalEventId,
        string $externalFormId,
        array $rawFields,
        array $rawAttribution = [],
        ?string $pageUrl = null,
        string $consentState = 'unknown',
        bool $isTest = false,
        bool $autoCreateMapping = false,
        ?string $suggestedFormName = null,
        string $discoveredStatus = 'discovered',
        array $fieldLabels = [],
        ?CarbonImmutable $submittedAt = null,
    ): array {
        $tenantId = (int) $connection->tenant_id;
        $connectionId = (int) $connection->id;
        $provider = (string) $connection->provider;
        $externalEventId = Str::limit(trim($externalEventId) !== '' ? trim($externalEventId) : (string) Str::ulid(), 160, '');
        $validPageUrl = $this->validHttpUrl($pageUrl);

        if ($this->looksLikeExcludedSystemForm($externalFormId, $pageUrl)) {
            return [
                'status' => 'skipped',
                'receipt_id' => '',
                'lead_id' => null,
                'duplicate' => false,
                'message' => 'System/cart/login/search form excluded automatically.',
            ];
        }

        $settings = json_decode((string) ($connection->settings ?? '{}'), true) ?: [];
        if ($provider === 'meta_ads' && is_array($settings['pages'] ?? null)) {
            $metaPageId = (string) ($rawAttribution['page_id'] ?? $settings['page_id'] ?? '');
            foreach ($settings['pages'] as $pKey => $pCfg) {
                if (! is_array($pCfg)) {
                    continue;
                }
                if ($metaPageId !== '' && (string) $pKey !== $metaPageId) {
                    continue;
                }
                if (empty($rawAttribution['page_name']) && ! empty($pCfg['name'])) {
                    $rawAttribution['page_name'] = (string) $pCfg['name'];
                }
                if ($externalFormId !== '' && isset($pCfg['forms'][$externalFormId]) && is_array($pCfg['forms'][$externalFormId])) {
                    $fCfg = $pCfg['forms'][$externalFormId];
                    if (($suggestedFormName === null || $suggestedFormName === '') && ! empty($fCfg['name'])) {
                        $suggestedFormName = (string) $fCfg['name'];
                    }
                    if (is_array($fCfg['questions'] ?? null)) {
                        foreach ($fCfg['questions'] as $qKey => $qLbl) {
                            if (is_string($qKey) && is_string($qLbl) && ! isset($fieldLabels[$qKey])) {
                                $fieldLabels[$qKey] = $qLbl;
                            }
                        }
                    }
                }
            }
        }

        $fromAdForm = in_array($provider, ['meta_ads', 'google_ads'], true);
        $sanitizedFields = $this->sanitizeFields($rawFields, $fromAdForm);
        $cleanAttribution = $this->sanitizeAttribution($rawAttribution);
        $normalizedConsent = in_array($consentState, ['granted', 'refused', 'unknown'], true) ? $consentState : 'unknown';
        $cleanAttribution['ad_data_consent'] = $normalizedConsent;

        $fingerprint = hash('sha256', json_encode([
            'provider' => $provider,
            'form' => $externalFormId,
            'fields' => $sanitizedFields,
            'is_test' => $isTest,
        ], JSON_THROW_ON_ERROR));

        $existingReceipt = DB::table('integration_webhook_receipts')
            ->where('tenant_id', $tenantId)
            ->where('connection_id', $connectionId)
            ->where('external_event_id', $externalEventId)
            ->first();

        if ($existingReceipt !== null) {
            if (! hash_equals((string) $existingReceipt->payload_fingerprint, $fingerprint)) {
                throw new PlanConflict('Conflicting payload received for an existing provider event ID.');
            }
            $existingLeadPublicId = $existingReceipt->lead_id !== null
                ? DB::table('leads')->where('tenant_id', $tenantId)->where('id', $existingReceipt->lead_id)->value('public_id')
                : null;

            return [
                'status' => (string) $existingReceipt->status,
                'receipt_id' => (string) $existingReceipt->public_id,
                'lead_id' => is_string($existingLeadPublicId) ? $existingLeadPublicId : null,
                'duplicate' => true,
                'message' => 'Duplicate event acknowledged idempotently.',
            ];
        }

        if (! $isTest && $connection->status !== 'connected') {
            return $this->storeReceiptOnly(
                $tenantId,
                $connectionId,
                null,
                $provider,
                $externalEventId,
                $fingerprint,
                false,
                'skipped',
                $validPageUrl,
                'Connector is paused or not active.',
                $cleanAttribution,
                $sanitizedFields,
            );
        }

        $pagePath = $this->extractPath($validPageUrl);
        $mapping = $this->resolveOrDiscoverMapping(
            $tenantId,
            $connectionId,
            $externalFormId,
            $sanitizedFields,
            $pagePath,
            $autoCreateMapping,
            $suggestedFormName,
            $isTest,
            $discoveredStatus,
            $fieldLabels,
            $provider,
        );

        if (! $isTest && $provider === 'meta_ads') {
            $incomingAdAccountId = trim((string) ($cleanAttribution['ad_account_id'] ?? ''));
            if ($incomingAdAccountId !== '') {
                $connSettings = json_decode((string) ($connection->settings ?? '{}'), true) ?: [];
                $adAccounts = is_array($connSettings['ad_accounts'] ?? null) ? $connSettings['ad_accounts'] : [];
                $normActId = str_starts_with($incomingAdAccountId, 'act_') ? $incomingAdAccountId : 'act_'.$incomingAdAccountId;
                $rawActId = ltrim(preg_replace('/\Aact_/', '', $incomingAdAccountId) ?? '', '_');
                $actCfg = $adAccounts[$incomingAdAccountId] ?? $adAccounts[$normActId] ?? $adAccounts[$rawActId] ?? null;
                if (is_array($actCfg) && array_key_exists('enabled', $actCfg) && ! $actCfg['enabled']) {
                    return $this->storeReceiptOnly(
                        $tenantId,
                        $connectionId,
                        $mapping?->id !== null ? (int) $mapping->id : null,
                        $provider,
                        $externalEventId,
                        $fingerprint,
                        false,
                        'skipped',
                        $validPageUrl,
                        'Ad account is turned OFF in Meta Lead Ads settings.',
                        $cleanAttribution,
                        $sanitizedFields,
                    );
                }
            }
        }

        if ($mapping !== null && in_array($mapping->status, ['ignored', 'paused'], true) && ! $isTest) {
            return $this->storeReceiptOnly(
                $tenantId,
                $connectionId,
                (int) $mapping->id,
                $provider,
                $externalEventId,
                $fingerprint,
                false,
                'skipped',
                $validPageUrl,
                $mapping->status === 'ignored' ? 'Form marked as not a lead form.' : 'Form capture is paused.',
                $cleanAttribution,
                $sanitizedFields,
            );
        }

        if ($mapping !== null && $mapping->status === 'discovered' && ! $isTest) {
            return $this->storeReceiptOnly(
                $tenantId,
                $connectionId,
                (int) $mapping->id,
                $provider,
                $externalEventId,
                $fingerprint,
                false,
                'discovered',
                $validPageUrl,
                'Form discovered — map its fields and turn it on to start creating leads.',
                $cleanAttribution,
                $sanitizedFields,
            );
        }

        $fieldMap = $mapping !== null
            ? (json_decode((string) $mapping->field_map, true) ?: [])
            : $this->defaultMapForFields($sanitizedFields, $fieldLabels);

        $mapped = $this->applyFieldMap($sanitizedFields, $fieldMap, $cleanAttribution, $validPageUrl, $fromAdForm);

        if ($isTest) {
            $summary = $this->maskedSummary($mapped['name'], $mapped['phone'], $mapped['email']);

            return $this->storeReceiptOnly(
                $tenantId,
                $connectionId,
                $mapping?->id !== null ? (int) $mapping->id : null,
                $provider,
                $externalEventId,
                $fingerprint,
                true,
                'test_verified',
                $validPageUrl,
                'Test sample verified ('.$summary.') — isolated from live leads.',
                $mapped['attribution'],
                $sanitizedFields,
            );
        }

        if (($mapped['phone'] === null || $mapped['phone'] === '') && ($mapped['email'] === null || $mapped['email'] === '')) {
            return $this->storeReceiptOnly(
                $tenantId,
                $connectionId,
                $mapping?->id !== null ? (int) $mapping->id : null,
                $provider,
                $externalEventId,
                $fingerprint,
                false,
                'failed',
                $validPageUrl,
                'Missing both phone and email after field mapping.',
                $mapped['attribution'],
                $sanitizedFields,
                'Lead requires at least a valid phone number or email address.',
            );
        }

        $source = $this->resolveLeadSource($provider, $mapped['attribution']);
        if ($provider === 'meta_ads' && strtolower((string) ($mapped['attribution']['platform'] ?? '')) === 'ig') {
            $source = LeadSource::Instagram;
        }
        $assigneeId = null;
        if (
            ! app(LeadDistributor::class)->hasActiveRules($tenantId)
            && ! empty($settings['default_assignee'])
            && is_string($settings['default_assignee'])
        ) {
            $memberRow = DB::table('memberships')
                ->where('tenant_id', $tenantId)
                ->where('public_id', $settings['default_assignee'])
                ->where('status', 'active')
                ->first(['id']);
            if ($memberRow !== null) {
                $assigneeId = (int) $memberRow->id;
            }
        }

        $this->context->set($tenantId);
        try {
            $platformCode = match ($provider) {
                'wordpress' => 'WORDPRESS',
                'website' => 'WEBSITE',
                'meta_ads' => 'META',
                'google_ads' => 'GOOGLE',
                default => strtoupper($provider),
            };
            $validPageUrl = $this->validHttpUrl($pageUrl);
            $validLanding = $this->validHttpUrl($mapped['attribution']['landing_page'] ?? null) ?? $validPageUrl;
            $validReferrer = $this->validHttpUrl($mapped['attribution']['referrer'] ?? null);
            $siteHost = $validPageUrl !== null
                ? strtolower((string) parse_url($validPageUrl, PHP_URL_HOST))
                : (str_starts_with((string) ($connection->external_account_id ?? ''), 'http')
                    ? strtolower((string) parse_url((string) $connection->external_account_id, PHP_URL_HOST))
                    : '');
            $resolvedFormName = ($suggestedFormName !== null && trim($suggestedFormName) !== '')
                ? trim($suggestedFormName)
                : (($mapping !== null && ! empty($mapping->form_name) && ! str_ends_with((string) $mapping->form_name, 'Default Mapping'))
                    ? (string) $mapping->form_name
                    : ($mapping !== null && ! empty($mapping->form_name) ? (string) $mapping->form_name : ($externalFormId !== '' ? 'Form · '.$externalFormId : null)));

            $customUrlParamsJson = $this->extractCustomUrlParamsJson(
                $mapped['attribution']['custom_params'] ?? null,
                $validLanding,
                $validPageUrl,
            );

            $intakePayload = array_filter([
                'source_platform' => $platformCode,
                'form_name' => $resolvedFormName !== null ? Str::limit($resolvedFormName, 140, '') : null,
                'form_id' => $mapped['attribution']['form_id'] ?? ($externalFormId !== '' ? Str::limit($externalFormId, 80, '') : null),
                'page_id' => $mapped['attribution']['page_id'] ?? null,
                'page_name' => $mapped['attribution']['page_name'] ?? null,
                'campaign_name' => $mapped['attribution']['campaign_name'] ?? null,
                'ad_set_name' => $mapped['attribution']['ad_set_name'] ?? null,
                'ad_name' => $mapped['attribution']['ad_name'] ?? null,
                'ad_account_id' => $mapped['attribution']['ad_account_id'] ?? null,
                'external_lead_id' => $mapped['attribution']['external_lead_id'] ?? null,
                'platform' => $mapped['attribution']['platform'] ?? null,
                'site_source_name' => $mapped['attribution']['site_source_name'] ?? null,
                'site_domain' => $siteHost !== '' ? Str::limit($siteHost, 140, '') : null,
                'whatsapp' => $mapped['whatsapp'],
                'city' => $mapped['city'],
                'company' => $mapped['company'],
                'budget' => $mapped['budget'],
                'service' => $mapped['service'],
                'property_type' => $mapped['property_type'],
                'website_page' => $validPageUrl,
                'landing_page' => $validLanding,
                'referrer' => $validReferrer,
                'utm_source' => $mapped['attribution']['utm_source'] ?? null,
                'utm_medium' => $mapped['attribution']['utm_medium'] ?? null,
                'utm_campaign' => $mapped['attribution']['utm_campaign'] ?? ($mapped['attribution']['campaign_name'] ?? null),
                'utm_id' => $mapped['attribution']['utm_id'] ?? null,
                'utm_term' => $mapped['attribution']['utm_term'] ?? null,
                'utm_content' => $mapped['attribution']['utm_content'] ?? ($mapped['attribution']['ad_name'] ?? null),
                'gad_source' => $mapped['attribution']['gad_source'] ?? null,
                'gad_campaignid' => $mapped['attribution']['gad_campaignid'] ?? null,
                'adgroupid' => $mapped['attribution']['adgroupid'] ?? null,
                'adgroupname' => $mapped['attribution']['adgroupname'] ?? ($mapped['attribution']['ad_set_name'] ?? null),
                'creative' => $mapped['attribution']['creative'] ?? null,
                'keyword' => $mapped['attribution']['keyword'] ?? null,
                'matchtype' => $mapped['attribution']['matchtype'] ?? null,
                'network' => $mapped['attribution']['network'] ?? null,
                'device' => $mapped['attribution']['device'] ?? null,
                'devicemodel' => $mapped['attribution']['devicemodel'] ?? null,
                'target' => $mapped['attribution']['target'] ?? null,
                'placement' => $mapped['attribution']['placement'] ?? null,
                'extension' => $mapped['attribution']['extension'] ?? null,
                'gclid' => $mapped['attribution']['gclid'] ?? null,
                'gbraid' => $mapped['attribution']['gbraid'] ?? null,
                'wbraid' => $mapped['attribution']['wbraid'] ?? null,
                'dclid' => $mapped['attribution']['dclid'] ?? null,
                'msclkid' => $mapped['attribution']['msclkid'] ?? null,
                'ttclid' => $mapped['attribution']['ttclid'] ?? null,
                'li_fat_id' => $mapped['attribution']['li_fat_id'] ?? null,
                'fbclid' => $mapped['attribution']['fbclid'] ?? null,
                'fbc' => $mapped['attribution']['fbc'] ?? null,
                'fbp' => $mapped['attribution']['fbp'] ?? null,
                'custom_url_params' => $customUrlParamsJson,
                'traffic' => $this->resolveTrafficType($provider, $mapped['attribution']),
                'contact_permission' => $normalizedConsent === 'granted' ? 'recorded' : null,
            ], fn ($v): bool => $v !== null && $v !== '');

            $encodedIntake = LeadIntake::encode($intakePayload);

            $leadDetails = [
                'name' => $mapped['name'] !== '' ? Str::limit($mapped['name'], 120, '') : 'Website Enquiry',
                'email' => $mapped['email'],
                'phone' => $mapped['phone'],
                'source' => $source->value,
                'requirements' => $mapped['requirements'],
            ];
            if ($encodedIntake !== null) {
                $leadDetails['intake'] = $encodedIntake;
            }
            if ($assigneeId !== null) {
                $leadDetails['assignee_id'] = $assigneeId;
            }

            foreach (LeadSource::ATTRIBUTION as $attrField) {
                $candidate = $mapped['attribution'][$attrField] ?? null;
                if (is_string($candidate) && $candidate !== '' && $source->supports($attrField) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,79}\z/', $candidate)) {
                    $leadDetails[$attrField] = $candidate;
                }
            }

            $requestKey = 'integration:'.$connection->public_id.':'.$externalEventId;
            $now = now();
            $receiptPublicId = (string) Str::ulid();
            $summary = Str::limit($this->maskedSummary($mapped['name'], $mapped['phone'], $mapped['email']), 255, '');
            $activityDetails = array_filter([
                'provider' => $provider,
                'source_platform' => $platformCode,
                'connection' => $connection->public_id,
                'external_form_id' => $externalFormId,
                'form_name' => $resolvedFormName,
                'site_domain' => $siteHost ?: null,
                'page_url' => $validPageUrl,
                'landing_page' => $validLanding,
                'referrer' => $validReferrer,
                'external_event_id' => $externalEventId,
                'ad_data_consent' => $normalizedConsent,
                'utm_source' => $mapped['attribution']['utm_source'] ?? null,
                'utm_medium' => $mapped['attribution']['utm_medium'] ?? null,
                'utm_campaign' => $mapped['attribution']['utm_campaign'] ?? null,
                'gclid' => $mapped['attribution']['gclid'] ?? null,
                'fbclid' => $mapped['attribution']['fbclid'] ?? null,
                'fbc' => $mapped['attribution']['fbc'] ?? null,
                'fbp' => $mapped['attribution']['fbp'] ?? null,
                'external_lead_id' => $mapped['attribution']['external_lead_id'] ?? null,
            ], fn ($v): bool => $v !== null && $v !== '');

            try {
                $lead = DB::transaction(function () use (
                    $tenantId,
                    $connectionId,
                    $mapping,
                    $leadDetails,
                    $requestKey,
                    $activityDetails,
                    $receiptPublicId,
                    $provider,
                    $externalEventId,
                    $fingerprint,
                    $validPageUrl,
                    $summary,
                    $mapped,
                    $sanitizedFields,
                    $now,
                    $submittedAt,
                ): object {
                    // A connector proves which studio a submission belongs to, not who typed the contact
                    // details into the website, Meta or Google form: it is handled as a public submission.
                    $lead = $this->leads->record($leadDetails, $requestKey, null, deduplicate: true, routingFields: $sanitizedFields, publicSubmission: true, submittedAt: $submittedAt);
                    $this->leads->activity($lead, null, 'integration.received', details: $activityDetails);

                    DB::table('integration_webhook_receipts')->insert([
                        'public_id' => $receiptPublicId,
                        'tenant_id' => $tenantId,
                        'connection_id' => $connectionId,
                        'form_mapping_id' => $mapping?->id !== null ? (int) $mapping->id : null,
                        'lead_id' => (int) $lead->id,
                        'provider' => $provider,
                        'external_event_id' => $externalEventId,
                        'payload_fingerprint' => $fingerprint,
                        'is_test' => false,
                        'status' => 'processed',
                        'page_url' => $validPageUrl !== null ? Str::limit($validPageUrl, 300, '') : null,
                        'summary' => $summary,
                        'attribution' => json_encode($mapped['attribution'], JSON_THROW_ON_ERROR),
                        'payload_snapshot' => json_encode($sanitizedFields, JSON_THROW_ON_ERROR),
                        'attempts' => 1,
                        'received_at' => $now,
                        'processed_at' => $now,
                    ]);

                    $isNewLead = empty($lead->was_deduplicated);
                    $connUpdate = [
                        'last_received_at' => $now,
                        'updated_at' => $now,
                    ];
                    if ($isNewLead) {
                        $connUpdate['leads_count'] = DB::raw('leads_count + 1');
                    }
                    DB::table('integration_connections')
                        ->where('tenant_id', $tenantId)
                        ->where('id', $connectionId)
                        ->update($connUpdate);

                    if ($mapping !== null) {
                        $mapUpdate = [
                            'last_submitted_at' => $now,
                            'updated_at' => $now,
                        ];
                        if ($isNewLead) {
                            $mapUpdate['leads_count'] = DB::raw('leads_count + 1');
                        }
                        DB::table('integration_form_mappings')
                            ->where('tenant_id', $tenantId)
                            ->where('id', $mapping->id)
                            ->update($mapUpdate);
                    }

                    return $lead;
                }, 3);
            } catch (UniqueConstraintViolationException $e) {
                $racedReceipt = DB::table('integration_webhook_receipts')
                    ->where('tenant_id', $tenantId)
                    ->where('connection_id', $connectionId)
                    ->where('external_event_id', $externalEventId)
                    ->first();
                if ($racedReceipt !== null) {
                    if (! hash_equals((string) $racedReceipt->payload_fingerprint, $fingerprint)) {
                        throw new PlanConflict('Conflicting payload received for an existing provider event ID.');
                    }
                    $racedLeadPublicId = $racedReceipt->lead_id !== null
                        ? DB::table('leads')->where('tenant_id', $tenantId)->where('id', $racedReceipt->lead_id)->value('public_id')
                        : null;

                    return [
                        'status' => (string) $racedReceipt->status,
                        'receipt_id' => (string) $racedReceipt->public_id,
                        'lead_id' => is_string($racedLeadPublicId) ? $racedLeadPublicId : null,
                        'duplicate' => true,
                        'message' => 'Duplicate event acknowledged idempotently.',
                    ];
                }
                throw $e;
            }
        } finally {
            $this->context->clear();
        }

        return [
            'status' => 'processed',
            'receipt_id' => $receiptPublicId,
            'lead_id' => (string) $lead->public_id,
            'duplicate' => false,
            'message' => 'Lead recorded in Atelier BOQ.',
        ];
    }

    /**
     * @param  array<string, string>  $sanitizedFields
     * @param  array<string, mixed>  $fieldLabels
     */
    private function resolveOrDiscoverMapping(
        int $tenantId,
        int $connectionId,
        string $externalFormId,
        array $sanitizedFields,
        ?string $pagePath,
        bool $autoCreateMapping,
        ?string $suggestedFormName,
        bool $isTest,
        string $discoveredStatus = 'discovered',
        array $fieldLabels = [],
        string $provider = '',
    ): ?object {
        $cleanFormId = Str::limit(trim($externalFormId) !== '' ? trim($externalFormId) : 'default-form', 140, '');
        $existing = DB::table('integration_form_mappings')
            ->where('tenant_id', $tenantId)
            ->where('connection_id', $connectionId)
            ->where('external_form_id', $cleanFormId)
            ->first();

        if ($existing === null && in_array($provider, ['meta_ads', 'google_ads'], true)) {
            $fallbackId = $provider === 'meta_ads' ? 'meta-instant-form' : 'google-lead-asset';
            $existing = DB::table('integration_form_mappings')
                ->where('tenant_id', $tenantId)
                ->where('connection_id', $connectionId)
                ->where('external_form_id', $fallbackId)
                ->first();
        }

        $now = now();
        if ($existing !== null) {
            $currentMap = json_decode((string) $existing->field_map, true) ?: [];
            if (count($currentMap) < 100) {
                $currentMap = $this->defaultMapForFields($sanitizedFields, $fieldLabels, $currentMap);
            }
            $updates = [
                'sample_payload' => json_encode($sanitizedFields, JSON_THROW_ON_ERROR),
                'field_map' => json_encode($currentMap, JSON_THROW_ON_ERROR),
                'updated_at' => $now,
            ];
            if (! $isTest) {
                $updates['submissions_count'] = DB::raw('submissions_count + 1');
                $updates['last_submitted_at'] = $now;
            }
            if ($pagePath !== null && empty($existing->page_path)) {
                $updates['page_path'] = $pagePath;
            }
            DB::table('integration_form_mappings')
                ->where('tenant_id', $tenantId)
                ->where('id', $existing->id)
                ->update($updates);

            return DB::table('integration_form_mappings')
                ->where('tenant_id', $tenantId)
                ->where('id', $existing->id)
                ->first();
        }

        if (! $autoCreateMapping) {
            return null;
        }

        if (DB::table('integration_form_mappings')->where('tenant_id', $tenantId)->where('connection_id', $connectionId)->count() >= 50) {
            return null;
        }

        $guessedMap = $this->defaultMapForFields($sanitizedFields, $fieldLabels);
        $rawLabel = $suggestedFormName !== null && trim($suggestedFormName) !== ''
            ? trim($suggestedFormName)
            : ($pagePath !== null ? 'Form on '.$pagePath : 'Form · '.$cleanFormId);
        $label = Str::limit($rawLabel, 140, '');

        try {
            $newId = DB::table('integration_form_mappings')->insertGetId([
                'public_id' => (string) Str::ulid(),
                'tenant_id' => $tenantId,
                'connection_id' => $connectionId,
                'external_form_id' => $cleanFormId,
                'form_name' => $label,
                'page_path' => $pagePath,
                'status' => in_array($discoveredStatus, ['creating_leads', 'discovered'], true) ? $discoveredStatus : 'discovered',
                'field_map' => json_encode($guessedMap, JSON_THROW_ON_ERROR),
                'sample_payload' => json_encode($sanitizedFields, JSON_THROW_ON_ERROR),
                'version' => 1,
                'submissions_count' => $isTest ? 0 : 1,
                'leads_count' => 0,
                'last_submitted_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            return DB::table('integration_form_mappings')
                ->where('tenant_id', $tenantId)
                ->where('connection_id', $connectionId)
                ->where('external_form_id', $cleanFormId)
                ->first();
        }

        return DB::table('integration_form_mappings')
            ->where('tenant_id', $tenantId)
            ->where('id', $newId)
            ->first();
    }

    /**
     * @param  array<string, string>  $attribution
     * @param  array<string, string>  $sanitizedFields
     * @return array{status: string, receipt_id: string, lead_id: ?string, duplicate: bool, message: string}
     */
    private function storeReceiptOnly(
        int $tenantId,
        int $connectionId,
        ?int $formMappingId,
        string $provider,
        string $externalEventId,
        string $fingerprint,
        bool $isTest,
        string $status,
        ?string $pageUrl,
        string $message,
        array $attribution,
        array $sanitizedFields,
        ?string $errorMessage = null,
    ): array {
        $publicId = (string) Str::ulid();
        $now = now();
        try {
            DB::table('integration_webhook_receipts')->insert([
                'public_id' => $publicId,
                'tenant_id' => $tenantId,
                'connection_id' => $connectionId,
                'form_mapping_id' => $formMappingId,
                'lead_id' => null,
                'provider' => $provider,
                'external_event_id' => $externalEventId,
                'payload_fingerprint' => $fingerprint,
                'is_test' => $isTest,
                'status' => $status,
                'page_url' => $pageUrl !== null ? Str::limit($pageUrl, 300, '') : null,
                'summary' => Str::limit($message, 255, ''),
                'attribution' => json_encode($attribution, JSON_THROW_ON_ERROR),
                'payload_snapshot' => json_encode($sanitizedFields, JSON_THROW_ON_ERROR),
                'attempts' => 1,
                'error_message' => $errorMessage !== null ? Str::limit($errorMessage, 255, '') : null,
                'received_at' => $now,
                'processed_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            $raced = DB::table('integration_webhook_receipts')
                ->where('tenant_id', $tenantId)
                ->where('connection_id', $connectionId)
                ->where('external_event_id', $externalEventId)
                ->first();
            if ($raced !== null) {
                if (! hash_equals((string) $raced->payload_fingerprint, $fingerprint)) {
                    throw new PlanConflict('Conflicting payload received for an existing provider event ID.');
                }

                return [
                    'status' => (string) $raced->status,
                    'receipt_id' => (string) $raced->public_id,
                    'lead_id' => null,
                    'duplicate' => true,
                    'message' => 'Duplicate event acknowledged idempotently.',
                ];
            }
        }

        return [
            'status' => $status,
            'receipt_id' => $publicId,
            'lead_id' => null,
            'duplicate' => false,
            'message' => $message,
        ];
    }

    /**
     * @param  array<string, mixed>  $rawFields
     * @param  bool  $fromAdForm  the studio wrote these questions itself in Meta or Google, so "Token amount ready?"
     *                            is an answer to keep and not a website's security token
     * @return array<string, string>
     */
    public function sanitizeFields(array $rawFields, bool $fromAdForm = false): array
    {
        $clean = [];
        $count = 0;
        foreach ($rawFields as $key => $val) {
            if ($count >= 40) {
                break;
            }
            $fieldKey = Str::limit(trim((string) $key), 96, '');
            if ($fieldKey === '' || (! $fromAdForm && ($this->isSensitiveKey($fieldKey) || $this->isIgnoredSystemField($fieldKey, $val)))) {
                continue;
            }
            if (is_array($val)) {
                $flat = array_filter(array_map(fn ($item) => is_scalar($item) ? trim((string) $item) : '', $val), fn ($s) => $s !== '');
                $strVal = implode(', ', $flat);
            } elseif (is_scalar($val)) {
                $strVal = trim((string) $val);
            } else {
                continue;
            }
            $clean[$fieldKey] = Str::limit($strVal, 1500, '');
            $count++;
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $rawAttribution
     * @return array<string, string>
     */
    public function sanitizeAttribution(array $rawAttribution): array
    {
        $maxLengths = [
            'landing_page' => 1200,
            'referrer' => 1200,
            'custom_params' => 2400,
            'fbclid' => 500,
            'fbc' => 550,
            'fbp' => 240,
            'gclid' => 300,
            'gbraid' => 300,
            'wbraid' => 300,
            'dclid' => 300,
            'msclkid' => 300,
            'ttclid' => 300,
            'li_fat_id' => 300,
            'utm_source' => 120,
            'utm_medium' => 120,
            'utm_campaign' => 160,
            'utm_id' => 120,
            'utm_term' => 160,
            'utm_content' => 160,
            'campaign_name' => 180,
            'ad_set_name' => 180,
            'adset_name' => 180,
            'ad_name' => 180,
            'site_source_name' => 40,
            'gad_source' => 40,
            'gad_campaignid' => 80,
            'campaign_id' => 80,
            'campaignid' => 80,
            'adgroupid' => 80,
            'ad_group_id' => 80,
            'ad_set_id' => 80,
            'adset_id' => 80,
            'adsetid' => 80,
            'adgroupname' => 160,
            'ad_id' => 80,
            'creative' => 80,
            'matchtype' => 40,
            'network' => 40,
            'device' => 40,
            'devicemodel' => 120,
            'target' => 120,
            'placement' => 160,
            'extension' => 120,
            'form_id' => 80,
        ];
        $clean = [];
        foreach (self::ALLOWED_ATTRIBUTION_KEYS as $key) {
            $val = $rawAttribution[$key] ?? null;
            if (! is_scalar($val)) {
                continue;
            }
            $strVal = trim((string) $val);
            if ($strVal === '' || preg_match('/\A\{\{?[^}]+\}?\}\z/', $strVal)) {
                continue;
            }
            $maxLen = $maxLengths[$key] ?? 200;
            $clean[$key] = Str::limit($strVal, $maxLen, '');
        }
        $clean['campaign_id'] ??= isset($clean['gad_campaignid']) ? Str::limit($clean['gad_campaignid'], 80, '') : (isset($clean['campaignid']) ? Str::limit($clean['campaignid'], 80, '') : null);
        $clean['ad_group_id'] ??= isset($clean['adgroupid']) ? Str::limit($clean['adgroupid'], 80, '') : null;
        $clean['ad_set_id'] ??= isset($clean['adset_id']) ? Str::limit($clean['adset_id'], 80, '') : (isset($clean['adsetid']) ? Str::limit($clean['adsetid'], 80, '') : null);
        $clean['ad_set_name'] ??= isset($clean['adset_name']) ? Str::limit($clean['adset_name'], 180, '') : null;
        $clean['ad_id'] ??= isset($clean['creative']) ? Str::limit($clean['creative'], 80, '') : null;
        $clean['utm_term'] ??= isset($clean['keyword']) ? Str::limit($clean['keyword'], 160, '') : (isset($clean['term']) ? Str::limit($clean['term'], 160, '') : null);

        $isMetaTraffic = ! empty($clean['fbclid'])
            || ! empty($clean['fbc'])
            || ! empty($clean['site_source_name'])
            || preg_match('/facebook|instagram|meta|\A(?:fb|ig|msg|an)\z/i', (string) ($clean['utm_source'] ?? '')) === 1;
        if ($isMetaTraffic) {
            if (($clean['campaign_id'] ?? null) === null) {
                foreach (['utm_id', 'utm_campaign'] as $cKey) {
                    if (isset($clean[$cKey]) && preg_match('/\A\d{8,25}\z/', $clean[$cKey]) === 1) {
                        $clean['campaign_id'] = $clean[$cKey];
                        break;
                    }
                }
            }
            if (($clean['ad_set_id'] ?? null) === null && isset($clean['utm_term']) && preg_match('/\A\d{8,25}\z/', $clean['utm_term']) === 1) {
                $clean['ad_set_id'] = $clean['utm_term'];
            }
            if (($clean['ad_id'] ?? null) === null && isset($clean['utm_content']) && preg_match('/\A\d{8,25}\z/', $clean['utm_content']) === 1) {
                $clean['ad_id'] = $clean['utm_content'];
            }
        } elseif (($clean['campaign_id'] ?? null) === null && isset($clean['utm_id']) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{2,79}\z/', $clean['utm_id']) === 1) {
            $clean['campaign_id'] = $clean['utm_id'];
        }

        $clean = array_filter($clean, fn (?string $v): bool => $v !== null && $v !== '');
        if (! isset($clean['fbc']) && isset($clean['fbclid'])) {
            // Meta counts this in milliseconds since the click was first seen.
            $clean['fbc'] = Str::limit('fb.1.'.now()->getTimestampMs().'.'.$clean['fbclid'], 550, '');
        }

        return $clean;
    }

    /**
     * @param  array<string, string>  $fields
     * @param  array<string, mixed>  $fieldLabels
     * @param  array<string, string>  $map  places already given
     * @return array<string, string>
     */
    public function defaultMapForFields(array $fields, array $fieldLabels = [], array $map = []): array
    {
        $labels = [];
        foreach (array_keys($fields) as $key) {
            $labels[$key] = is_scalar($fieldLabels[$key] ?? null) ? trim((string) $fieldLabels[$key]) : '';
        }

        return IntegrationCatalog::mapFields($labels, $map);
    }

    /**
     * @param  array<string, string>  $fields
     * @param  array<string, string>  $fieldMap
     * @param  array<string, string>  $attribution
     * @return array{
     *   name: string,
     *   phone: ?string,
     *   whatsapp: ?string,
     *   email: ?string,
     *   city: ?string,
     *   company: ?string,
     *   budget: ?string,
     *   service: ?string,
     *   property_type: ?string,
     *   requirements: ?string,
     *   attribution: array<string, string>
     * }
     */
    private function applyFieldMap(array $fields, array $fieldMap, array $attribution, ?string $pageUrl, bool $fromAdForm = false): array
    {
        $fullName = $firstName = $lastName = null;
        $phone = null;
        $whatsapp = null;
        $email = null;
        $city = null;
        $company = null;
        $budget = null;
        $service = null;
        $propertyType = null;
        $notes = [];

        foreach ($fields as $key => $val) {
            if ($val === '') {
                continue;
            }
            $target = $fieldMap[$key] ?? IntegrationCatalog::guessFieldTarget($key);
            // No answer is lost: one that does not fit its field ("10-15 lakhs" as a budget), is longer than the field
            // or is the second one for it stays readable on the lead.
            $put = static function (?string $taken, ?string $value, bool $whole = true) use (&$notes, $key, $val): ?string {
                if ($value === null || ! $whole || ($taken !== null && $taken !== $value)) {
                    $notes[] = $key.': '.$val;
                }

                return $taken ?? $value;
            };
            $text = static fn (?string $taken, int $max): ?string => $put($taken, Str::limit($val, $max, ''), Str::limit($val, $max, '') === $val);
            match ($target) {
                'full_name', 'name' => $fullName = $put($fullName, $val),
                'first_name' => $firstName = $put($firstName, $val),
                'last_name' => $lastName = $put($lastName, $val),
                'phone' => $phone = $put($phone, $this->cleanPhone($val)),
                'whatsapp' => $whatsapp = $put($whatsapp, $this->cleanPhone($val)),
                'email' => $email = $put($email, filter_var(Str::lower($val), FILTER_VALIDATE_EMAIL) ?: null),
                'city' => $city = $text($city, 80),
                'company' => $company = $text($company, 120),
                'budget' => $budget = $put($budget, $this->cleanNumeric($val)),
                'service' => $service = $text($service, 120),
                'property_type' => $propertyType = $text($propertyType, 80),
                // "Yes" says nothing without the question the studio asked in its ad form.
                'message' => $notes[] = $fromAdForm ? $key.': '.$val : $val,
                'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid' => $attribution[$target] = Str::limit($val, 200, ''),
                'custom' => $notes[] = $key.': '.$val,
                default => null,
            };
        }

        if ($phone === null && $whatsapp !== null) {
            $phone = $whatsapp;
        }
        // An ad form may ask for the number in its own words ("Your calling no."): then the answer itself tells.
        foreach ($fromAdForm && ($phone === null || $email === null) ? $fields : [] as $key => $val) {
            if (($fieldMap[$key] ?? 'custom') !== 'custom') {
                continue;
            }
            $number = PhoneDigits::latin($val);
            if ($phone === null && preg_match('/\A\+?[\d ()-]{10,20}\z/', $number) === 1 && strlen((string) preg_replace('/\D/', '', $number)) >= 10) {
                $phone = $this->cleanPhone($val);
            } elseif ($email === null && filter_var(Str::lower($val), FILTER_VALIDATE_EMAIL) !== false) {
                $email = Str::lower($val);
            }
        }
        $fullName ??= trim($firstName.' '.$lastName);
        if ($fullName === '' && $email !== null) {
            $fullName = Str::headline((string) Str::before($email, '@'));
        }
        if ($fullName === '' && $phone !== null) {
            $fullName = 'Enquiry '.$phone;
        }
        if ($pageUrl !== null && ! isset($attribution['landing_page'])) {
            $attribution['landing_page'] = Str::limit($pageUrl, 1200, '');
        }

        $requirements = $notes !== [] ? Str::limit(implode("\n", $notes), 7500, '') : null;

        return [
            'name' => $fullName,
            'phone' => $phone,
            'whatsapp' => $whatsapp,
            'email' => $email,
            'city' => $city,
            'company' => $company,
            'budget' => $budget,
            'service' => $service,
            'property_type' => $propertyType,
            'requirements' => $requirements,
            'attribution' => $attribution,
        ];
    }

    /**
     * @param  array<string, string>  $attribution
     */
    private function resolveLeadSource(string $provider, array $attribution): LeadSource
    {
        if ($provider === 'meta_ads') {
            return LeadSource::Meta;
        }
        if ($provider === 'google_ads') {
            return LeadSource::GoogleAds;
        }

        $utmSource = strtolower($attribution['utm_source'] ?? '');
        $siteSrc = strtolower($attribution['site_source_name'] ?? '');
        if (! empty($attribution['gclid'])
            || ! empty($attribution['gbraid'])
            || ! empty($attribution['wbraid'])
            || ! empty($attribution['gad_source'])
            || ! empty($attribution['gad_campaignid'])
            || str_contains($utmSource, 'google')) {
            return LeadSource::GoogleAds;
        }
        if (str_contains($utmSource, 'instagram') || $utmSource === 'ig' || $siteSrc === 'ig' || str_contains($siteSrc, 'instagram')) {
            return LeadSource::Instagram;
        }
        if (! empty($attribution['fbclid']) || str_contains($utmSource, 'facebook') || $utmSource === 'fb' || in_array($siteSrc, ['fb', 'msg', 'an'], true)) {
            return LeadSource::Facebook;
        }
        if (str_contains($utmSource, 'meta')) {
            return LeadSource::Meta;
        }
        if (str_contains($utmSource, 'whatsapp')) {
            return LeadSource::WhatsApp;
        }

        return LeadSource::OrganicWebsite;
    }

    /**
     * @param  array<string, string>  $attribution
     */
    private function resolveTrafficType(string $provider, array $attribution): string
    {
        if (isset($attribution['is_organic']) && (string) $attribution['is_organic'] !== '') {
            if ((string) $attribution['is_organic'] === '1'
                && empty($attribution['ad_id'])
                && empty($attribution['campaign_id'])
                && empty($attribution['fbclid'])) {
                return 'organic';
            }
            if ((string) $attribution['is_organic'] === '0') {
                return 'paid';
            }
        }

        if ($provider === 'meta_ads') {
            return (! empty($attribution['ad_id'])
                || ! empty($attribution['campaign_id'])
                || ! empty($attribution['ad_set_id'])
                || ! empty($attribution['fbclid'])) ? 'paid' : 'organic';
        }

        if ($provider === 'google_ads'
            || ! empty($attribution['gclid'])
            || ! empty($attribution['gbraid'])
            || ! empty($attribution['wbraid'])
            || ! empty($attribution['gad_source'])
            || ! empty($attribution['gad_campaignid'])
            || ! empty($attribution['fbclid'])) {
            return 'paid';
        }
        $medium = strtolower($attribution['utm_medium'] ?? '');
        if (in_array($medium, ['cpc', 'ppc', 'paid', 'search', 'paid_search', 'paid_social', 'paidsocial', 'cpm', 'display'], true)) {
            return 'paid';
        }

        return 'organic';
    }

    private function cleanPhone(string $raw): ?string
    {
        $cleaned = preg_replace('/[^0-9+]/', '', PhoneDigits::typed(trim($raw))) ?? '';
        $digitsOnly = preg_replace('/\D+/', '', $cleaned) ?? '';
        if (strlen($digitsOnly) < 7 || strlen($digitsOnly) > 15) {
            return null;
        }

        return str_starts_with($cleaned, '+') ? '+'.$digitsOnly : $digitsOnly;
    }

    private function cleanNumeric(string $raw): ?string
    {
        $num = preg_replace('/₹|rs\.?|inr|\/-|[,\s]/iu', '', $raw) ?? '';

        return preg_match('/\A[0-9]{1,10}(?:\.[0-9]{1,2})?\z/', $num) ? $num : null;
    }

    private function validHttpUrl(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }
        $candidate = Str::limit(trim($url), 1200, '');
        if (! filter_var($candidate, FILTER_VALIDATE_URL)) {
            return null;
        }
        $scheme = strtolower((string) parse_url($candidate, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) ? $candidate : null;
    }

    private function extractPath(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }
        $path = parse_url($url, PHP_URL_PATH);

        return is_string($path) && $path !== '' ? Str::limit($path, 180, '') : '/';
    }

    /**
     * Extract non-standard custom query parameters from custom_params JSON and/or landing/page URLs (max 25 keys).
     */
    private function extractCustomUrlParamsJson(?string $rawCustomJson, ?string $landingUrl, ?string $pageUrl): ?string
    {
        $knownKeys = array_flip(array_merge(
            array_map('strtolower', self::ALLOWED_ATTRIBUTION_KEYS),
            ['page_url', 'submitted', 'page', 'per_page', 'tab', 'view', 'sort', 'preview', 's', 'p', 'replytocom', 'ver', 'code', 'state']
        ));
        $custom = [];
        if ($rawCustomJson !== null && $rawCustomJson !== '') {
            $decoded = json_decode($rawCustomJson, true);
            if (is_array($decoded)) {
                foreach ($decoded as $k => $v) {
                    if (is_string($k) && is_scalar($v)) {
                        $custom[$k] = (string) $v;
                    }
                }
            }
        }
        foreach ([$landingUrl, $pageUrl] as $candidateUrl) {
            if (! is_string($candidateUrl) || $candidateUrl === '') {
                continue;
            }
            $qs = (string) parse_url($candidateUrl, PHP_URL_QUERY);
            if ($qs === '') {
                continue;
            }
            parse_str($qs, $parsed);
            foreach ($parsed as $qk => $qv) {
                if (is_string($qk) && is_scalar($qv) && ! isset($custom[$qk])) {
                    $custom[$qk] = (string) $qv;
                }
            }
        }
        $filtered = [];
        foreach ($custom as $rawKey => $rawVal) {
            if (count($filtered) >= 25) {
                break;
            }
            $ck = Str::limit(trim($rawKey), 64, '');
            $cv = Str::limit(trim($rawVal), 200, '');
            $lower = strtolower($ck);
            if ($ck === '' || $cv === '' || isset($knownKeys[$lower]) || preg_match('/\A\{\{?[^}]+\}?\}\z/', $cv) === 1) {
                continue;
            }
            if ($this->isSensitiveKey($lower)) {
                continue;
            }
            $filtered[$ck] = $cv;
        }

        return $filtered === [] ? null : Str::limit(json_encode($filtered, JSON_THROW_ON_ERROR), 2400, '');
    }

    private function isSensitiveKey(string $key): bool
    {
        $lower = strtolower($key);
        foreach (self::SENSITIVE_FIELD_PATTERNS as $pattern) {
            if (str_contains($lower, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function isIgnoredSystemField(string $key, mixed $val): bool
    {
        $lower = strtolower($key);
        if (preg_match('/\A(_wpcf7|_wpnonce|_wp_http_referer|gform_|is_submit_|state_|max_file_size|form_id|post_id|queried_id|referer_title|cs_contact_action|cs_website_url)\b/', $lower)
            || str_ends_with($lower, '_nonce')
            || $lower === 'nonce') {
            return true;
        }
        if ($lower === 'action' && is_scalar($val) && in_array((string) $val, ['wpforms_submit', 'elementor_pro_forms_send_form'], true)) {
            return true;
        }
        if (str_starts_with($lower, 'wpforms[') && ! str_starts_with($lower, 'wpforms[fields]')) {
            return true;
        }

        return false;
    }

    private function looksLikeExcludedSystemForm(string $formId, ?string $pageUrl): bool
    {
        $formHay = strtolower(trim($formId));
        foreach (self::EXCLUDED_FORM_HINTS as $hint) {
            if (preg_match('/(?:^|[\/_#\s-])'.preg_quote($hint, '/').'(?:$|[\/_#\s?-])/', $formHay)) {
                return true;
            }
        }
        if ($pageUrl !== null && trim($pageUrl) !== '') {
            $path = strtolower((string) parse_url($pageUrl, PHP_URL_PATH));
            if (preg_match('#(?:^|/)(login|signin|sign-in|checkout|cart|search|password-reset|forgot-password)(?:/|$)#', $path)) {
                return true;
            }
        }

        return false;
    }

    private function maskedSummary(string $name, ?string $phone, ?string $email): string
    {
        $parts = [];
        if ($name !== '') {
            $parts[] = Str::limit($name, 42, '');
        }
        if ($phone !== null && strlen($phone) >= 4) {
            $parts[] = '••••'.substr($phone, -4);
        }
        if ($email !== null && str_contains($email, '@')) {
            [$local, $domain] = explode('@', $email, 2);
            $parts[] = substr($local, 0, 2).'•••@'.$domain;
        }

        return $parts !== [] ? implode(' · ', $parts) : 'Lead payload';
    }
}
