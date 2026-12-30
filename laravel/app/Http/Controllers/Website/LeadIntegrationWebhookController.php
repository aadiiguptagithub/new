<?php

namespace App\Http\Controllers\Website;

use App\Domain\Entitlements\PlanConflict;
use App\Domain\Integrations\InboundLeadProcessor;
use App\Domain\Integrations\IntegrationCatalog;
use App\Domain\Integrations\IntegrationCredentialVault;
use App\Domain\Integrations\IntegrationPlan;
use App\Domain\Integrations\Jobs\FetchMetaLeadgenJob;
use App\Domain\Integrations\Jobs\PullMetaLeads;
use App\Domain\Integrations\MetaAutoSync;
use App\Domain\Integrations\MetaSyncState;
use App\Http\Controllers\Controller;
use App\Support\QueuePump;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

final class LeadIntegrationWebhookController extends Controller
{
    /** Leads a studio's own website may send in one day. High enough for the biggest campaign; it only stops a script that runs wild. */
    public const DAILY_WEBSITE_LEADS = 10000;

    public function metaVerify(Request $request, string $connection, IntegrationCredentialVault $vault): Response
    {
        $row = $this->findConnectionByPublicId('meta_ads', $connection);
        if ($row === null) {
            return response('Connector not found.', 404, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $query = $request->query();
        $mode = (string) ($query['hub_mode'] ?? $query['hub.mode'] ?? data_get($query, 'hub.mode', ''));
        $token = (string) ($query['hub_verify_token'] ?? $query['hub.verify_token'] ?? data_get($query, 'hub.verify_token', ''));
        $challenge = (string) ($query['hub_challenge'] ?? $query['hub.challenge'] ?? data_get($query, 'hub.challenge', ''));

        $secrets = $vault->decrypt($row->credentials_encrypted);
        $expected = $secrets['verify_token'] ?? '';

        if ($mode !== 'subscribe' || $expected === '' || $token === '' || ! hash_equals($expected, $token)) {
            return response('Forbidden', 403, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        DB::table('integration_connections')
            ->where('tenant_id', $row->tenant_id)
            ->where('id', $row->id)
            ->where('status', '!=', 'needs_attention') // Then the message says what is wrong with the token.
            ->update([
                'last_checked_at' => now(),
                'last_check_status' => 'ok',
                'last_check_message' => 'Meta webhook verification challenge succeeded.',
                'updated_at' => now(),
            ]);
        MetaSyncState::hook((int) $row->id, ['verified' => now()->timestamp]);

        return response($challenge, 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public function metaWebhook(
        Request $request,
        string $connection,
        IntegrationCredentialVault $vault,
        InboundLeadProcessor $processor,
    ): JsonResponse {
        abort_if(strlen($request->getContent()) > 262144, 413);
        $row = $this->findConnectionByPublicId('meta_ads', $connection);
        abort_if($row === null, 404);

        if ($vault->unreadable($row->credentials_encrypted)) {
            // Meta repeats the call for some days, so nothing is lost when the old key comes back.
            MetaAutoSync::tokenRefused($row, IntegrationCredentialVault::UNREADABLE);
            abort(503);
        }
        $secrets = $vault->decrypt($row->credentials_encrypted);
        $appSecret = $secrets['app_secret'] ?? '';
        $signature = (string) $request->header('X-Hub-Signature-256', '');
        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $appSecret);

        if ($appSecret === '' || $signature === '' || ! hash_equals($expected, $signature)) {
            $this->metaRefused($row, $appSecret === '' ? 'no_secret' : 'wrong_secret');
        }
        MetaSyncState::hook((int) $row->id, ['received' => now()->timestamp, 'refused' => null]);
        if (IntegrationPlan::leavesOut((int) $row->tenant_id, 'meta_integration')) {
            // Meta gets a normal answer, or it would switch the whole address off. The leads stay with Meta and are
            // fetched when the plan includes them again.
            return response()->json(['received' => true, 'processed' => 0, 'queued' => 0, 'ignored' => count($request->json('entry') ?? []), 'reason' => 'not_in_plan']);
        }

        $payload = $request->json()->all();
        if (($payload['object'] ?? '') !== 'page' || ! is_array($payload['entry'] ?? null)) {
            return response()->json(['received' => false, 'reason' => 'ignored_object'], 200);
        }

        $settings = json_decode((string) ($row->settings ?? '{}'), true) ?: [];
        $allowedPage = trim((string) ($row->external_account_id ?? $settings['page_id'] ?? ''));
        $allowedForm = trim((string) ($settings['form_id'] ?? ''));
        $configuredPages = is_array($settings['pages'] ?? null) ? $settings['pages'] : [];

        $queued = 0;
        $processed = 0;
        $ignored = 0;

        foreach ($payload['entry'] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $entryPageId = (string) ($entry['id'] ?? '');
            foreach (($entry['changes'] ?? []) as $change) {
                if (! is_array($change) || ($change['field'] ?? '') !== 'leadgen') {
                    continue;
                }
                $val = is_array($change['value'] ?? null) ? $change['value'] : [];
                $pageId = (string) ($val['page_id'] ?? $entryPageId);
                $formId = (string) ($val['form_id'] ?? '');
                $leadgenId = (string) ($val['leadgen_id'] ?? '');

                if ($leadgenId === '') {
                    continue;
                }
                if ($configuredPages !== []) {
                    $pageEntry = $pageId !== '' && isset($configuredPages[$pageId]) && is_array($configuredPages[$pageId])
                        ? $configuredPages[$pageId]
                        : null;
                    $matchesPrimaryPage = $allowedPage !== '' && $pageId === $allowedPage;
                    if ($pageId !== '' && $pageEntry === null && ! $matchesPrimaryPage) {
                        $ignored++;

                        continue;
                    }
                    if ($pageEntry !== null && (! ($pageEntry['enabled'] ?? true) || ! ($pageEntry['auto'] ?? true))) {
                        $ignored++;

                        continue;
                    }
                    if ($formId !== '' && is_array($pageEntry['forms'][$formId] ?? null)) {
                        $formCfg = $pageEntry['forms'][$formId];
                        if (array_key_exists('capture', $formCfg) && ! $formCfg['capture']) {
                            $ignored++;

                            continue;
                        }
                    }
                } elseif ($allowedPage !== '' && $pageId !== $allowedPage) {
                    $ignored++;

                    continue;
                }
                // One saved form ID limits the leads to it, unless the form has its own switch on the page.
                if ($allowedForm !== '' && $formId !== $allowedForm && ! isset($configuredPages[$pageId]['forms'][$formId])) {
                    $ignored++;

                    continue;
                }

                if (is_array($val['field_data'] ?? null) && $val['field_data'] !== []) {
                    try {
                        $processor->ingest(
                            connection: $row,
                            externalEventId: $leadgenId,
                            externalFormId: $formId !== '' ? $formId : 'meta-instant-form',
                            rawFields: PullMetaLeads::answers($val),
                            rawAttribution: array_filter([
                                'external_lead_id' => $leadgenId,
                                'page_id' => $pageId,
                                'form_id' => $formId,
                                'ad_id' => (string) ($val['ad_id'] ?? ''),
                                'ad_set_id' => (string) ($val['adgroup_id'] ?? $val['adset_id'] ?? ''),
                                'campaign_id' => (string) ($val['campaign_id'] ?? ''),
                            ], fn (string $v): bool => $v !== ''),
                            pageUrl: null,
                            consentState: 'granted',
                            isTest: ! empty($val['is_test']),
                            autoCreateMapping: false,
                        );
                    } catch (PlanConflict) {
                        // F-05: Isolate conflict to this single item so remaining entries in a multi-entry Meta batch still process
                        $ignored++;

                        continue;
                    }
                    $processed++;
                } else {
                    $metaArgs = [
                        (int) $row->tenant_id,
                        (int) $row->id,
                        $leadgenId,
                        $formId !== '' ? $formId : 'meta-instant-form',
                        $pageId,
                        array_filter([
                            'ad_id' => (string) ($val['ad_id'] ?? ''),
                            'adset_id' => (string) ($val['adgroup_id'] ?? $val['adset_id'] ?? ''),
                        ]),
                    ];
                    FetchMetaLeadgenJob::dispatch(...$metaArgs);
                    $queued++;
                }
            }
        }

        if ($queued > 0) {
            // Meta gets its answer first; the lead is then saved at once instead of waiting for a cron job.
            QueuePump::afterResponse('integrations');
        }

        return response()->json([
            'received' => true,
            'processed' => $processed,
            'queued' => $queued,
            'ignored' => $ignored,
        ]);
    }

    /**
     * A notification without a valid signature is refused: what it says could be made up. It is still a reason to
     * ask Meta ourselves, with the studio's own token, whether a new lead is there.
     */
    private function metaRefused(object $row, string $why): never
    {
        if ((MetaSyncState::of($row)['hook']['refused'] ?? 0) < now()->timestamp - 60) {
            MetaSyncState::hook((int) $row->id, ['refused' => now()->timestamp, 'why' => $why]);
            MetaAutoSync::soon((int) $row->tenant_id);
        }
        abort(403);
    }

    public function googleLeadWebhook(
        Request $request,
        string $connection,
        IntegrationCredentialVault $vault,
        InboundLeadProcessor $processor,
    ): JsonResponse {
        abort_if(strlen($request->getContent()) > 262144, 413);
        $row = $this->findConnectionByPublicId('google_ads', $connection);
        abort_if($row === null, 404);

        $payload = $request->json()->all();
        $suppliedKey = (string) ($payload['google_key'] ?? '');
        if ($vault->unreadable($row->credentials_encrypted)) {
            MetaAutoSync::tokenRefused($row, IntegrationCredentialVault::UNREADABLE);
            abort(503);
        }
        $secrets = $vault->decrypt($row->credentials_encrypted);
        $expectedKey = $secrets['google_key'] ?? '';

        abort_unless($expectedKey !== '' && $suppliedKey !== '' && hash_equals($expectedKey, $suppliedKey), 403);
        abort_if(IntegrationPlan::leavesOut((int) $row->tenant_id, 'google_integration'), 403, 'The plan of this workspace does not include Google Ads leads.');

        $settings = json_decode((string) ($row->settings ?? '{}'), true) ?: [];
        $allowedForm = trim((string) ($settings['form_id'] ?? ''));
        $incomingForm = trim((string) ($payload['form_id'] ?? ''));

        if ($allowedForm !== '' && $incomingForm !== $allowedForm) {
            abort(403, 'Form ID is not authorized for this Google Ads connector.');
        }

        $leadId = trim((string) ($payload['lead_id'] ?? ''));
        abort_if($leadId === '', 422, 'Missing Google lead_id.');

        $fields = [];
        foreach (($payload['user_column_data'] ?? []) as $col) {
            if (! is_array($col)) {
                continue;
            }
            $colKey = trim((string) ($col['column_id'] ?? $col['column_name'] ?? ''));
            if ($colKey === '') {
                continue;
            }
            $fields[$colKey] = is_scalar($col['string_value'] ?? null) ? (string) $col['string_value'] : '';
        }

        $attribution = array_filter([
            'external_lead_id' => $leadId,
            'gclid' => (string) ($payload['gcl_id'] ?? $payload['gclid'] ?? ''),
            'campaign_id' => isset($payload['campaign_id']) ? (string) $payload['campaign_id'] : '',
            'ad_group_id' => isset($payload['adgroup_id']) ? (string) $payload['adgroup_id'] : '',
            'ad_id' => isset($payload['creative_id']) ? (string) $payload['creative_id'] : '',
            'form_id' => $incomingForm,
        ], fn (string $v): bool => $v !== '');

        try {
            $result = $processor->ingest(
                connection: $row,
                externalEventId: $leadId,
                externalFormId: $incomingForm !== '' ? $incomingForm : 'google-lead-asset',
                rawFields: $fields,
                rawAttribution: $attribution,
                pageUrl: null,
                consentState: 'granted',
                isTest: (bool) ($payload['is_test'] ?? false),
                autoCreateMapping: false,
                suggestedFormName: 'Google Lead Form '.($incomingForm !== '' ? '#'.$incomingForm : ''),
                discoveredStatus: 'creating_leads',
            );
        } catch (PlanConflict $e) {
            return response()->json(['error' => $e->getMessage()], 409);
        }

        return response()->json($result, 200);
    }

    public function captureScript(Request $request, string $siteKey): Response
    {
        $row = $this->findSiteConnectionByKey($siteKey);
        abort_if($row === null, 404);

        $captureUrl = route('public.integrations.site-capture', ['siteKey' => $siteKey]);
        $js = $this->buildSiteCaptureJs($siteKey, $captureUrl);

        return response($js, 200, [
            'Content-Type' => 'application/javascript; charset=UTF-8',
            'Cross-Origin-Resource-Policy' => 'cross-origin',
            'Cache-Control' => 'public, max-age=300, stale-while-revalidate=3600',
        ]);
    }

    public function siteCapturePreflight(Request $request, string $siteKey): Response
    {
        $row = $this->findSiteConnectionByKey($siteKey);
        if ($row === null) {
            return response('', 404);
        }

        $origin = $request->header('Origin');
        $effectiveOrigin = $this->resolveAuthorizedBrowserOrigin($row, $origin, $request->getSchemeAndHttpHost());
        if ($effectiveOrigin === null) {
            return response('', 403);
        }

        return response('', 204, $this->corsHeaders($effectiveOrigin));
    }

    public function siteCaptureSubmit(Request $request, string $siteKey, InboundLeadProcessor $processor): JsonResponse
    {
        abort_if(strlen($request->getContent()) > 131072, 413);
        $row = $this->findSiteConnectionByKey($siteKey);
        abort_if($row === null, 404);

        $origin = $request->header('Origin');
        $effectiveOrigin = $this->resolveAuthorizedBrowserOrigin($row, $origin, $request->getSchemeAndHttpHost());
        if ($effectiveOrigin === null) {
            return response()->json(['error' => 'Origin is not authorized for this website connector.'], 403);
        }

        $cors = $this->corsHeaders($effectiveOrigin);
        if ($row->status !== 'connected') {
            return response()->json(['error' => 'Website connector is paused or disconnected.'], 403, $cors);
        }

        $rawBody = ltrim((string) $request->getContent());
        $textJson = $rawBody !== '' && str_starts_with($rawBody, '{') ? json_decode($rawBody, true) : null;
        $payload = $request->json()->all() ?: (is_array($textJson) ? $textJson : $request->all());

        if (($payload['type'] ?? '') === 'heartbeat') {
            $seenPath = Str::limit(trim((string) ($payload['path'] ?? '/')), 250, '');
            $hbThrottleKey = 'atelier:'.config('app.env').':site-hb:'.$row->id;
            if (Cache::store('database')->add($hbThrottleKey, 1, 300)) {
                DB::table('integration_connections')
                    ->where('tenant_id', $row->tenant_id)
                    ->where('id', $row->id)
                    ->update([
                        'script_last_seen_at' => now(),
                        'script_last_seen_path' => $seenPath !== '' ? $seenPath : '/',
                        'updated_at' => now(),
                    ]);
            }

            return response()->json(['ok' => true], 200, $cors);
        }

        $fields = is_array($payload['fields'] ?? null) ? $payload['fields'] : [];
        $fieldLabels = is_array($payload['field_labels'] ?? null) ? $payload['field_labels'] : [];
        $attribution = is_array($payload['attribution'] ?? null) ? $payload['attribution'] : [];
        $formId = trim((string) ($payload['form_id'] ?? 'website-form'));
        $submissionId = trim((string) ($payload['request_key'] ?? $payload['submission_id'] ?? ''));
        if ($submissionId === '') {
            $submissionId = (string) Str::ulid();
        }
        $fallbackBase = $effectiveOrigin !== 'null' ? $effectiveOrigin : ((string) ($row->external_account_id ?: 'http://localhost'));
        $pageUrl = is_string($payload['page_url'] ?? null) && str_starts_with($payload['page_url'], 'http')
            ? $payload['page_url']
            : (is_string(data_get($payload, 'page.url')) ? (string) data_get($payload, 'page.url') : rtrim($fallbackBase, '/').'/');
        $consent = (string) ($payload['ad_data_consent'] ?? 'unknown');

        $hbThrottleKey = 'atelier:'.config('app.env').':site-hb:'.$row->id;
        if (Cache::store('database')->add($hbThrottleKey, 1, 300)) {
            DB::table('integration_connections')
                ->where('tenant_id', $row->tenant_id)
                ->where('id', $row->id)
                ->update([
                    'script_last_seen_at' => now(),
                    'script_last_seen_path' => Str::limit((string) (parse_url($pageUrl, PHP_URL_PATH) ?: '/'), 250, ''),
                    'updated_at' => now(),
                ]);
        }

        $dailyCapKey = 'atelier:'.config('app.env').':site-capture-day:'.$row->tenant_id;
        if (RateLimiter::tooManyAttempts($dailyCapKey, self::DAILY_WEBSITE_LEADS)) {
            return response()->json(['error' => 'Daily lead capture limit reached for this workspace.'], 429, $cors);
        }

        try {
            $result = $processor->ingest(
                connection: $row,
                externalEventId: $submissionId,
                externalFormId: $formId,
                rawFields: $fields,
                rawAttribution: $attribution,
                pageUrl: $pageUrl,
                consentState: $consent,
                isTest: false,
                autoCreateMapping: true,
                suggestedFormName: is_string($payload['form_title'] ?? null) ? $payload['form_title'] : null,
                discoveredStatus: 'creating_leads',
                fieldLabels: $fieldLabels,
            );
        } catch (PlanConflict $e) {
            return response()->json(['error' => $e->getMessage()], 409, $cors);
        }

        if (! $result['duplicate']) {
            RateLimiter::hit($dailyCapKey, 86400);
        }

        // The same answer for every visitor: a lead ID or "duplicate" would tell a stranger whether this contact is a customer.
        return response()->json([
            'status' => $result['status'],
            'reference' => substr(hash('sha256', 'site-receipt:'.$row->public_id.':'.$submissionId), 0, 12),
        ], 200, $cors);
    }

    public function serverWebhook(
        Request $request,
        string $provider,
        string $connection,
        IntegrationCredentialVault $vault,
        InboundLeadProcessor $processor,
    ): JsonResponse {
        abort_unless(in_array($provider, IntegrationCatalog::SITE_PROVIDERS, true), 404);
        abort_if(strlen($request->getContent()) > 262144, 413);

        $row = $this->findConnectionByPublicId($provider, $connection);
        abort_if($row === null, 404);

        $secrets = $vault->decrypt($row->credentials_encrypted);
        $expectedSecret = $secrets['webhook_secret'] ?? '';
        abort_if($expectedSecret === '', 403);

        $headerKey = trim((string) $request->header('X-Atelier-Webhook-Key', ''));
        if ($headerKey === '' && str_starts_with((string) $request->header('Authorization', ''), 'Bearer ')) {
            $headerKey = trim(substr((string) $request->header('Authorization', ''), 7));
        }
        $signatureHeader = trim((string) $request->header('X-Atelier-Signature', ''));
        $expectedHmac = 'sha256='.hash_hmac('sha256', $request->getContent(), $expectedSecret);

        $verified = ($headerKey !== '' && hash_equals($expectedSecret, $headerKey))
            || ($signatureHeader !== '' && hash_equals($expectedHmac, $signatureHeader));

        abort_unless($verified, 403);

        $payload = $request->json()->all() ?: $request->post();
        $fields = is_array($payload['fields'] ?? null)
            ? $payload['fields']
            : array_diff_key($payload, array_flip(['plugin', 'form_id', 'submission_id', 'request_key', 'attribution', 'ad_data_consent', 'is_test', 'page_url']));

        $attribution = is_array($payload['attribution'] ?? null) ? $payload['attribution'] : [];
        foreach (InboundLeadProcessor::ALLOWED_ATTRIBUTION_KEYS as $attrKey) {
            if (isset($payload[$attrKey]) && is_scalar($payload[$attrKey])) {
                $attribution[$attrKey] = (string) $payload[$attrKey];
            }
        }

        $plugin = is_string($payload['plugin'] ?? null) ? trim($payload['plugin']) : '';
        $formId = trim((string) ($payload['form_id'] ?? ($plugin !== '' ? $plugin.'-form' : 'server-webhook')));
        $submissionId = trim((string) ($payload['submission_id'] ?? $payload['request_key'] ?? ''));
        if ($submissionId === '') {
            $submissionId = (string) Str::ulid();
        }
        $pageUrl = is_string($payload['page_url'] ?? null) ? $payload['page_url'] : ($row->external_account_id ?: null);
        $consent = (string) ($payload['ad_data_consent'] ?? 'unknown');

        try {
            $result = $processor->ingest(
                connection: $row,
                externalEventId: $submissionId,
                externalFormId: $formId,
                rawFields: $fields,
                rawAttribution: $attribution,
                pageUrl: $pageUrl,
                consentState: $consent,
                isTest: (bool) ($payload['is_test'] ?? false),
                autoCreateMapping: true,
                suggestedFormName: $plugin !== '' ? strtoupper($plugin).' · '.$formId : 'Webhook · '.$formId,
                discoveredStatus: 'creating_leads',
            );
        } catch (PlanConflict $e) {
            return response()->json(['error' => $e->getMessage()], 409);
        }

        return response()->json($result, 200);
    }

    private function findConnectionByPublicId(string $provider, string $publicId): ?object
    {
        return $this->unlessOnHold(DB::table('integration_connections')
            ->join('tenants', 'tenants.id', '=', 'integration_connections.tenant_id')
            ->where('tenants.status', 'active')
            ->where('integration_connections.provider', $provider)
            ->where('integration_connections.public_id', $publicId)
            ->first(['integration_connections.*']));
    }

    private function findSiteConnectionByKey(string $siteKey): ?object
    {
        return $this->unlessOnHold(DB::table('integration_connections')
            ->join('tenants', 'tenants.id', '=', 'integration_connections.tenant_id')
            ->where('tenants.status', 'active')
            ->where('integration_connections.site_key', $siteKey)
            ->whereIn('integration_connections.provider', IntegrationCatalog::SITE_PROVIDERS)
            ->first(['integration_connections.*']));
    }

    /** A company whose subscription is on hold receives no leads. One whose plan has ended still does: see IntegrationPlan::onHold(). */
    private function unlessOnHold(?object $connection): ?object
    {
        return $connection !== null && IntegrationPlan::onHold((int) $connection->tenant_id) ? null : $connection;
    }

    private function resolveAuthorizedBrowserOrigin(object $connection, ?string $origin, string $selfOrigin): ?string
    {
        if ($origin === null) {
            return null;
        }
        if ($origin === 'null' && app()->environment('local')) {
            return 'null';
        }
        $canonical = $this->canonicalOrigin($origin);
        if ($canonical !== null && $this->isOriginAllowedForSite($connection, $canonical, $selfOrigin)) {
            return $canonical;
        }

        return null;
    }

    private function canonicalOrigin(string $origin): ?string
    {
        $trimmed = trim($origin);
        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($trimmed, PHP_URL_HOST));
        $port = parse_url($trimmed, PHP_URL_PORT);
        if ($host === '' || ! in_array($scheme, ['https', 'http'], true)) {
            return null;
        }
        if (parse_url($trimmed, PHP_URL_USER) !== null || parse_url($trimmed, PHP_URL_PASS) !== null) {
            return null;
        }
        $path = parse_url($trimmed, PHP_URL_PATH);
        if ($path !== null && $path !== '') {
            return null;
        }
        if (parse_url($trimmed, PHP_URL_QUERY) !== null || parse_url($trimmed, PHP_URL_FRAGMENT) !== null) {
            return null;
        }

        return $scheme.'://'.$host.($port ? ':'.$port : '');
    }

    private function isOriginAllowedForSite(object $connection, string $origin, string $selfOrigin): bool
    {
        if ($origin === $selfOrigin) {
            return true;
        }
        $originHost = strtolower((string) parse_url($origin, PHP_URL_HOST));
        $originScheme = strtolower((string) parse_url($origin, PHP_URL_SCHEME));
        $originPort = parse_url($origin, PHP_URL_PORT);
        if ($originHost === '' || ! in_array($originScheme, ['https', 'http'], true)) {
            return false;
        }
        if (app()->environment('production') && $originScheme !== 'https') {
            return false;
        }

        $bareOriginHost = (string) preg_replace('/\Awww\./i', '', $originHost);
        $isLocalDevHost = static fn (string $h): bool => in_array($h, ['localhost', '127.0.0.1'], true) || str_ends_with($h, '.atelier.test');
        $sharedPlatformSuffixes = ['myshopify.com', 'shopify.com', 'wixsite.com', 'wordpress.com', 'github.io', 'vercel.app', 'netlify.app', 'pages.dev', 'co.in', 'org.in', 'ac.in', 'co.uk'];

        $settings = json_decode((string) ($connection->settings ?? '{}'), true) ?: [];
        $candidates = array_filter([
            (string) ($connection->external_account_id ?? ''),
            ...(is_array($settings['aliases'] ?? null) ? $settings['aliases'] : []),
        ]);

        foreach ($candidates as $candidate) {
            $trimmed = trim((string) $candidate);
            if ($trimmed === '') {
                continue;
            }
            $normalized = str_contains($trimmed, '://') ? $trimmed : 'https://'.$trimmed;
            $allowedHost = strtolower((string) parse_url($normalized, PHP_URL_HOST));
            $allowedPort = parse_url($normalized, PHP_URL_PORT);
            if ($allowedHost === '') {
                continue;
            }
            if ($allowedPort !== null) {
                if ($originPort !== $allowedPort) {
                    continue;
                }
            } elseif ($originPort !== null && ! (($originScheme === 'https' && $originPort === 443) || ($originScheme === 'http' && $originPort === 80))) {
                continue;
            }
            $bareAllowedHost = (string) preg_replace('/\Awww\./i', '', $allowedHost);
            if ($bareOriginHost === $bareAllowedHost) {
                return true;
            }
            if (! in_array($bareAllowedHost, $sharedPlatformSuffixes, true)
                && substr_count($bareAllowedHost, '.') >= 1
                && str_ends_with($bareOriginHost, '.'.$bareAllowedHost)) {
                return true;
            }
            if (app()->environment('local') && $isLocalDevHost($bareAllowedHost) && $isLocalDevHost($bareOriginHost)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string>
     */
    private function corsHeaders(string $origin): array
    {
        return [
            'Access-Control-Allow-Origin' => $origin,
            'Access-Control-Allow-Methods' => 'POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type, Accept',
            'Access-Control-Max-Age' => '600',
            'Vary' => 'Origin',
        ];
    }

    private function buildSiteCaptureJs(string $siteKey, string $captureUrl): string
    {
        $endpointJson = json_encode($captureUrl, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $siteKeyJson = json_encode($siteKey, JSON_THROW_ON_ERROR);

        return <<<JS
(function(){
  "use strict";
  var FALLBACK_ENDPOINT = {$endpointJson};
  var csSrc = document.currentScript && document.currentScript.src ? document.currentScript.src : "";
  var ENDPOINT = FALLBACK_ENDPOINT;
  if (csSrc) {
    try {
      var u = new URL(csSrc, window.location.href);
      ENDPOINT = u.origin + u.pathname.replace(/\/capture\/([^/]+)\/forms\.js$/, "/lead-capture/$1");
    } catch (e) {}
  }
  var SITE_KEY = {$siteKeyJson};
  var STORAGE_KEY = "abq_attr_" + SITE_KEY;
  var ALLOWED = ["utm_source","utm_medium","utm_campaign","utm_term","utm_content","utm_id","gclid","gbraid","wbraid","dclid","msclkid","ttclid","li_fat_id","fbclid","gad_source","gad_campaignid","campaign_id","campaignid","campaign_name","ad_group_id","adgroupid","adgroupname","ad_set_id","adset_id","adsetid","ad_set_name","adset_name","ad_id","ad_name","creative","keyword","term","matchtype","network","device","devicemodel","target","placement","site_source_name","extension"];
  var IGNORE_QUERY = /^(?:_token|csrf|nonce|password|passwd|secret|token|code|state|page|per_page|tab|view|sort|submitted|preview|s|p|replytocom|ver)$/i;
  var SKIP_RE = /(?:^|[\s/_#-])(login|signin|sign-in|search|cart|checkout|password-reset|forgot-password)(?:$|[\s/_#?-])/i;

  function readCookie(name) {
    var m = document.cookie.match(new RegExp("(?:^|; )" + name.replace(/[.*+?^\${}()|[\\]\\\\]/g, "\\\\$&") + "=([^;]*)"));
    return m ? decodeURIComponent(m[1]) : "";
  }

  function isUnexpandedMacro(val) {
    return /^\{\{?[^}]+\}?\}$/.test(val);
  }

  function captureAttribution() {
    var saved = {};
    try { saved = JSON.parse(localStorage.getItem(STORAGE_KEY) || "{}") || {}; } catch (e) {}
    if (saved._exp && Date.now() > saved._exp) saved = {};
    var params = new URLSearchParams(window.location.search || "");
    var allowedSet = {};
    for (var i = 0; i < ALLOWED.length; i++) {
      var k = ALLOWED[i];
      allowedSet[k.toLowerCase()] = true;
      var v = params.get(k);
      if (v && !isUnexpandedMacro(v.trim())) {
        var maxLen = /clid|braid|fbc|fbp/i.test(k) ? 500 : 200;
        saved[k] = v.trim().slice(0, maxLen);
      }
    }
    var customParams = {};
    if (saved.custom_params) {
      try { customParams = JSON.parse(saved.custom_params) || {}; } catch (e) {}
    }
    var customCount = Object.keys(customParams).length;
    params.forEach(function (val, key) {
      var cleanKey = (key || "").trim();
      var cleanVal = (val || "").trim();
      if (!cleanKey || !cleanVal || isUnexpandedMacro(cleanVal)) return;
      if (allowedSet[cleanKey.toLowerCase()] || IGNORE_QUERY.test(cleanKey) || /password|secret|token|nonce|csrf/i.test(cleanKey)) return;
      if (customCount < 25 || Object.prototype.hasOwnProperty.call(customParams, cleanKey)) {
        if (!Object.prototype.hasOwnProperty.call(customParams, cleanKey)) customCount++;
        customParams[cleanKey.slice(0, 64)] = cleanVal.slice(0, 200);
      }
    });
    if (Object.keys(customParams).length > 0) {
      saved.custom_params = JSON.stringify(customParams).slice(0, 2400);
    }
    if (!saved.landing_page) saved.landing_page = window.location.href.indexOf("http") === 0 ? window.location.href.slice(0, 1200) : (window.location.origin + window.location.pathname);
    if (!saved.referrer && document.referrer) saved.referrer = document.referrer.slice(0, 1200);
    var fbc = readCookie("_fbc");
    var fbp = readCookie("_fbp");
    if (fbc) saved.fbc = fbc.slice(0, 550);
    else if (saved.fbclid && !saved.fbc) saved.fbc = ("fb.1." + Date.now() + "." + saved.fbclid).slice(0, 550);
    if (fbp) saved.fbp = fbp.slice(0, 240);
    saved._exp = Date.now() + 7776000000;
    try { localStorage.setItem(STORAGE_KEY, JSON.stringify(saved)); } catch (e) {}
    return saved;
  }

  function send(payload) {
    var body = JSON.stringify(payload);
    try {
      fetch(ENDPOINT, {
        method: "POST",
        mode: "cors",
        keepalive: true,
        headers: { "Content-Type": "text/plain;charset=UTF-8" },
        body: body
      }).catch(function(){
        if (navigator.sendBeacon) {
          try { navigator.sendBeacon(ENDPOINT, new Blob([body], { type: "text/plain;charset=UTF-8" })); } catch (e2) {}
        }
      });
    } catch (e) {
      if (navigator.sendBeacon) {
        try { navigator.sendBeacon(ENDPOINT, new Blob([body], { type: "text/plain;charset=UTF-8" })); } catch (e3) {}
      }
    }
  }

  var attr = captureAttribution();
  send({ type: "heartbeat", path: window.location.pathname || "/" });

  function labelForControl(form, el) {
    if (!el) return "";
    var id = el.id;
    if (id) {
      var byFor = form.querySelector('label[for="' + id.replace(/"/g, '\\"') + '"]');
      if (byFor && byFor.textContent) return byFor.textContent.trim().slice(0, 80);
    }
    var parentLbl = el.closest ? el.closest("label") : null;
    if (parentLbl && parentLbl.textContent) return parentLbl.textContent.trim().slice(0, 80);
    var wrap = el.closest ? el.closest(".wpforms-field, .gfield, .elementor-field-group") : null;
    var wrapLbl = wrap ? wrap.querySelector("label, .gfield_label") : null;
    if (wrapLbl && wrapLbl.textContent) return wrapLbl.textContent.trim().slice(0, 80);
    var nearLbl = el.parentElement ? el.parentElement.querySelector("label") : null;
    if (!nearLbl && el.parentElement && el.parentElement.parentElement) {
      nearLbl = el.parentElement.parentElement.querySelector("label");
    }
    if (nearLbl && nearLbl.textContent) return nearLbl.textContent.trim().slice(0, 80);
    return (el.getAttribute("aria-label") || el.getAttribute("placeholder") || el.type || "").slice(0, 80);
  }

  document.addEventListener("submit", function(ev) {
    var form = ev.target;
    if (!form || form.tagName !== "FORM" || form.hasAttribute("data-abq-ignore")) return;
    var action = (form.getAttribute("action") || "") + " " + (form.id || "") + " " + (form.className || "");
    if (SKIP_RE.test(action) || form.querySelector('input[type="password"]')) return;
    var fd = new FormData(form);
    var fields = {};
    var labels = {};
    var count = 0;
    fd.forEach(function(val, key) {
      if (count >= 35 || typeof val !== "string" || !key) return;
      if (/password|token|csrf|nonce|captcha|card|cvv|^cs_contact_action$|^cs_website_url$|^_wpcf7|^_wpnonce|^_wp_http_referer|^gform_|^is_submit_|^state_/i.test(key)) return;
      if (key === "action" && (val === "wpforms_submit" || val === "elementor_pro_forms_send_form")) return;
      if (/^wpforms\[(?!fields)/i.test(key)) return;
      fields[key] = val.slice(0, 1200);
      var ctrl = form.elements ? form.elements[key] : null;
      if (ctrl && ctrl.nodeType !== 1 && ctrl[0]) ctrl = ctrl[0];
      var hint = labelForControl(form, ctrl);
      if (hint) labels[key] = hint;
      count++;
    });
    if (form.querySelectorAll) {
      var unnamed = form.querySelectorAll("input:not([name]), select:not([name]), textarea:not([name])");
      for (var u = 0; u < unnamed.length && count < 35; u++) {
        var el = unnamed[u];
        var t = (el.type || "").toLowerCase();
        if (t === "submit" || t === "button" || t === "reset" || t === "image" || t === "file" || t === "password") continue;
        if ((t === "checkbox" || t === "radio") && !el.checked) continue;
        var valStr = (el.value || "").trim();
        if (!valStr) continue;
        var hintU = labelForControl(form, el);
        var cleanSlug = (el.id || hintU || ("field_" + u)).replace(/[^a-zA-Z0-9]+/g, "_").replace(/^_+|_+$/g, "").slice(0, 60);
        var fallbackKey = cleanSlug || ("field_" + u);
        if (!fields[fallbackKey]) {
          fields[fallbackKey] = valStr.slice(0, 1200);
          if (hintU) labels[fallbackKey] = hintU;
          count++;
        }
      }
    }
    if (!count) return;
    var formId = form.getAttribute("data-abq-form") || form.id || form.getAttribute("name") || (window.location.pathname || "/").replace(/[^a-zA-Z0-9/_-]/g, "") || "contact-form";
    var pageHref = window.location.href.indexOf("http") === 0 ? window.location.href : (window.location.origin + window.location.pathname);
    send({
      request_key: SITE_KEY + "-" + Date.now() + "-" + Math.random().toString(36).slice(2, 9),
      form_id: formId,
      page_url: pageHref.slice(0, 1200),
      fields: fields,
      field_labels: labels,
      attribution: attr,
      ad_data_consent: form.querySelector('[name*="consent"]:checked') ? "granted" : "unknown"
    });
  }, true);

  window.AtelierCapture = {
    sendLead: function(customFields, customFormId) {
      if (!customFields || typeof customFields !== "object") return;
      send({
        request_key: SITE_KEY + "-" + Date.now() + "-" + Math.random().toString(36).slice(2, 9),
        form_id: customFormId || "custom-js-form",
        page_url: window.location.href.slice(0, 1200),
        fields: customFields,
        attribution: attr,
        ad_data_consent: "granted"
      });
    }
  };
})();
JS;
    }
}
