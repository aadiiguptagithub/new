<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Ai\AiConnectionStore;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadWork;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Integrations\ConversionOutbox;
use App\Domain\Integrations\InboundLeadProcessor;
use App\Domain\Integrations\IntegrationCatalog;
use App\Domain\Integrations\IntegrationCredentialVault;
use App\Domain\Integrations\IntegrationPlan;
use App\Domain\Integrations\Jobs\PullMetaLeads;
use App\Domain\Integrations\MetaAssets;
use App\Domain\Integrations\MetaAutoSync;
use App\Domain\Integrations\MetaChecklist;
use App\Domain\Integrations\MetaForms;
use App\Domain\Integrations\MetaGraph;
use App\Domain\Integrations\MetaPages;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Support\QueuePump;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class LeadIntegrationsController extends Controller
{
    public function index(Request $request, TenantContext $context, LeadForms $forms): View
    {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();
        $metaPlanIncluded = $this->hasMetaPlanEntitlement($tenantId);
        $googlePlanIncluded = $this->hasGooglePlanEntitlement($tenantId);
        $allowedProviders = $this->allowedProvidersForFlags($metaPlanIncluded, $googlePlanIncluded);
        $catalog = array_filter(
            IntegrationCatalog::all(),
            fn (string $key): bool => in_array($key, $allowedProviders, true),
            ARRAY_FILTER_USE_KEY
        );

        $connections = DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->whereIn('provider', $allowedProviders)
            ->orderBy('id')
            ->get();

        $byProvider = $connections->groupBy('provider');
        $lastSent = DB::table('integration_conversion_deliveries')->where('tenant_id', $tenantId)->where('is_test', false)->where('status', 'sent')
            ->groupBy('provider')->selectRaw('provider, MAX(sent_at) AS at')->pluck('at', 'provider');
        $connectedCount = 0;
        $attentionCount = 0;
        $latestLeadUtc = null;

        $cards = [];
        foreach ($catalog as $providerKey => $meta) {
            $providerConns = $byProvider->get($providerKey, collect());
            $hasConnected = $providerConns->contains(fn ($c) => $c->status === 'connected');
            $hasAttention = $providerConns->contains(fn ($c) => $c->status === 'needs_attention');
            $hasPaused = $providerConns->contains(fn ($c) => $c->status === 'paused');

            $status = match (true) {
                $hasAttention => 'needs_attention',
                $hasConnected => 'connected',
                $hasPaused => 'paused',
                default => 'not_configured',
            };

            if ($status === 'connected') {
                $connectedCount++;
            }
            if ($status === 'needs_attention') {
                $attentionCount++;
            }

            $maxReceived = $providerConns->max('last_received_at');
            $maxSeen = $providerConns->max('script_last_seen_at');
            if ($maxReceived !== null && ($latestLeadUtc === null || $maxReceived > $latestLeadUtc)) {
                $latestLeadUtc = (string) $maxReceived;
            }

            $totalLeads = (int) $providerConns->sum('leads_count');
            $activityLabel = 'No activity yet';
            if ($maxReceived !== null) {
                $activityLabel = 'Last lead '.CarbonImmutable::parse((string) $maxReceived, 'UTC')->diffForHumans();
            } elseif (isset($lastSent[$providerKey])) {
                $activityLabel = 'Last event '.CarbonImmutable::parse((string) $lastSent[$providerKey], 'UTC')->diffForHumans();
            } elseif ($maxSeen !== null) {
                $activityLabel = 'Seen on site '.CarbonImmutable::parse((string) $maxSeen, 'UTC')->diffForHumans();
            } elseif ($totalLeads > 0) {
                $activityLabel = $totalLeads.' '.Str::plural('lead', $totalLeads);
            }

            $cards[] = $meta + [
                'status' => $status,
                'status_label' => match ($status) {
                    'connected' => 'Connected',
                    'paused' => 'Paused',
                    'needs_attention' => 'Needs attention',
                    default => 'Not set up',
                },
                // One honest line: whether leads really come in, or what is missing.
                'note' => $status === 'not_configured' ? null : app(MetaChecklist::class)->for($providerConns->first())['headline'] ?? null,
                'connections_count' => $providerConns->count(),
                'leads_count' => $totalLeads,
                'activity_label' => $activityLabel,
            ];
        }

        $publishedWidgets = $forms->owned()
            ->where('form.kind', 'lead')
            ->orderBy('version.title')
            ->limit(12)
            ->get();

        $deliveryStatusFilter = (string) $request->query('delivery_status', 'all');
        // The latest sixty are found by their ids first: sorting whole receipts, each with its payload, took a quarter of a second.
        $latestReceipts = DB::table('integration_webhook_receipts')
            ->where('tenant_id', $tenantId)
            ->whereIn('provider', $allowedProviders)
            ->when($deliveryStatusFilter !== 'all', fn ($q) => $q->where('status', $deliveryStatusFilter))
            ->orderByDesc('id')
            ->limit(60)
            ->pluck('id');
        $inboundDeliveries = DB::table('integration_webhook_receipts as r')
            ->join('integration_connections as c', function ($join): void {
                $join->on('c.id', '=', 'r.connection_id')->on('c.tenant_id', '=', 'r.tenant_id');
            })
            ->leftJoin('integration_form_mappings as fm', function ($join): void {
                $join->on('fm.id', '=', 'r.form_mapping_id')->on('fm.tenant_id', '=', 'r.tenant_id');
            })
            ->leftJoin('leads as l', function ($join): void {
                $join->on('l.id', '=', 'r.lead_id')->on('l.tenant_id', '=', 'r.tenant_id');
            })
            ->where('r.tenant_id', $tenantId)
            ->whereIn('r.id', $latestReceipts)
            ->orderByDesc('r.id')
            ->get([
                'r.public_id',
                'r.provider',
                'r.external_event_id',
                'fm.external_form_id as external_form_id',
                'r.is_test',
                'r.status',
                'r.page_url',
                'r.summary',
                'r.payload_snapshot',
                'r.attribution',
                'r.error_message',
                'r.received_at',
                'c.name as connection_name',
                'l.public_id as lead_public_id',
                'l.url_reference as lead_url_reference',
                'l.name as lead_name',
            ]);

        $outboundDeliveries = DB::table('integration_conversion_deliveries as d')
            ->join('integration_connections as c', function ($join): void {
                $join->on('c.id', '=', 'd.connection_id')->on('c.tenant_id', '=', 'd.tenant_id');
            })
            ->leftJoin('leads as l', function ($join): void {
                $join->on('l.id', '=', 'd.lead_id')->on('l.tenant_id', '=', 'd.tenant_id');
            })
            ->where('d.tenant_id', $tenantId)
            ->whereIn('c.provider', $allowedProviders)
            ->orderByDesc('d.id')
            ->limit(40)
            ->get([
                'd.public_id',
                'd.provider',
                'd.stage_name',
                'd.destination_action',
                'd.consent_state',
                'd.is_test',
                'd.status',
                'd.attempts',
                'd.diagnostics',
                'd.payload_preview',
                'd.occurred_at',
                'c.public_id as connection_public_id',
                'c.name as connection_name',
                'l.url_reference as lead_url_reference',
                'l.public_id as lead_public_id',
                'l.name as lead_name',
            ]);

        return view('workspace.integrations.index', [
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'cards' => $cards,
            'connectedCount' => $connectedCount,
            'availableCount' => count($cards),
            'attentionCount' => $attentionCount,
            'lastLeadHuman' => $latestLeadUtc !== null
                ? CarbonImmutable::parse($latestLeadUtc, 'UTC')->diffForHumans()
                : 'No leads yet',
            'publishedWidgets' => $publishedWidgets,
            'inboundDeliveries' => $inboundDeliveries,
            'outboundDeliveries' => $outboundDeliveries,
            'deliveryStatusFilter' => $deliveryStatusFilter,
            'showDeliveries' => $request->query('tab') === 'deliveries',
            'metaPlanIncluded' => $metaPlanIncluded,
            'googlePlanIncluded' => $googlePlanIncluded,
        ]);
    }

    public function setupLab(Request $request, TenantContext $context): View
    {
        Gate::authorize(Permission::ManageCompany->value);

        $metaPlanIncluded = $this->hasMetaPlanEntitlement($context->id());
        $googlePlanIncluded = $this->hasGooglePlanEntitlement($context->id());
        $labProviders = array_values(array_filter(
            IntegrationCatalog::labProviders(),
            function (array $item) use ($metaPlanIncluded, $googlePlanIncluded): bool {
                $id = (string) ($item['id'] ?? '');
                if (in_array($id, ['metaLead', 'metaCapi'], true) && ! $metaPlanIncluded) {
                    return false;
                }
                if (in_array($id, ['googleLead', 'googleConv'], true) && ! $googlePlanIncluded) {
                    return false;
                }

                return true;
            }
        ));

        $meta = $metaPlanIncluded ? DB::table('integration_connections')->where('tenant_id', $context->id())
            ->whereIn('provider', ['meta_ads', 'meta_capi'])->orderByDesc('id')->get()->keyBy('provider') : collect();
        $lead = $meta->get('meta_ads');

        return view('workspace.integrations.setup-lab', [
            'checklists' => array_filter([
                'metaLead' => $lead ? app(MetaChecklist::class)->for($lead) : null,
                'metaCapi' => $meta->has('meta_capi') ? app(MetaChecklist::class)->for($meta->get('meta_capi')) : null,
            ]),
            'metaWebhookUrl' => $lead ? route('public.integrations.meta.verify', ['connection' => $lead->public_id]) : null,
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'formsHostUrl' => Str::beforeLast(route('public.widget.show', ['form' => 'SAMPLE']), '/widget/SAMPLE'),
            'oauthCallbackUrl' => route('workspace.integrations.google.oauth.callback'),
            'metaPlanIncluded' => $metaPlanIncluded,
            'googlePlanIncluded' => $googlePlanIncluded,
            'labProviders' => $labProviders,
        ]);
    }

    public function show(
        Request $request,
        string $provider,
        TenantContext $context,
        IntegrationCredentialVault $vault,
        LeadDirectory $leads,
        LeadWork $work,
    ): JsonResponse|View|RedirectResponse {
        Gate::authorize(Permission::ManageCompany->value);
        $meta = IntegrationCatalog::find($provider);
        abort_if($meta === null, 404);

        $tenantId = $context->id();
        if ($blocked = $this->ensureProviderAllowedOnPlan($tenantId, $provider)) {
            return $blocked;
        }
        $connections = DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->where('provider', $provider)
            ->orderBy('id')
            ->get();

        $metaPlanIncluded = $this->hasMetaPlanEntitlement($tenantId);
        $googlePlanIncluded = $this->hasGooglePlanEntitlement($tenantId);
        $isPlanLocked = (in_array($provider, ['meta_ads', 'meta_capi'], true) && ! $metaPlanIncluded)
            || (in_array($provider, ['google_ads', 'google_oci'], true) && ! $googlePlanIncluded);

        $selectedPublicId = (string) $request->query('connection', '');
        $activeConnection = $selectedPublicId !== ''
            ? $connections->firstWhere('public_id', $selectedPublicId)
            : $connections->first();

        if ($activeConnection === null && ! $isPlanLocked && ! in_array($provider, IntegrationCatalog::SITE_PROVIDERS, true)) {
            $activeConnection = $this->ensureSingletonConnection($tenantId, $provider, $meta, $vault, (int) $request->user()->id);
            $connections = collect([$activeConnection]);
        }

        if ($provider === 'meta_ads' && $request->header('X-Meta-Ping') === '1') {
            abort_unless($activeConnection && $metaPlanIncluded, 403);
            $latest = DB::table('integration_webhook_receipts')->where('tenant_id', $tenantId)
                ->where('connection_id', $activeConnection->id)->max('id');
            $progress = [];
            foreach (array_keys(json_decode($activeConnection->settings ?? '{}', true)['pages'] ?? []) as $id) {
                $progress[$id] = PullMetaLeads::progress(PullMetaLeads::key($activeConnection, (string) $id));
            }
            MetaAutoSync::soon($tenantId);

            return response()->json(['latest' => (string) ($latest ?? ''), 'pages' => $progress])->header('Cache-Control', 'no-store');
        }

        $activeSettings = $activeConnection !== null
            ? (json_decode((string) ($activeConnection->settings ?? '{}'), true) ?: [])
            : [];
        $activeSecrets = $activeConnection !== null
            ? $vault->decrypt($activeConnection->credentials_encrypted)
            : [];
        $maskedSecrets = $vault->maskedSummary($activeSecrets);

        $formMappings = collect();
        $receiptsByForm = collect();
        $recentReceipts = collect();
        $conversionDeliveries = collect();
        $conversionStats = ['sent' => 0, 'waiting' => 0, 'rejected' => 0, 'skipped' => 0];

        if ($activeConnection !== null) {
            $formMappings = DB::table('integration_form_mappings')
                ->where('tenant_id', $tenantId)
                ->where('connection_id', $activeConnection->id)
                ->orderByDesc('id')
                ->get();

            $recentReceipts = DB::table('integration_webhook_receipts as r')
                ->leftJoin('leads as l', function ($join): void {
                    $join->on('l.id', '=', 'r.lead_id')->on('l.tenant_id', '=', 'r.tenant_id');
                })
                ->where('r.tenant_id', $tenantId)
                ->where('r.connection_id', $activeConnection->id)
                ->orderByDesc('r.id')
                ->limit(100)
                ->get([
                    'r.*',
                    'l.public_id as lead_public_id',
                    'l.url_reference as lead_url_reference',
                    'l.name as lead_name',
                ]);

            $receiptsByForm = $recentReceipts->whereNotNull('form_mapping_id')->groupBy('form_mapping_id');

            if ($meta['direction'] === 'outbound') {
                $thirtyDaysAgo = now()->subDays(30);
                $rawStats = DB::table('integration_conversion_deliveries')
                    ->where('tenant_id', $tenantId)
                    ->where('connection_id', $activeConnection->id)
                    ->where('occurred_at', '>=', $thirtyDaysAgo)
                    ->selectRaw("
                        COALESCE(SUM(status IN ('sent', 'validated')), 0) AS sent_count,
                        COALESCE(SUM(status = 'waiting'), 0) AS waiting_count,
                        COALESCE(SUM(status = 'rejected'), 0) AS rejected_count,
                        COALESCE(SUM(status = 'skipped'), 0) AS skipped_count
                    ")
                    ->first();

                $conversionStats = [
                    'sent' => (int) ($rawStats->sent_count ?? 0),
                    'waiting' => (int) ($rawStats->waiting_count ?? 0),
                    'rejected' => (int) ($rawStats->rejected_count ?? 0),
                    'skipped' => (int) ($rawStats->skipped_count ?? 0),
                ];

                $conversionDeliveries = DB::table('integration_conversion_deliveries as d')
                    ->leftJoin('leads as l', function ($join): void {
                        $join->on('l.id', '=', 'd.lead_id')->on('l.tenant_id', '=', 'd.tenant_id');
                    })
                    ->where('d.tenant_id', $tenantId)
                    ->where('d.connection_id', $activeConnection->id)
                    ->orderByDesc('d.id')
                    ->limit(50)
                    ->get([
                        'd.*',
                        'l.public_id as lead_public_id',
                        'l.url_reference as lead_url_reference',
                        'l.name as lead_name',
                    ]);
            }
        }

        $statuses = $leads->statuses()->orderBy('position')->get(['public_id', 'name', 'stage']);
        $members = $work->members()->orderBy('user.name')->limit(100)->get();

        $endpoints = $this->buildEndpointsForConnection($provider, $activeConnection, $activeSecrets);
        $googleChecklist = $provider === 'google_oci'
            ? $this->evaluateGoogleChecklist($activeConnection, $activeSettings, $maskedSecrets)
            : null;

        return view('workspace.integrations.show', [
            'metaChecklist' => $activeConnection === null ? null : app(MetaChecklist::class)->for($activeConnection),
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'provider' => $provider,
            'meta' => $meta,
            'connections' => $connections,
            'activeConnection' => $activeConnection,
            'settings' => $activeSettings,
            'maskedSecrets' => $maskedSecrets,
            'endpoints' => $endpoints,
            'formMappings' => $formMappings,
            'receiptsByForm' => $receiptsByForm,
            'recentReceipts' => $recentReceipts,
            'conversionDeliveries' => $conversionDeliveries,
            'conversionStats' => $conversionStats,
            'statuses' => $statuses,
            'members' => $members,
            'googleChecklist' => $googleChecklist,
            'metaPlanIncluded' => $this->hasMetaPlanEntitlement($tenantId),
            'googlePlanIncluded' => $this->hasGooglePlanEntitlement($tenantId),
            'crmFieldTargets' => IntegrationCatalog::CRM_FIELD_TARGETS,
        ]);
    }

    public function storeSite(
        Request $request,
        string $provider,
        TenantContext $context,
        IntegrationCredentialVault $vault,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCompany->value);
        abort_unless(in_array($provider, IntegrationCatalog::SITE_PROVIDERS, true), 404);
        $meta = IntegrationCatalog::find($provider);
        abort_if($meta === null, 404);

        $input = $request->validate([
            'origin' => ['required', 'string', 'max:200'],
            'name' => ['nullable', 'string', 'max:120'],
            'aliases' => ['nullable', 'string', 'max:1000'],
            'plugin' => ['nullable', Rule::in(array_keys(IntegrationCatalog::WORDPRESS_PLUGINS))],
            'default_assignee' => ['nullable', 'ulid'],
        ]);

        $cleanOrigin = $this->normalizeOrigin($input['origin']);
        $aliasList = $this->parseAliasOrigins($input['aliases'] ?? '');
        $hostLabel = (string) parse_url($cleanOrigin, PHP_URL_HOST);
        $siteName = trim((string) ($input['name'] ?? '')) !== ''
            ? trim((string) $input['name'])
            : ($meta['name'].' · '.$hostLabel);

        $tenantId = $context->id();
        if (DB::table('integration_connections')->where('tenant_id', $tenantId)->where('provider', $provider)->count() >= 25) {
            throw ValidationException::withMessages(['origin' => 'Maximum 25 website connections reached for this channel.']);
        }

        $publicId = (string) Str::ulid();
        $siteKey = IntegrationCredentialVault::generateSiteKey();
        $webhookSecret = IntegrationCredentialVault::generateToken('whk_');
        $plugin = $provider === 'wordpress' ? ($input['plugin'] ?? 'cf7') : null;

        $settings = array_filter([
            'aliases' => $aliasList,
            'plugin' => $plugin,
            'capture_forms' => true,
            'default_assignee' => $input['default_assignee'] ?? null,
        ], fn ($v): bool => $v !== null && $v !== []);

        $now = now();
        $connId = DB::table('integration_connections')->insertGetId([
            'public_id' => $publicId,
            'tenant_id' => $tenantId,
            'provider' => $provider,
            'name' => Str::limit($siteName, 140, ''),
            'status' => 'connected',
            'site_key' => $siteKey,
            'external_account_id' => $cleanOrigin,
            'settings' => json_encode($settings, JSON_THROW_ON_ERROR),
            'credentials_encrypted' => $vault->mergeAndEncrypt([], ['webhook_secret' => $webhookSecret]),
            'created_by' => (int) $request->user()->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $defaultFields = $meta['default_fields'] ?? [];
        $sampleFields = $meta['sample_fields'] ?? [];
        if ($provider === 'wordpress' && $plugin !== null) {
            $keys = IntegrationCatalog::wordpressPluginKeys($plugin);
            $defaultFields = [
                $keys[0] => 'full_name',
                $keys[1] => 'phone',
                $keys[2] => 'email',
                $keys[3] => 'message',
            ];
            $sampleFields = [
                $keys[0] => 'Siddharth Verma',
                $keys[1] => '+919871234560',
                $keys[2] => 'siddharth.v@example.test',
                $keys[3] => 'Need interior consultation for 2400 sqft apartment',
            ];
        }

        $defaultPath = '/contact';
        DB::table('integration_form_mappings')->insert([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $tenantId,
            'connection_id' => $connId,
            'external_form_id' => 'contact-enquiry',
            'form_name' => 'Form on '.$defaultPath,
            'page_path' => $defaultPath,
            'status' => 'creating_leads',
            'field_map' => json_encode($defaultFields, JSON_THROW_ON_ERROR),
            'sample_payload' => json_encode($sampleFields, JSON_THROW_ON_ERROR),
            'version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return redirect()
            ->route('workspace.integrations.provider', ['provider' => $provider, 'connection' => $publicId])
            ->with('revealed_secret', ['kind' => 'webhook_secret', 'value' => $webhookSecret])
            ->with('status', $siteName.' connected. Copy your script tag or webhook key below.');
    }

    public function saveConnection(
        Request $request,
        string $provider,
        TenantContext $context,
        IntegrationCredentialVault $vault,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCompany->value);
        $meta = IntegrationCatalog::find($provider);
        abort_if($meta === null, 404);
        $tenantId = $context->id();
        if ($blocked = $this->ensureProviderAllowedOnPlan($tenantId, $provider)) {
            return $blocked;
        }

        $connectionPublicId = (string) $request->input('connection_id', '');
        $connection = DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->where('provider', $provider)
            ->when($connectionPublicId !== '', fn ($q) => $q->where('public_id', $connectionPublicId))
            ->first();

        abort_if($connection === null, 404);

        $existingSettings = json_decode((string) ($connection->settings ?? '{}'), true) ?: [];
        $existingSecrets = $vault->decrypt($connection->credentials_encrypted);

        if (in_array($provider, IntegrationCatalog::SITE_PROVIDERS, true)) {
            $input = $request->validate([
                'name' => ['required', 'string', 'max:120'],
                'origin' => ['required', 'string', 'max:200'],
                'aliases' => ['nullable', 'string', 'max:1000'],
                'plugin' => ['nullable', Rule::in(array_keys(IntegrationCatalog::WORDPRESS_PLUGINS))],
                'default_assignee' => ['nullable', 'ulid'],
                'capture_forms' => ['nullable', 'boolean'],
            ]);
            $cleanOrigin = $this->normalizeOrigin($input['origin']);
            $captureOn = $request->has('capture_forms') ? $request->boolean('capture_forms') : true;
            $nextSettings = array_replace($existingSettings, [
                'aliases' => $this->parseAliasOrigins($input['aliases'] ?? ''),
                'capture_forms' => $captureOn,
                'default_assignee' => $input['default_assignee'] ?? null,
            ]);
            if ($provider === 'wordpress' && isset($input['plugin'])) {
                $nextSettings['plugin'] = $input['plugin'];
            }

            DB::table('integration_connections')
                ->where('tenant_id', $tenantId)
                ->where('id', $connection->id)
                ->update([
                    'name' => $input['name'],
                    'external_account_id' => $cleanOrigin,
                    'status' => $captureOn ? 'connected' : 'paused',
                    'site_key' => $connection->site_key ?? IntegrationCredentialVault::generateSiteKey(),
                    'credentials_encrypted' => $connection->credentials_encrypted
                        ?? $vault->mergeAndEncrypt([], ['webhook_secret' => IntegrationCredentialVault::generateToken('whk_')]),
                    'settings' => json_encode($nextSettings, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);

            return redirect()
                ->route('workspace.integrations.provider', ['provider' => $provider, 'connection' => $connection->public_id])
                ->with('status', 'Website settings saved.');
        }

        if ($provider === 'meta_ads') {
            $input = $request->validate([
                'save_mode' => ['nullable', 'in:access_token,app_webhook,full'],
                'name' => ['nullable', 'string', 'max:120'],
                'page_id' => ['nullable', 'regex:/\A\d{1,25}\z/'],
                'page_name' => ['nullable', 'string', 'max:120'],
                'form_id' => ['nullable', 'regex:/\A\d{1,25}\z/'],
                'app_id' => ['nullable', 'regex:/\A\d{1,25}\z/'],
                'ad_account_id' => ['nullable', 'regex:/\A(?:act_)?\d{1,25}\z/'],
                'default_assignee' => ['nullable', 'ulid'],
                'access_token' => ['nullable', 'string', 'max:600'],
                'app_secret' => ['nullable', 'string', 'max:240'],
                'verify_token' => ['nullable', 'string', 'max:160'],
            ]);

            $saveMode = (string) ($input['save_mode'] ?? 'full');
            $nextSecrets = $vault->mergeAndEncrypt($existingSecrets, [
                'access_token' => $input['access_token'] ?? '',
                'app_secret' => $input['app_secret'] ?? '',
                'verify_token' => $input['verify_token'] ?? ($existingSecrets['verify_token'] ?? IntegrationCredentialVault::generateToken('meta_verify_')),
            ]);
            $decryptedAfter = $vault->decrypt($nextSecrets);

            $nextSettings = array_replace($existingSettings, [
                'page_id' => $input['page_id'] ?? ($existingSettings['page_id'] ?? ''),
                'page_name' => $input['page_name'] ?? ($existingSettings['page_name'] ?? 'Studio Facebook Page'),
                'form_id' => $input['form_id'] ?? ($existingSettings['form_id'] ?? ''),
                'app_id' => $input['app_id'] ?? ($existingSettings['app_id'] ?? ''),
                'ad_account_id' => $input['ad_account_id'] ?? ($existingSettings['ad_account_id'] ?? ''),
                'default_assignee' => $request->has('default_assignee')
                    ? ($input['default_assignee'] ?? null)
                    : ($existingSettings['default_assignee'] ?? null),
            ]);

            if (! empty($nextSettings['page_id'])) {
                $pId = (string) $nextSettings['page_id'];
                $pagesMap = is_array($nextSettings['pages'] ?? null) ? $nextSettings['pages'] : [];
                $existingPage = is_array($pagesMap[$pId] ?? null) ? $pagesMap[$pId] : [];
                $existingForms = is_array($existingPage['forms'] ?? null) ? $existingPage['forms'] : [];
                if (! empty($nextSettings['form_id'])) {
                    $fId = (string) $nextSettings['form_id'];
                    if (! isset($existingForms[$fId])) {
                        $existingForms[$fId] = [
                            'id' => $fId,
                            'name' => 'Instant Form · '.$fId,
                            'status' => 'ACTIVE',
                            'capture' => true,
                        ];
                    }
                }
                $pagesMap[$pId] = array_replace($existingPage, [
                    'id' => $pId,
                    'name' => trim((string) $nextSettings['page_name']) ?: 'Facebook Page '.$pId,
                    'enabled' => $existingPage['enabled'] ?? true,
                    'subscribed' => $existingPage['subscribed'] ?? false,
                    'forms' => $existingForms,
                ]);
                $nextSettings['pages'] = $pagesMap;
            }
            if (! empty($nextSettings['ad_account_id'])) {
                $actRaw = (string) $nextSettings['ad_account_id'];
                $actId = str_starts_with($actRaw, 'act_') ? $actRaw : 'act_'.$actRaw;
                $adAccountsMap = is_array($nextSettings['ad_accounts'] ?? null) ? $nextSettings['ad_accounts'] : [];
                if (! isset($adAccountsMap[$actId])) {
                    $adAccountsMap[$actId] = [
                        'id' => $actId,
                        'name' => 'Ad Account '.$actId,
                        'status' => 'ACTIVE',
                    ];
                }
                $nextSettings['ad_accounts'] = $adAccountsMap;
            }

            if ($saveMode === 'access_token') {
                $tokenToTest = $decryptedAfter['access_token'] ?? '';
                if ($tokenToTest === '') {
                    throw ValidationException::withMessages(['access_token' => 'Paste your System User Access Token to save and check Meta connection.']);
                }

                return $this->metaChecked(MetaAssets::sync($connection, $tokenToTest, ! empty($input['access_token'])), $tenantId, (int) $connection->id);
            }

            // Leads are fetched with the access token. The App Secret is only needed for Meta's own notifications.
            $ready = ! empty($decryptedAfter['access_token'])
                || ((! empty($nextSettings['page_id']) || ! empty($nextSettings['pages'])) && ! empty($decryptedAfter['app_secret']));
            // Saving the app data does not repair a refused token and does not end a pause.
            $keeps = in_array($connection->status, ['paused', 'needs_attention'], true) && empty($input['access_token']);
            $nextStatus = $keeps ? $connection->status : ($ready ? 'connected' : 'not_configured');

            DB::table('integration_connections')
                ->where('tenant_id', $tenantId)
                ->where('id', $connection->id)
                ->update([
                    'name' => trim((string) ($input['name'] ?? '')) ?: 'Meta Lead Ads',
                    'external_account_id' => $nextSettings['page_id'] ?: $connection->external_account_id,
                    'status' => $nextStatus,
                    'settings' => json_encode($nextSettings, JSON_THROW_ON_ERROR),
                    'credentials_encrypted' => $nextSecrets,
                    'updated_at' => now(),
                ] + ($keeps ? [] : [
                    'last_checked_at' => now(),
                    'last_check_status' => $ready ? 'ok' : 'incomplete',
                    'last_check_message' => match (true) {
                        ! $ready => 'Saved. Leads come in once the access token is added.',
                        empty($decryptedAfter['app_secret']) => 'Saved. Leads are fetched automatically. Add the App Secret as well to get them within seconds.',
                        default => 'Meta App Secret and Webhook Verify Token saved.',
                    },
                ]));

            if ($nextStatus === 'connected') {
                $this->startMetaPull($tenantId, $connection->id);
            }

            return redirect()
                ->route('workspace.integrations.provider', ['provider' => 'meta_ads'])
                ->with('status', 'Meta Lead Ads configuration saved.');
        }

        if ($provider === 'google_ads') {
            $input = $request->validate([
                'name' => ['nullable', 'string', 'max:120'],
                'customer_id' => ['nullable', 'regex:/\A(?:\d{10}|\d{3}-\d{3}-\d{4})\z/'],
                'form_id' => ['nullable', 'regex:/\A\d{1,25}\z/'],
                'default_assignee' => ['nullable', 'ulid'],
                'google_key' => ['nullable', 'string', 'max:160'],
            ]);

            $normCustomer = isset($input['customer_id']) && $input['customer_id'] !== ''
                ? str_replace('-', '', $input['customer_id'])
                : ($existingSettings['customer_id'] ?? '');
            $nextSecrets = $vault->mergeAndEncrypt($existingSecrets, [
                'google_key' => $input['google_key'] ?? ($existingSecrets['google_key'] ?? IntegrationCredentialVault::generateToken('gkey_')),
            ]);

            $nextSettings = array_replace($existingSettings, [
                'customer_id' => $normCustomer,
                'form_id' => $input['form_id'] ?? '',
                'default_assignee' => $input['default_assignee'] ?? null,
            ]);

            DB::table('integration_connections')
                ->where('tenant_id', $tenantId)
                ->where('id', $connection->id)
                ->update([
                    'name' => trim((string) ($input['name'] ?? '')) ?: ($normCustomer !== '' ? 'Google Ads · '.$normCustomer : 'Google Ads Lead Form'),
                    'external_account_id' => $normCustomer !== '' ? $normCustomer : null,
                    'status' => 'connected',
                    'settings' => json_encode($nextSettings, JSON_THROW_ON_ERROR),
                    'credentials_encrypted' => $nextSecrets,
                    'last_checked_at' => now(),
                    'last_check_status' => 'ok',
                    'last_check_message' => 'Webhook URL and confidential Google Key ready for Google Ads Lead Form asset.',
                    'updated_at' => now(),
                ]);

            return redirect()
                ->route('workspace.integrations.provider', ['provider' => 'google_ads', 'connection' => $connection->public_id])
                ->with('status', 'Google Ads Lead Forms webhook configured.');
        }

        if ($provider === 'meta_capi') {
            $input = $request->validate([
                'dataset_id' => ['required', 'regex:/\A\d{1,25}\z/'],
                'access_token' => ['nullable', 'string', 'max:600'],
                'test_event_code' => ['nullable', 'string', 'max:80'],
                'currency' => ['required', 'regex:/\A[A-Za-z]{3}\z/'],
                'lead_scope' => ['required', 'in:provider_only,selected_sources,all_leads'],
                'selected_sources' => ['nullable', 'array'],
                'selected_sources.*' => ['string', 'max:32'],
                'match_keys' => ['nullable', 'array'],
                'match_keys.*' => [Rule::in(array_keys(IntegrationCatalog::META_CAPI_MATCH_KEYS))],
                'country' => ['nullable', 'regex:/\A[A-Za-z]{2}\z/'],
                'crm_source_name' => ['nullable', 'string', 'max:80'],
                'send_lead_value' => ['nullable', 'boolean'],
                'require_consent' => ['nullable', 'boolean'],
                'report_enabled' => ['nullable', 'boolean'],
                'stage_mappings' => ['nullable', 'array'],
                'stage_mappings.*' => ['nullable', 'string', 'max:64', 'regex:/\A[A-Za-z][A-Za-z0-9_. -]{0,63}\z/'],
            ]);

            $cleanStages = [];
            foreach (($input['stage_mappings'] ?? []) as $stKey => $evName) {
                if (is_string($evName) && trim($evName) !== '') {
                    $cleanStages[(string) $stKey] = trim($evName);
                }
            }

            $nextSecrets = $vault->mergeAndEncrypt($existingSecrets, [
                'access_token' => $input['access_token'] ?? '',
                'test_event_code' => $input['test_event_code'] ?? '',
            ], allowClearKeys: $request->filled('clear_test_code') ? ['test_event_code'] : []);
            $afterSecrets = $vault->decrypt($nextSecrets);

            $nextSettings = array_replace($existingSettings, [
                'currency' => strtoupper($input['currency']),
                'lead_scope' => $input['lead_scope'],
                'selected_sources' => array_values($input['selected_sources'] ?? []),
                'match_keys' => array_values($input['match_keys'] ?? ['lead_id', 'email', 'phone', 'external_id']),
                'country' => strtolower($input['country'] ?? 'in'),
                'crm_source_name' => trim((string) ($input['crm_source_name'] ?? 'Atelier BOQ')) ?: 'Atelier BOQ',
                'send_lead_value' => $request->boolean('send_lead_value'),
                'require_consent' => $request->has('require_consent') ? $request->boolean('require_consent') : true,
                'stage_mappings' => $cleanStages,
            ]);

            $canActivate = ! empty($afterSecrets['access_token']) && $cleanStages !== [];
            $wantsActive = $request->has('report_enabled')
                ? $request->boolean('report_enabled')
                : ($connection->status !== 'paused');
            $newToken = ! empty($input['access_token']);
            $nextStatus = match (true) {
                ! $wantsActive || ! $canActivate => 'paused',
                // Other settings do not repair a refused token.
                $connection->status === 'needs_attention' && ! $newToken && $connection->external_account_id === $input['dataset_id'] => 'needs_attention',
                default => 'connected',
            };

            DB::table('integration_connections')
                ->where('tenant_id', $tenantId)
                ->where('id', $connection->id)
                ->update([
                    'external_account_id' => $input['dataset_id'],
                    'status' => $nextStatus,
                    'settings' => json_encode($nextSettings, JSON_THROW_ON_ERROR),
                    'credentials_encrypted' => $nextSecrets,
                    'updated_at' => now(),
                ] + ($nextStatus === 'connected' && $connection->last_check_status !== 'ok' ? ['last_check_status' => null, 'last_check_message' => null] : []));
            ConversionOutbox::releaseWaiting((int) $connection->id);

            $statusNote = match (true) {
                $nextStatus === 'connected' => 'Reporting active',
                $nextStatus === 'needs_attention' => 'Meta still refuses the saved access token — add a new one',
                ! $canActivate => 'Paused — add an access token and map at least one stage to activate',
                default => 'Paused',
            };

            return redirect()
                ->route('workspace.integrations.provider', ['provider' => 'meta_capi'])
                ->with('status', 'Meta Conversions API settings saved ('.$statusNote.').');
        }

        if ($provider === 'google_oci') {
            $input = $request->validate([
                'oauth_client_id' => ['nullable', 'string', 'max:240'],
                'oauth_client_secret' => ['nullable', 'string', 'max:240'],
                'customer_id' => ['nullable', 'regex:/\A(?:\d{10}|\d{3}-\d{3}-\d{4})\z/'],
                'manager_account_id' => ['nullable', 'regex:/\A(?:\d{10}|\d{3}-\d{3}-\d{4})\z/'],
                'currency' => ['required', 'regex:/\A[A-Za-z]{3}\z/'],
                'lead_scope' => ['required', 'in:provider_only,selected_sources,all_leads'],
                'selected_sources' => ['nullable', 'array'],
                'selected_sources.*' => ['string', 'max:32'],
                'match_keys' => ['nullable', 'array'],
                'match_keys.*' => [Rule::in(array_keys(IntegrationCatalog::GOOGLE_OCI_MATCH_KEYS))],
                'send_lead_value' => ['nullable', 'boolean'],
                'require_consent' => ['nullable', 'boolean'],
                'upload_enabled' => ['nullable', 'boolean'],
                'stage_mappings' => ['nullable', 'array'],
                'stage_mappings.*' => ['nullable', 'regex:/\A\d{1,25}\z/'],
            ]);

            $cleanStages = [];
            foreach (($input['stage_mappings'] ?? []) as $stKey => $actionId) {
                if (is_string($actionId) && trim($actionId) !== '') {
                    $cleanStages[(string) $stKey] = trim($actionId);
                }
            }

            $normCustomer = isset($input['customer_id']) ? str_replace('-', '', $input['customer_id']) : ($existingSettings['customer_id'] ?? '');
            $normManager = isset($input['manager_account_id']) ? str_replace('-', '', $input['manager_account_id']) : '';

            $nextSecrets = $vault->mergeAndEncrypt($existingSecrets, [
                'oauth_client_id' => $input['oauth_client_id'] ?? '',
                'oauth_client_secret' => $input['oauth_client_secret'] ?? '',
            ]);
            $maskedAfter = $vault->maskedSummary($vault->decrypt($nextSecrets));

            $nextSettings = array_replace($existingSettings, [
                'customer_id' => $normCustomer,
                'manager_account_id' => $normManager,
                'currency' => strtoupper($input['currency']),
                'lead_scope' => $input['lead_scope'],
                'selected_sources' => array_values($input['selected_sources'] ?? []),
                'match_keys' => array_values($input['match_keys'] ?? ['gclid', 'email', 'phone']),
                'send_lead_value' => $request->boolean('send_lead_value'),
                'require_consent' => $request->has('require_consent') ? $request->boolean('require_consent') : true,
                'stage_mappings' => $cleanStages,
            ]);

            $prereqsReady = $maskedAfter['oauth_refresh_token']['present'] && $normCustomer !== '' && $cleanStages !== [];
            $wantsUpload = $request->boolean('upload_enabled', false);
            $nextStatus = ($wantsUpload && $prereqsReady)
                ? 'connected'
                : (($normCustomer !== '' || $maskedAfter['oauth_client_id']['present']) ? 'paused' : 'not_configured');

            DB::table('integration_connections')
                ->where('tenant_id', $tenantId)
                ->where('id', $connection->id)
                ->update([
                    'external_account_id' => $normCustomer !== '' ? $normCustomer : null,
                    'status' => $nextStatus,
                    'settings' => json_encode($nextSettings, JSON_THROW_ON_ERROR),
                    'credentials_encrypted' => $nextSecrets,
                    'updated_at' => now(),
                ]);

            return redirect()
                ->route('workspace.integrations.provider', ['provider' => 'google_oci'])
                ->with('status', 'Google Ads Conversions settings saved.');
        }

        return redirect()->route('workspace.integrations.index');
    }

    public function toggleStatus(
        Request $request,
        string $provider,
        string $connection,
        TenantContext $context,
        IntegrationCredentialVault $vault,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();
        if ($blocked = $this->ensureProviderAllowedOnPlan($tenantId, $provider)) {
            return $blocked;
        }

        $row = DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->where('provider', $provider)
            ->where('public_id', $connection)
            ->firstOrFail();

        $willConnect = $row->status !== 'connected';
        if ($willConnect && $row->credentials_encrypted === null && $row->external_account_id === null) {
            throw ValidationException::withMessages(['status' => 'Save the connector setup before reconnecting.']);
        }
        if ($willConnect && $provider === 'google_oci') {
            $settings = json_decode((string) ($row->settings ?? '{}'), true) ?: [];
            $masked = $vault->maskedSummary($vault->decrypt($row->credentials_encrypted));
            $checklist = $this->evaluateGoogleChecklist($row, $settings, $masked);
            if (! $checklist['can_enable']) {
                throw ValidationException::withMessages(['status' => 'Complete steps 1 to 3 (Google OAuth, Customer ID, and Stage mapping) before switching uploads on.']);
            }
        }

        if ($willConnect && $provider === 'meta_capi') {
            $settings = json_decode((string) ($row->settings ?? '{}'), true) ?: [];
            $missing = array_keys(array_filter([
                'a dataset ID' => empty($row->external_account_id),
                'an access token' => empty($vault->decrypt($row->credentials_encrypted)['access_token']),
                'at least one stage' => array_filter($settings['stage_mappings'] ?? []) === [],
            ]));
            if ($missing !== []) {
                throw ValidationException::withMessages(['status' => 'Nothing can be reported yet. Save '.implode(' and ', $missing).' first.']);
            }
        }

        $nextStatus = $willConnect ? 'connected' : 'paused';
        DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->where('id', $row->id)
            ->update([
                'status' => $nextStatus,
                'updated_at' => now(),
            ]);

        if ($willConnect && $provider === 'meta_ads') {
            $this->startMetaPull($tenantId, $row->id);
        }
        if ($willConnect && in_array($provider, ['meta_capi', 'google_oci'], true)) {
            ConversionOutbox::releaseWaiting((int) $row->id);
        }

        return redirect()
            ->route('workspace.integrations.provider', ['provider' => $provider, 'connection' => $row->public_id])
            ->with('status', $nextStatus === 'connected' ? 'Connector activated.' : 'Connector paused.');
    }

    public function saveFormMapping(
        Request $request,
        string $provider,
        string $connection,
        string $mapping,
        TenantContext $context,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();
        if ($blocked = $this->ensureProviderAllowedOnPlan($tenantId, $provider)) {
            return $blocked;
        }

        $connRow = DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->where('provider', $provider)
            ->where('public_id', $connection)
            ->firstOrFail();

        $mapRow = DB::table('integration_form_mappings')
            ->where('tenant_id', $tenantId)
            ->where('connection_id', $connRow->id)
            ->where('public_id', $mapping)
            ->firstOrFail();

        $input = $request->validate([
            'form_name' => ['required', 'string', 'max:140'],
            'status' => ['required', 'in:creating_leads,paused,ignored,discovered'],
            'field_map' => ['required', 'array'],
            'field_map.*' => [Rule::in(array_keys(IntegrationCatalog::CRM_FIELD_TARGETS))],
        ]);

        $cleanFieldMap = [];
        foreach ($input['field_map'] as $rawField => $target) {
            $cleanFieldMap[Str::limit(trim((string) $rawField), 96, '')] = (string) $target;
        }

        if ($input['status'] === 'creating_leads') {
            $hasContactTarget = count(array_intersect(array_values($cleanFieldMap), ['phone', 'whatsapp', 'email'])) > 0;
            if (! $hasContactTarget) {
                throw ValidationException::withMessages(['field_map' => 'Map at least one field to Phone, WhatsApp, or Email before turning lead creation on.']);
            }
        }

        DB::table('integration_form_mappings')
            ->where('tenant_id', $tenantId)
            ->where('id', $mapRow->id)
            ->update([
                'form_name' => $input['form_name'],
                'status' => $input['status'],
                'field_map' => json_encode($cleanFieldMap, JSON_THROW_ON_ERROR),
                'version' => (int) $mapRow->version + 1,
                'updated_at' => now(),
            ]);

        return redirect()
            ->route('workspace.integrations.provider', ['provider' => $provider, 'connection' => $connRow->public_id])
            ->with('status', 'Form mapping updated ('.$input['form_name'].').');
    }

    public function regenerateSecret(
        Request $request,
        string $provider,
        string $connection,
        TenantContext $context,
        IntegrationCredentialVault $vault,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();
        if ($blocked = $this->ensureProviderAllowedOnPlan($tenantId, $provider)) {
            return $blocked;
        }

        $row = DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->where('provider', $provider)
            ->where('public_id', $connection)
            ->firstOrFail();

        $kind = (string) $request->validate([
            'secret_kind' => ['required', 'in:verify_token,webhook_secret,google_key'],
        ])['secret_kind'];

        $prefix = match ($kind) {
            'verify_token' => 'meta_verify_',
            'google_key' => 'gkey_',
            default => 'whk_',
        };
        $existing = $vault->decrypt($row->credentials_encrypted);
        $freshToken = IntegrationCredentialVault::generateToken($prefix);

        DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->where('id', $row->id)
            ->update([
                'credentials_encrypted' => $vault->mergeAndEncrypt($existing, [$kind => $freshToken]),
                'updated_at' => now(),
            ]);

        return redirect()
            ->route('workspace.integrations.provider', ['provider' => $provider, 'connection' => $row->public_id])
            ->with('revealed_secret', ['kind' => $kind, 'value' => $freshToken])
            ->with('status', 'New '.$kind.' generated — copy it below.');
    }

    public function runTest(
        Request $request,
        string $provider,
        string $connection,
        TenantContext $context,
        InboundLeadProcessor $inbound,
        ConversionOutbox $outbox,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCompany->value);
        $meta = IntegrationCatalog::find($provider);
        abort_if($meta === null, 404);
        $tenantId = $context->id();
        if ($blocked = $this->ensureProviderAllowedOnPlan($tenantId, $provider)) {
            return $blocked;
        }

        $row = DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->where('provider', $provider)
            ->where('public_id', $connection)
            ->firstOrFail();

        $consent = (string) $request->input('consent', 'granted');
        if (! in_array($consent, ['granted', 'refused', 'unknown'], true)) {
            $consent = 'granted';
        }

        if ($meta['direction'] === 'outbound') {
            $settings = json_decode((string) ($row->settings ?? '{}'), true) ?: [];
            $mappings = is_array($settings['stage_mappings'] ?? null) ? array_filter($settings['stage_mappings']) : [];
            $firstStage = $mappings !== [] ? (string) array_key_first($mappings) : 'Qualified';
            $firstAction = $mappings !== [] ? (string) reset($mappings) : ($provider === 'meta_capi' ? 'QualifiedLead' : '200000002001');

            $outbox->queueTestEvent($row, $firstStage, $firstAction, $consent);

            return redirect()
                ->route('workspace.integrations.provider', ['provider' => $provider, 'connection' => $row->public_id])
                ->with('status', 'Test conversion event executed — check the Conversions log below for diagnostics.');
        }

        $createLiveLead = $request->boolean('create_live_lead', false);
        $isSiteProvider = in_array($provider, IntegrationCatalog::SITE_PROVIDERS, true);

        if ($isSiteProvider && ! $createLiveLead && ! app()->runningUnitTests()) {
            $siteOrigin = is_string($row->external_account_id) ? rtrim(trim($row->external_account_id), '/') : '';
            $siteKey = (string) ($row->site_key ?? '');
            $verification = $this->verifyLiveSiteScript($siteOrigin, $siteKey);

            DB::table('integration_connections')
                ->where('tenant_id', $tenantId)
                ->where('id', $row->id)
                ->update([
                    'status' => $verification['ok'] ? 'connected' : ($row->status === 'paused' ? 'paused' : 'needs_attention'),
                    'last_checked_at' => now(),
                    'last_check_status' => $verification['ok'] ? 'ok' : 'error',
                    'last_check_message' => $verification['message'],
                    'script_last_seen_at' => $verification['ok'] ? now() : null,
                    'script_last_seen_path' => $verification['ok'] ? $verification['path'] : null,
                    'updated_at' => now(),
                ]);

            $redirect = redirect()->route('workspace.integrations.provider', ['provider' => $provider, 'connection' => $row->public_id]);

            return $verification['ok']
                ? $redirect->with('status', $verification['message'])
                : $redirect->withErrors(['site_origin' => $verification['message']]);
        }

        $sampleFields = $meta['sample_fields'] ?? ['name' => 'Sample Enquiry', 'phone' => '+919811002200', 'email' => 'sample@example.test'];
        $firstForm = DB::table('integration_form_mappings')
            ->where('tenant_id', $tenantId)
            ->where('connection_id', $row->id)
            ->first();

        if ($firstForm !== null && ! empty($firstForm->sample_payload)) {
            $decodedSample = json_decode((string) $firstForm->sample_payload, true);
            if (is_array($decodedSample) && $decodedSample !== []) {
                $sampleFields = $decodedSample;
            }
        }

        $result = $inbound->ingest(
            connection: $row,
            externalEventId: 'sample-'.strtolower((string) Str::ulid()),
            externalFormId: $firstForm !== null ? (string) $firstForm->external_form_id : 'sample-form',
            rawFields: $sampleFields,
            rawAttribution: [
                'utm_source' => $provider === 'meta_ads' ? 'facebook' : 'google',
                'utm_medium' => 'cpc',
                'utm_campaign' => 'studio_interior_sample',
                'gclid' => $provider === 'google_ads' ? 'SAMPLE_GCLID_001' : '',
            ],
            pageUrl: $row->external_account_id && str_starts_with((string) $row->external_account_id, 'http')
                ? rtrim((string) $row->external_account_id, '/').'/contact'
                : null,
            consentState: $consent,
            isTest: ! $createLiveLead,
            autoCreateMapping: true,
        );

        DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->where('id', $row->id)
            ->when($provider === 'meta_ads', fn ($query) => $query->where('status', '!=', 'needs_attention')) // Then the message says what is wrong with the token.
            ->update([
                'last_checked_at' => now(),
                'last_check_status' => 'ok',
                'last_check_message' => $result['message'],
                'script_last_seen_at' => in_array($provider, IntegrationCatalog::SITE_PROVIDERS, true) ? now() : $row->script_last_seen_at,
                'script_last_seen_path' => in_array($provider, IntegrationCatalog::SITE_PROVIDERS, true) ? '/contact (simulated)' : $row->script_last_seen_path,
                'updated_at' => now(),
            ]);

        $statusMsg = $createLiveLead && ! empty($result['lead_id'])
            ? 'Live test lead created in Atelier BOQ Leads! Open Leads directory to view it.'
            : $result['message'];

        return redirect()
            ->route('workspace.integrations.provider', ['provider' => $provider, 'connection' => $row->public_id])
            ->with('created_test_lead_id', $createLiveLead ? ($result['lead_id'] ?? null) : null)
            ->with('status', $statusMsg);
    }

    public function startGoogleOAuth(
        Request $request,
        string $connection,
        TenantContext $context,
        IntegrationCredentialVault $vault,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();
        if ($blocked = $this->ensureProviderAllowedOnPlan($tenantId, 'google_oci')) {
            return $blocked;
        }

        $row = DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->where('provider', 'google_oci')
            ->where('public_id', $connection)
            ->firstOrFail();

        $inlineInput = $request->validate([
            'oauth_client_id' => ['nullable', 'string', 'max:240'],
            'oauth_client_secret' => ['nullable', 'string', 'max:240'],
            'customer_id' => ['nullable', 'regex:/\A(?:\d{10}|\d{3}-\d{3}-\d{4})\z/'],
            'manager_account_id' => ['nullable', 'regex:/\A(?:\d{10}|\d{3}-\d{3}-\d{4})\z/'],
        ]);

        $existingSecrets = $vault->decrypt($row->credentials_encrypted);
        $existingSettings = json_decode((string) ($row->settings ?? '{}'), true) ?: [];

        $hasSecretUpdate = trim((string) ($inlineInput['oauth_client_id'] ?? '')) !== ''
            || trim((string) ($inlineInput['oauth_client_secret'] ?? '')) !== '';
        $hasAccountUpdate = isset($inlineInput['customer_id']) || isset($inlineInput['manager_account_id']);

        if ($hasSecretUpdate || $hasAccountUpdate) {
            $nextEncrypted = $vault->mergeAndEncrypt($existingSecrets, [
                'oauth_client_id' => trim((string) ($inlineInput['oauth_client_id'] ?? '')),
                'oauth_client_secret' => trim((string) ($inlineInput['oauth_client_secret'] ?? '')),
            ]);
            $normCust = isset($inlineInput['customer_id']) && $inlineInput['customer_id'] !== ''
                ? str_replace('-', '', $inlineInput['customer_id'])
                : ($existingSettings['customer_id'] ?? '');
            $normMgr = isset($inlineInput['manager_account_id']) && $inlineInput['manager_account_id'] !== ''
                ? str_replace('-', '', $inlineInput['manager_account_id'])
                : ($existingSettings['manager_account_id'] ?? '');
            $nextSettings = array_replace($existingSettings, [
                'customer_id' => $normCust,
                'manager_account_id' => $normMgr,
            ]);

            DB::table('integration_connections')
                ->where('tenant_id', $tenantId)
                ->where('id', $row->id)
                ->update([
                    'external_account_id' => $normCust !== '' ? $normCust : $row->external_account_id,
                    'settings' => json_encode($nextSettings, JSON_THROW_ON_ERROR),
                    'credentials_encrypted' => $nextEncrypted,
                    'updated_at' => now(),
                ]);
            $existingSecrets = $vault->decrypt($nextEncrypted);
        }

        $clientId = $existingSecrets['oauth_client_id'] ?? '';
        $clientSecret = $existingSecrets['oauth_client_secret'] ?? '';

        if ($clientId === '' || $clientSecret === '') {
            throw ValidationException::withMessages(['oauth_client_id' => 'Save your Google Cloud OAuth Client ID and Client Secret first.']);
        }

        $stateToken = bin2hex(random_bytes(24));
        Cache::store('database')->put('google-oci-oauth-state:'.$stateToken, [
            'tenant_id' => $tenantId,
            'user_id' => (int) $request->user()->id,
            'connection_public_id' => (string) $row->public_id,
        ], now()->addMinutes(10));

        $query = http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => route('workspace.integrations.google.oauth.callback'),
            'response_type' => 'code',
            'scope' => 'https://www.googleapis.com/auth/datamanager',
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'state' => $stateToken,
        ]);

        return redirect()->away('https://accounts.google.com/o/oauth2/v2/auth?'.$query);
    }

    public function handleGoogleOAuthCallback(
        Request $request,
        TenantContext $context,
        IntegrationCredentialVault $vault,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();
        if ($blocked = $this->ensureProviderAllowedOnPlan($tenantId, 'google_oci')) {
            return $blocked;
        }

        $stateToken = (string) $request->query('state', '');
        $cacheKey = 'google-oci-oauth-state:'.$stateToken;
        $stored = $stateToken !== '' ? Cache::store('database')->pull($cacheKey) : null;

        if (! is_array($stored)
            || (int) ($stored['tenant_id'] ?? 0) !== $tenantId
            || (int) ($stored['user_id'] ?? 0) !== (int) $request->user()->id) {
            return redirect()
                ->route('workspace.integrations.provider', ['provider' => 'google_oci'])
                ->withErrors(['oauth' => 'Invalid, expired, or replayed Google OAuth state. Please start sign-in again.']);
        }

        if ($request->filled('error')) {
            return redirect()
                ->route('workspace.integrations.provider', ['provider' => 'google_oci'])
                ->withErrors(['oauth' => 'Google authorization declined: '.Str::limit((string) $request->query('error'), 80)]);
        }

        $code = trim((string) $request->query('code', ''));
        if ($code === '') {
            return redirect()
                ->route('workspace.integrations.provider', ['provider' => 'google_oci'])
                ->withErrors(['oauth' => 'Missing authorization code from Google callback.']);
        }

        $row = DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->where('provider', 'google_oci')
            ->where('public_id', (string) $stored['connection_public_id'])
            ->firstOrFail();

        $secrets = $vault->decrypt($row->credentials_encrypted);
        $tokenRes = $this->httpClient()->asForm()->acceptJson()->post('https://oauth2.googleapis.com/token', [
            'code' => $code,
            'client_id' => $secrets['oauth_client_id'] ?? '',
            'client_secret' => $secrets['oauth_client_secret'] ?? '',
            'redirect_uri' => route('workspace.integrations.google.oauth.callback'),
            'grant_type' => 'authorization_code',
        ]);

        if (! $tokenRes->successful()) {
            return redirect()
                ->route('workspace.integrations.provider', ['provider' => 'google_oci'])
                ->withErrors(['oauth' => 'Google token exchange failed (HTTP '.$tokenRes->status().'). Verify redirect URI & client secret.']);
        }

        $accessToken = (string) ($tokenRes->json('access_token') ?? '');
        $refreshToken = (string) ($tokenRes->json('refresh_token') ?? '');
        $updates = [];
        if ($accessToken !== '') {
            $updates['oauth_access_token'] = $accessToken;
            $expiresIn = max(60, (int) ($tokenRes->json('expires_in') ?? 3500) - 90);
            Cache::store('database')->put(
                'atelier:'.config('app.env').':google-oci-token:'.$tenantId.':'.$row->id,
                Crypt::encryptString($accessToken),
                $expiresIn
            );
        }
        if ($refreshToken !== '') {
            $updates['oauth_refresh_token'] = $refreshToken;
        }

        DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->where('id', $row->id)
            ->update([
                'credentials_encrypted' => $vault->mergeAndEncrypt($secrets, $updates),
                'last_checked_at' => now(),
                'last_check_status' => 'ok',
                'last_check_message' => 'Google OAuth authorized for Data Manager API.',
                'updated_at' => now(),
            ] + ($row->status === 'needs_attention' ? ['status' => 'connected'] : []));
        ConversionOutbox::releaseWaiting((int) $row->id);

        return redirect()
            ->route('workspace.integrations.provider', ['provider' => 'google_oci'])
            ->with('status', 'Google Data Manager OAuth connected.');
    }

    public function storeGoogleAdsAccount(
        Request $request,
        TenantContext $context,
        IntegrationCredentialVault $vault,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCompany->value);
        $meta = IntegrationCatalog::find('google_ads');
        abort_if($meta === null, 404);
        if ($blocked = $this->ensureProviderAllowedOnPlan($context->id(), 'google_ads')) {
            return $blocked;
        }

        $input = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'customer_id' => ['nullable', 'regex:/\A(?:\d{10}|\d{3}-\d{3}-\d{4})\z/'],
            'form_id' => ['nullable', 'regex:/\A\d{1,25}\z/'],
            'default_assignee' => ['nullable', 'ulid'],
        ]);

        $tenantId = $context->id();
        if (DB::table('integration_connections')->where('tenant_id', $tenantId)->where('provider', 'google_ads')->count() >= 25) {
            throw ValidationException::withMessages(['name' => 'Maximum 25 Google Ads Lead Form accounts reached.']);
        }

        $normCustomer = isset($input['customer_id']) && $input['customer_id'] !== ''
            ? str_replace('-', '', $input['customer_id'])
            : '';
        $publicId = (string) Str::ulid();
        $googleKey = IntegrationCredentialVault::generateToken('gkey_');
        $settings = array_filter([
            'customer_id' => $normCustomer,
            'form_id' => $input['form_id'] ?? '',
            'default_assignee' => $input['default_assignee'] ?? null,
        ], fn ($v): bool => $v !== null && $v !== '');

        $now = now();
        $connId = DB::table('integration_connections')->insertGetId([
            'public_id' => $publicId,
            'tenant_id' => $tenantId,
            'provider' => 'google_ads',
            'name' => Str::limit(trim($input['name']), 140, ''),
            'status' => 'connected',
            'external_account_id' => $normCustomer !== '' ? $normCustomer : null,
            'settings' => json_encode($settings, JSON_THROW_ON_ERROR),
            'credentials_encrypted' => $vault->mergeAndEncrypt([], ['google_key' => $googleKey]),
            'last_checked_at' => $now,
            'last_check_status' => 'ok',
            'last_check_message' => 'Webhook URL and confidential Google Key ready for Google Ads Lead Form asset.',
            'created_by' => (int) $request->user()->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if (! empty($meta['default_fields'])) {
            DB::table('integration_form_mappings')->insert([
                'public_id' => (string) Str::ulid(),
                'tenant_id' => $tenantId,
                'connection_id' => $connId,
                'external_form_id' => ! empty($input['form_id']) ? (string) $input['form_id'] : 'google-lead-asset',
                'form_name' => trim($input['name']).' Mapping',
                'status' => 'creating_leads',
                'field_map' => json_encode($meta['default_fields'], JSON_THROW_ON_ERROR),
                'sample_payload' => json_encode($meta['sample_fields'] ?? [], JSON_THROW_ON_ERROR),
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return redirect()
            ->route('workspace.integrations.provider', ['provider' => 'google_ads', 'connection' => $publicId])
            ->with('revealed_secret', ['kind' => 'google_key', 'value' => $googleKey])
            ->with('status', 'Google Ads Lead Form webhook created. Copy your Webhook URL & Google Key below.');
    }

    public function quickFormStatus(
        Request $request,
        string $provider,
        string $connection,
        string $mapping,
        TenantContext $context,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();
        if ($blocked = $this->ensureProviderAllowedOnPlan($tenantId, $provider)) {
            return $blocked;
        }

        $connRow = DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->where('provider', $provider)
            ->where('public_id', $connection)
            ->firstOrFail();

        $mapRow = DB::table('integration_form_mappings')
            ->where('tenant_id', $tenantId)
            ->where('connection_id', $connRow->id)
            ->where('public_id', $mapping)
            ->firstOrFail();

        $status = (string) $request->validate([
            'status' => ['required', 'in:creating_leads,paused,ignored,discovered'],
        ])['status'];

        if ($status === 'creating_leads') {
            $fieldMap = json_decode((string) ($mapRow->field_map ?? '{}'), true) ?: [];
            $hasContactTarget = count(array_intersect(array_values($fieldMap), ['phone', 'whatsapp', 'email'])) > 0;
            if (! $hasContactTarget) {
                throw ValidationException::withMessages(['field_map' => 'Map at least one field to Phone, WhatsApp, or Email before turning lead creation on.']);
            }
        }

        DB::table('integration_form_mappings')
            ->where('tenant_id', $tenantId)
            ->where('id', $mapRow->id)
            ->update([
                'status' => $status,
                'version' => (int) $mapRow->version + 1,
                'updated_at' => now(),
            ]);

        $label = match ($status) {
            'creating_leads' => 'resumed and creating leads',
            'paused' => 'paused',
            'ignored' => 'marked as not a lead form',
            default => 'updated',
        };

        return redirect()
            ->route('workspace.integrations.provider', ['provider' => $provider, 'connection' => $connRow->public_id])
            ->with('status', $mapRow->form_name.' '.$label.'.');
    }

    public function destroyFormMapping(
        Request $request,
        string $provider,
        string $connection,
        string $mapping,
        TenantContext $context,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();
        if ($blocked = $this->ensureProviderAllowedOnPlan($tenantId, $provider)) {
            return $blocked;
        }

        $connRow = DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->where('provider', $provider)
            ->where('public_id', $connection)
            ->firstOrFail();

        $mapRow = DB::table('integration_form_mappings')
            ->where('tenant_id', $tenantId)
            ->where('connection_id', $connRow->id)
            ->where('public_id', $mapping)
            ->firstOrFail();

        DB::transaction(function () use ($tenantId, $mapRow): void {
            DB::table('integration_webhook_receipts')
                ->where('tenant_id', $tenantId)
                ->where('form_mapping_id', $mapRow->id)
                ->update(['form_mapping_id' => null]);

            DB::table('integration_form_mappings')
                ->where('tenant_id', $tenantId)
                ->where('id', $mapRow->id)
                ->delete();
        });

        return redirect()
            ->route('workspace.integrations.provider', ['provider' => $provider, 'connection' => $connRow->public_id])
            ->with('status', 'Form removed from '.$connRow->name.'.');
    }

    public function checkMetaConnection(
        Request $request,
        string $connection,
        TenantContext $context,
        IntegrationCredentialVault $vault,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();
        if ($blocked = $this->ensureProviderAllowedOnPlan($tenantId, 'meta_ads')) {
            return $blocked;
        }

        $row = DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->where('provider', 'meta_ads')
            ->where('public_id', $connection)
            ->firstOrFail();

        $token = $vault->decrypt($row->credentials_encrypted)['access_token'] ?? '';
        if ($token === '' && $vault->unreadable($row->credentials_encrypted)) {
            throw ValidationException::withMessages(['access_token' => IntegrationCredentialVault::UNREADABLE]);
        }
        if ($token === '') {
            throw ValidationException::withMessages(['access_token' => 'Save your System User Access Token first to check connection health.']);
        }

        return $this->metaChecked(MetaAssets::sync($row, $token), $tenantId, (int) $row->id);
    }

    public function discoverMetaAssets(
        Request $request,
        string $connection,
        TenantContext $context,
        IntegrationCredentialVault $vault,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();
        if ($blocked = $this->ensureProviderAllowedOnPlan($tenantId, 'meta_ads')) {
            return $blocked;
        }

        $row = DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->where('provider', 'meta_ads')
            ->where('public_id', $connection)
            ->firstOrFail();

        $input = $request->validate([
            'manual_page_id' => ['nullable', 'regex:/\A\d{1,25}\z/'],
            'manual_page_name' => ['nullable', 'string', 'max:120'],
            'manual_form_id' => ['nullable', 'regex:/\A\d{1,25}\z/'],
            'manual_form_name' => ['nullable', 'string', 'max:120'],
            'manual_ad_account_id' => ['nullable', 'regex:/\A(?:act_)?\d{1,25}\z/'],
            'manual_ad_account_name' => ['nullable', 'string', 'max:120'],
        ]);

        $secrets = $vault->decrypt($row->credentials_encrypted);
        $token = $secrets['access_token'] ?? '';

        if (! empty($input['manual_page_id'])) {
            $pageId = (string) $input['manual_page_id'];
            $found = $token !== '' ? MetaAssets::page($row, $pageId, $token) : ['name' => '', 'token' => '', 'forms' => MetaPages::of($row)[$pageId]['forms'] ?? []];
            if (! empty($input['manual_form_id'])) {
                $formId = (string) $input['manual_form_id'];
                $found['forms'][$formId] = ['capture' => true] + ($found['forms'][$formId] ?? [])
                    + ['id' => $formId, 'name' => trim((string) ($input['manual_form_name'] ?? '')) ?: 'Instant Form · '.$formId, 'status' => 'ACTIVE'];
            }
            $name = trim((string) ($input['manual_page_name'] ?? '')) ?: $found['name'];
            $settings = MetaPages::changeSettings((int) $row->id, static function (array $settings) use ($pageId, $name, $found): array {
                // Someone typed this page in, so its leads are wanted.
                $settings['pages'] = MetaPages::with(is_array($settings['pages'] ?? null) ? $settings['pages'] : [], [$pageId => array_filter(['name' => $name])
                    + ['enabled' => true, 'auto' => true, 'checked_at' => now()->toIso8601String(), 'forms' => $found['forms']]]);

                return empty($settings['page_id']) ? ['page_id' => $pageId, 'page_name' => $settings['pages'][$pageId]['name']] + $settings : $settings;
            });
            $ready = $row->status === 'not_configured' && ($token !== '' || ! empty($secrets['app_secret']));
            DB::table('integration_connections')->where('tenant_id', $tenantId)->where('id', $row->id)->update([
                'external_account_id' => $settings['page_id'],
                'status' => $ready ? 'connected' : $row->status,
                'updated_at' => now(),
            ] + ($found['token'] !== '' ? ['credentials_encrypted' => $vault->mergeAndEncrypt($secrets, ['page_token_'.$pageId => $found['token']])] : []));
            $this->startMetaPull($tenantId, (int) $row->id, $pageId);

            return redirect()->route('workspace.integrations.provider', ['provider' => 'meta_ads'])->with('status', 'Added to Meta Lead Ads.');
        }

        if (! empty($input['manual_ad_account_id'])) {
            $accountId = Str::start((string) $input['manual_ad_account_id'], 'act_');
            MetaPages::changeSettings((int) $row->id, static function (array $settings) use ($accountId, $input): array {
                $settings['ad_accounts'][$accountId] = ['id' => $accountId, 'name' => trim((string) ($input['manual_ad_account_name'] ?? '')) ?: 'Ad Account '.$accountId, 'status' => 'ACTIVE'];

                return empty($settings['ad_account_id']) ? ['ad_account_id' => $accountId] + $settings : $settings;
            });

            return redirect()->route('workspace.integrations.provider', ['provider' => 'meta_ads'])->with('status', 'Added to Meta Lead Ads.');
        }

        if ($token === '') {
            throw ValidationException::withMessages(['access_token' => 'Save your System User Access Token first before discovering Pages & Instant Forms.']);
        }

        return $this->metaChecked(MetaAssets::sync($row, $token), $tenantId, (int) $row->id);
    }

    public function destroyMetaPage(
        Request $request,
        string $connection,
        string $pageId,
        TenantContext $context,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();
        if ($blocked = $this->ensureProviderAllowedOnPlan($tenantId, 'meta_ads')) {
            return $blocked;
        }

        $row = DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->where('provider', 'meta_ads')
            ->where('public_id', $connection)
            ->firstOrFail();

        $removedName = (string) (MetaPages::of($row)[$pageId]['name'] ?? $pageId);
        $settings = MetaPages::changeSettings((int) $row->id, static function (array $settings) use ($pageId): array {
            unset($settings['pages'][$pageId]);
            if (($settings['page_id'] ?? '') === $pageId) {
                $next = reset($settings['pages']) ?: [];
                $settings = ['page_id' => (string) ($next['id'] ?? ''), 'page_name' => (string) ($next['name'] ?? '')] + $settings;
            }

            return $settings;
        });
        DB::table('integration_connections')->where('tenant_id', $tenantId)->where('id', $row->id)
            ->update(['external_account_id' => ($settings['page_id'] ?? '') ?: null, 'updated_at' => now()]);

        return redirect()
            ->route('workspace.integrations.provider', ['provider' => 'meta_ads'])
            ->with('status', 'Facebook Page '.$removedName.' removed.');
    }

    public function destroyMetaAdAccount(
        Request $request,
        string $connection,
        string $accountId,
        TenantContext $context,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();
        if ($blocked = $this->ensureProviderAllowedOnPlan($tenantId, 'meta_ads')) {
            return $blocked;
        }

        $row = DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->where('provider', 'meta_ads')
            ->where('public_id', $connection)
            ->firstOrFail();

        $normId = Str::start($accountId, 'act_');
        MetaPages::changeSettings((int) $row->id, static function (array $settings) use ($accountId, $normId): array {
            unset($settings['ad_accounts'][$accountId], $settings['ad_accounts'][$normId]);

            return in_array($settings['ad_account_id'] ?? '', [$accountId, $normId], true) ? ['ad_account_id' => ''] + $settings : $settings;
        });

        return redirect()
            ->route('workspace.integrations.provider', ['provider' => 'meta_ads'])
            ->with('status', 'Ad account '.$normId.' removed.');
    }

    public function toggleMetaAdAccount(
        Request $request,
        string $connection,
        string $accountId,
        TenantContext $context,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();
        if ($blocked = $this->ensureProviderAllowedOnPlan($tenantId, 'meta_ads')) {
            return $blocked;
        }

        $row = DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->where('provider', 'meta_ads')
            ->where('public_id', $connection)
            ->firstOrFail();

        $enabled = $request->boolean('enabled');
        $normId = Str::start($accountId, 'act_');
        $label = $normId;
        MetaPages::changeSettings((int) $row->id, static function (array $settings) use ($accountId, $normId, $enabled, &$label): array {
            $key = isset($settings['ad_accounts'][$accountId]) ? $accountId : $normId;
            abort_unless(is_array($settings['ad_accounts'][$key] ?? null), 404);
            $settings['ad_accounts'][$key]['enabled'] = $enabled;
            $label = (string) ($settings['ad_accounts'][$key]['name'] ?? $normId);

            return $settings;
        });

        return redirect()
            ->route('workspace.integrations.provider', ['provider' => 'meta_ads'])
            ->with('status', $label.' turned '.($enabled ? 'ON' : 'OFF').'.');
    }

    public function subscribeMetaPage(
        Request $request,
        string $connection,
        string $pageId,
        TenantContext $context,
        IntegrationCredentialVault $vault,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();
        if ($blocked = $this->ensureProviderAllowedOnPlan($tenantId, 'meta_ads')) {
            return $blocked;
        }

        $row = DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->where('provider', 'meta_ads')
            ->where('public_id', $connection)
            ->firstOrFail();

        $token = MetaPages::token($vault->decrypt($row->credentials_encrypted), $pageId);
        if ($token === '') {
            throw ValidationException::withMessages(['access_token' => 'Save your System User Access Token before subscribing a Page.']);
        }

        try {
            $response = MetaGraph::client($token)->asForm()->post(MetaGraph::url($pageId, 'subscribed_apps'), ['subscribed_fields' => 'leadgen']);
            $trouble = $response->successful() ? null : MetaGraph::trouble($response);
        } catch (ConnectionException $exception) {
            $trouble = MetaGraph::unreachable($exception);
        }
        if ($trouble !== null) {
            return redirect()
                ->route('workspace.integrations.provider', ['provider' => 'meta_ads'])
                ->withErrors(['meta' => 'The page could not be subscribed. '.$trouble['message'].(MetaPages::fetches(MetaPages::of($row), $pageId) ? ' New leads still come in with the regular check.' : '')]);
        }

        $name = $this->switchMetaPage($row, $pageId, true, ['subscribed' => true]);

        return redirect()
            ->route('workspace.integrations.provider', ['provider' => 'meta_ads'])
            ->with('status', $name.' subscribed to leadgen webhooks.');
    }

    public function toggleMetaForm(
        Request $request,
        string $connection,
        string $pageId,
        TenantContext $context,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();
        if ($blocked = $this->ensureProviderAllowedOnPlan($tenantId, 'meta_ads')) {
            return $blocked;
        }

        $row = DB::table('integration_connections')
            ->where('tenant_id', $tenantId)
            ->where('provider', 'meta_ads')
            ->where('public_id', $connection)
            ->firstOrFail();

        $input = $request->validate([
            'form_id' => ['required', 'regex:/\A\d{1,25}\z/'],
            'capture' => ['required', 'boolean'],
        ]);

        $formId = (string) $input['form_id'];
        $capture = (bool) $input['capture'];
        $name = 'Instant Form · '.$formId;
        MetaPages::change((int) $row->id, static function (array $pages) use ($pageId, $formId, $capture, &$name): array {
            abort_unless(isset($pages[$pageId]), 404);
            $form = ['capture' => $capture] + ($pages[$pageId]['forms'][$formId] ?? []) + ['id' => $formId, 'name' => $name, 'status' => 'ACTIVE'];
            $name = (string) $form['name'];
            $pages[$pageId]['forms'][$formId] = $form;

            return $pages;
        });
        MetaForms::switchMapping($tenantId, (int) $row->id, $formId, $capture);
        if ($capture) {
            MetaAutoSync::restart((int) $row->id, [$formId]);
            $this->startMetaPull($tenantId, (int) $row->id, $pageId, $formId);
        }

        return redirect()
            ->route('workspace.integrations.provider', ['provider' => 'meta_ads', 'open_forms' => $pageId])
            ->with('status', $name.' capture '.($capture ? 'enabled' : 'paused').'.');
    }

    private function startMetaPull(int $tenantId, int $id, ?string $page = null, ?string $form = null): void
    {
        $row = DB::table('integration_connections')->where('tenant_id', $tenantId)->where('id', $id)->first();
        if ($row) {
            PullMetaLeads::start($row, $page, false, $form);
            QueuePump::afterResponse('integrations');
        }
    }

    /** Switches "new leads by themselves" of one page. Switched on, it starts with the last 24 hours. */
    public function toggleMetaPage(Request $request, string $connection, string $pageId, TenantContext $context): RedirectResponse
    {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();
        if ($blocked = $this->ensureProviderAllowedOnPlan($tenantId, 'meta_ads')) {
            return $blocked;
        }
        $row = DB::table('integration_connections')->where('tenant_id', $tenantId)
            ->where('provider', 'meta_ads')->where('public_id', $connection)->firstOrFail();
        abort_unless(isset(MetaPages::of($row)[$pageId]), 404);
        $on = (bool) $request->validate(['auto' => ['required', 'boolean']])['auto'];
        $name = $this->switchMetaPage($row, $pageId, $on);

        return redirect()->route('workspace.integrations.provider', ['provider' => 'meta_ads'])
            ->with('status', $on ? 'New leads of '.$name.' now come in by themselves.' : 'New leads of '.$name.' are no longer brought in.');
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return string the name of the page
     */
    private function switchMetaPage(object $row, string $pageId, bool $on, array $facts = []): string
    {
        $before = MetaPages::of($row);
        $page = [];
        MetaPages::change((int) $row->id, static function (array $pages) use ($pageId, $on, $facts, &$page): array {
            $pages = MetaPages::with($pages, [$pageId => ['auto' => $on] + ($on ? ['enabled' => true] : []) + $facts]);
            $page = $pages[$pageId];

            return $pages;
        });
        if ($on) {
            if (! MetaPages::fetches($before, $pageId)) {
                MetaAutoSync::restart((int) $row->id, array_keys($page['forms']));
            }
            $this->startMetaPull((int) $row->tenant_id, (int) $row->id, $pageId);
        }

        return (string) $page['name'];
    }

    /**
     * Back to the Meta Lead Ads screen after its token was checked.
     *
     * @param  array{ok: bool, message: string}  $result
     */
    private function metaChecked(array $result, int $tenantId, int $connectionId): RedirectResponse
    {
        if ($result['ok']) {
            $this->startMetaPull($tenantId, $connectionId);
        }
        $back = redirect()->route('workspace.integrations.provider', ['provider' => 'meta_ads']);

        return $result['ok'] ? $back->with('status', $result['message']) : $back->withErrors(['meta' => $result['message']]);
    }

    public function backfillMetaLeads(Request $request, string $connection, string $pageId, TenantContext $context): RedirectResponse|JsonResponse
    {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();
        if ($blocked = $this->ensureProviderAllowedOnPlan($tenantId, 'meta_ads')) {
            return $blocked;
        }
        $row = DB::table('integration_connections')->where('tenant_id', $tenantId)
            ->where('provider', 'meta_ads')->where('public_id', $connection)->firstOrFail();
        abort_unless(isset(json_decode($row->settings ?? '{}', true)['pages'][$pageId]), 404);
        if (! PullMetaLeads::start($row, $pageId, true)) {
            throw ValidationException::withMessages(['meta' => 'Connect Meta and enable capture on at least one form first.']);
        }
        QueuePump::afterResponse('integrations');
        $message = 'Fetching the last 30 days. Existing leads will be skipped.';

        return $request->expectsJson() ? response()->json(['message' => $message], 202)
            : redirect()->route('workspace.integrations.provider', ['provider' => 'meta_ads', 'connection' => $connection])->with('status', $message);
    }

    public function retryFailedConversions(
        Request $request,
        TenantContext $context,
        ConversionOutbox $outbox,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();

        $input = $request->validate([
            'connection_id' => ['nullable', 'ulid'],
            'delivery_id' => ['nullable', 'ulid'],
            'provider' => ['nullable', Rule::in(['meta_capi', 'google_oci'])],
        ]);

        $connId = null;
        $connPublicId = null;
        $provider = $input['provider'] ?? null;
        if ($provider !== null && ($blocked = $this->ensureProviderAllowedOnPlan($tenantId, $provider))) {
            return $blocked;
        }
        if ($provider === null && ! $this->hasMetaPlanEntitlement($tenantId) && ! $this->hasGooglePlanEntitlement($tenantId)) {
            return redirect()->route('workspace.integrations.index')
                ->withErrors(['plan' => 'Conversion retries are not included in your current plan. Upgrade in Plan & Billing to unlock them.']);
        }
        if (! empty($input['connection_id'])) {
            $conn = DB::table('integration_connections')
                ->where('tenant_id', $tenantId)
                ->where('public_id', $input['connection_id'])
                ->firstOrFail();
            if ($blocked = $this->ensureProviderAllowedOnPlan($tenantId, (string) $conn->provider)) {
                return $blocked;
            }
            $connId = (int) $conn->id;
            $connPublicId = (string) $conn->public_id;
            $provider = (string) $conn->provider;
        }

        $allowedRetryProviders = [];
        if ($provider !== null) {
            $allowedRetryProviders = [$provider];
        } else {
            if ($this->hasMetaPlanEntitlement($tenantId)) {
                $allowedRetryProviders[] = 'meta_capi';
            }
            if ($this->hasGooglePlanEntitlement($tenantId)) {
                $allowedRetryProviders[] = 'google_oci';
            }
        }

        $count = $outbox->retryFailed($tenantId, $connId, $input['delivery_id'] ?? null, $allowedRetryProviders);
        $msg = $count > 0
            ? 'Retried '.$count.' failed conversion delivery(s).'
            : 'No rejected conversion deliveries waiting for retry.';

        if ($provider !== null && in_array($provider, ['meta_capi', 'google_oci'], true)) {
            return redirect()
                ->route('workspace.integrations.provider', array_filter(['provider' => $provider, 'connection' => $connPublicId]))
                ->with('status', $msg);
        }

        return redirect()
            ->route('workspace.integrations.index', ['tab' => 'deliveries'])
            ->with('status', $msg);
    }

    public function destroyConnection(
        Request $request,
        string $provider,
        string $connection,
        TenantContext $context,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();

        DB::transaction(function () use ($tenantId, $provider, $connection): void {
            $query = DB::table('integration_connections')->where('tenant_id', $tenantId)
                ->where('provider', $provider)->where('public_id', $connection);
            $query->lockForUpdate()->firstOrFail();

            $query->update([
                'status' => 'paused',
                'credentials_encrypted' => null,
                'external_account_id' => null,
                'site_key' => null,
                'last_check_status' => null,
                'last_check_message' => null,
                'updated_at' => now(),
            ]);
        }, 3);

        return redirect()
            ->route('workspace.integrations.provider', ['provider' => $provider])
            ->with('status', 'Connection disconnected. Delivery history has been retained.');
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function ensureSingletonConnection(
        int $tenantId,
        string $provider,
        array $meta,
        IntegrationCredentialVault $vault,
        int $userId,
    ): object {
        return DB::transaction(function () use ($tenantId, $provider, $meta, $vault, $userId): object {
            DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->firstOrFail();
            $existing = DB::table('integration_connections')
                ->where('tenant_id', $tenantId)
                ->where('provider', $provider)
                ->orderBy('id')
                ->first();
            if ($existing !== null) {
                return $existing;
            }

            $initialSecrets = match ($provider) {
                'meta_ads' => ['verify_token' => IntegrationCredentialVault::generateToken('meta_verify_')],
                'google_ads' => ['google_key' => IntegrationCredentialVault::generateToken('gkey_')],
                default => [],
            };
            $initialSettings = [];
            if (isset($meta['default_stages'])) {
                $initialSettings['stage_mappings'] = $meta['default_stages'];
                $initialSettings['currency'] = 'INR';
                $initialSettings['lead_scope'] = 'provider_only';
                $initialSettings['require_consent'] = true;
            }

            $now = now();
            $id = DB::table('integration_connections')->insertGetId([
                'public_id' => (string) Str::ulid(),
                'tenant_id' => $tenantId,
                'provider' => $provider,
                'name' => (string) $meta['name'],
                'status' => 'not_configured',
                'settings' => $initialSettings !== [] ? json_encode($initialSettings, JSON_THROW_ON_ERROR) : null,
                'credentials_encrypted' => $vault->mergeAndEncrypt([], $initialSecrets),
                'created_by' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if (! empty($meta['default_fields'])) {
                DB::table('integration_form_mappings')->insert([
                    'public_id' => (string) Str::ulid(),
                    'tenant_id' => $tenantId,
                    'connection_id' => $id,
                    'external_form_id' => $provider === 'meta_ads' ? 'meta-instant-form' : 'google-lead-asset',
                    'form_name' => $meta['name'].' Default Mapping',
                    'status' => 'creating_leads',
                    'field_map' => json_encode($meta['default_fields'], JSON_THROW_ON_ERROR),
                    'sample_payload' => json_encode($meta['sample_fields'] ?? [], JSON_THROW_ON_ERROR),
                    'version' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            return DB::table('integration_connections')
                ->where('tenant_id', $tenantId)
                ->where('id', $id)
                ->firstOrFail();
        });
    }

    /**
     * @param  array<string, string>  $secrets
     * @return array<string, string>
     */
    private function buildEndpointsForConnection(string $provider, ?object $connection, array $secrets): array
    {
        if ($connection === null) {
            return [
                'oauth_redirect' => route('workspace.integrations.google.oauth.callback'),
            ];
        }

        if (in_array($provider, IntegrationCatalog::SITE_PROVIDERS, true) && ! empty($connection->site_key)) {
            $scriptSrc = route('public.integrations.capture-js', ['siteKey' => $connection->site_key]);
            $webhookUrl = route('public.integrations.server-webhook', ['provider' => $provider, 'connection' => $connection->public_id]);
            $revealed = session('revealed_secret');
            $sampleKey = (is_array($revealed) && ($revealed['kind'] ?? '') === 'webhook_secret' && ! empty($revealed['value']))
                ? (string) $revealed['value']
                : '<YOUR_WEBHOOK_KEY>';

            $scriptTag = '<script src="'.$scriptSrc.'" async></script>';
            $wpHeadSnippet = "add_action('wp_head', function () {\n    echo '".str_replace("'", "\\'", $scriptTag)."';\n});";
            $wpPhpSnippet = "wp_remote_post('{$webhookUrl}', [\n    'timeout' => 10,\n    'headers' => [\n        'Content-Type' => 'application/json',\n        'X-Atelier-Webhook-Key' => '{$sampleKey}',\n    ],\n    'body' => wp_json_encode([\n        'plugin' => 'custom_wp',\n        'form_id' => 'wp-custom-enquiry',\n        'page_url' => esc_url_raw(wp_get_referer() ?: home_url('/')),\n        'name' => sanitize_text_field(\$_POST['name'] ?? ''),\n        'phone' => sanitize_text_field(\$_POST['phone'] ?? ''),\n        'email' => sanitize_email(\$_POST['email'] ?? ''),\n        'message' => sanitize_textarea_field(\$_POST['message'] ?? ''),\n    ]),\n]);";

            return [
                'script_src' => $scriptSrc,
                'script_tag' => $scriptTag,
                'capture_url' => route('public.integrations.site-capture', ['siteKey' => $connection->site_key]),
                'webhook_url' => $webhookUrl,
                'curl_example' => "curl -X POST \"{$webhookUrl}\" \\\n  -H \"Content-Type: application/json\" \\\n  -H \"X-Atelier-Webhook-Key: {$sampleKey}\" \\\n  -d '{\"name\":\"Asha Verma\",\"phone\":\"+919876543210\",\"email\":\"asha@example.com\",\"message\":\"3BHK interior BOQ estimate\",\"utm_source\":\"website\"}'",
                'wp_head_snippet' => $wpHeadSnippet,
                'wp_php_snippet' => $wpPhpSnippet,
            ];
        }

        if ($provider === 'meta_ads') {
            return [
                'webhook_url' => route('public.integrations.meta.verify', ['connection' => $connection->public_id]),
            ];
        }

        if ($provider === 'google_ads') {
            return [
                'webhook_url' => route('public.integrations.google.webhook', ['connection' => $connection->public_id]),
            ];
        }

        return [
            'oauth_redirect' => route('workspace.integrations.google.oauth.callback'),
            'graph_endpoint' => $provider === 'meta_capi'
                ? MetaGraph::url($connection->external_account_id ?: '{dataset-id}', 'events')
                : 'https://datamanager.googleapis.com/v1/events:ingest',
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, array{present: bool, masked: string}>  $maskedSecrets
     * @return array{steps: list<array{title: string, done: bool, hint: string}>, can_enable: bool}
     */
    private function evaluateGoogleChecklist(?object $connection, array $settings, array $maskedSecrets): array
    {
        $step1 = (bool) ($maskedSecrets['oauth_refresh_token']['present'] ?? false);
        $step2 = ! empty($settings['customer_id']) || ($connection !== null && ! empty($connection->external_account_id));
        $mappedStages = is_array($settings['stage_mappings'] ?? null) ? array_filter($settings['stage_mappings']) : [];
        $step3 = count($mappedStages) > 0;
        $step4 = $connection !== null && $connection->status === 'connected';

        return [
            'can_enable' => $step1 && $step2 && $step3,
            'steps' => [
                ['title' => 'Sign in with Google', 'done' => $step1, 'hint' => 'Web OAuth client with Data Manager API scope authorized.'],
                ['title' => 'Add Google Ads account', 'done' => $step2, 'hint' => '10-digit Google Ads customer ID that owns conversion actions.'],
                ['title' => 'Map stages to actions', 'done' => $step3, 'hint' => 'At least one BOQ stage mapped to a conversion action ID.'],
                ['title' => 'Switch uploads on', 'done' => $step4, 'hint' => 'Enable live conversion uploads and run Validate sample payload.'],
            ],
        ];
    }

    private function normalizeOrigin(string $raw): string
    {
        $trimmed = trim($raw);
        if (! str_contains($trimmed, '://')) {
            $trimmed = 'https://'.$trimmed;
        }
        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($trimmed, PHP_URL_HOST));
        $port = parse_url($trimmed, PHP_URL_PORT);
        $user = parse_url($trimmed, PHP_URL_USER);
        $pass = parse_url($trimmed, PHP_URL_PASS);

        // "not a url" used to be saved as the website "https://not a url", which no browser can ever send from.
        $named = preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $host) === 1 && strlen($host) <= 253;
        $local = app()->environment(['local', 'testing']) && ($host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP) !== false);
        if ((! $named && ! $local) || ! in_array($scheme, ['https', 'http'], true) || $user !== null || $pass !== null) {
            throw ValidationException::withMessages(['origin' => 'Enter a valid website address such as https://studio.example.com.']);
        }
        if (! app()->environment(['local', 'testing']) && $scheme !== 'https') {
            throw ValidationException::withMessages(['origin' => 'Use an HTTPS website origin.']);
        }
        if (! app()->environment(['local', 'testing']) && $port !== null && ! in_array((int) $port, [80, 443], true)) {
            throw ValidationException::withMessages(['origin' => 'Custom ports are not allowed for website origins.']);
        }

        return $scheme.'://'.$host.($port ? ':'.$port : '');
    }

    /**
     * @return list<string>
     */
    private function parseAliasOrigins(string $raw): array
    {
        $lines = preg_split('/[\r\n,]+/', $raw) ?: [];
        $clean = [];
        foreach ($lines as $line) {
            $item = trim($line);
            if ($item === '') {
                continue;
            }
            $clean[] = $this->normalizeOrigin($item);
        }

        return array_values(array_unique($clean));
    }

    /**
     * @return list<string>
     */
    private function allowedProvidersForFlags(bool $metaPlanIncluded, bool $googlePlanIncluded): array
    {
        $allowed = ['website', 'wordpress'];
        if ($metaPlanIncluded) {
            $allowed[] = 'meta_ads';
            $allowed[] = 'meta_capi';
        }
        if ($googlePlanIncluded) {
            $allowed[] = 'google_ads';
            $allowed[] = 'google_oci';
        }

        return $allowed;
    }

    private function ensureProviderAllowedOnPlan(int $tenantId, string $provider): ?RedirectResponse
    {
        if (in_array($provider, ['meta_ads', 'meta_capi'], true) && ! $this->hasMetaPlanEntitlement($tenantId)) {
            return redirect()->route('workspace.integrations.index')
                ->withErrors(['plan' => 'Meta Ads & Conversions API are not included in your current plan. Upgrade in Plan & Billing to unlock them.']);
        }
        if (in_array($provider, ['google_ads', 'google_oci'], true) && ! $this->hasGooglePlanEntitlement($tenantId)) {
            return redirect()->route('workspace.integrations.index')
                ->withErrors(['plan' => 'Google Ads & Offline Conversions are not included in your current plan. Upgrade in Plan & Billing to unlock them.']);
        }

        return null;
    }

    private function hasMetaPlanEntitlement(int $tenantId): bool
    {
        return (bool) (IntegrationPlan::activePlanVersion($tenantId)->meta_integration ?? false);
    }

    private function hasGooglePlanEntitlement(int $tenantId): bool
    {
        return (bool) (IntegrationPlan::activePlanVersion($tenantId)->google_integration ?? false);
    }

    private function httpClient(): PendingRequest
    {
        $options = [];
        $xamppBundle = 'c:/xampp/apache/bin/curl-ca-bundle.crt';
        if (ini_get('curl.cainfo') === '' && ini_get('openssl.cafile') === '' && is_file($xamppBundle)) {
            $options['verify'] = $xamppBundle;
        }

        return Http::timeout(15)->connectTimeout(6)->withoutRedirecting()->withOptions($options);
    }

    /**
     * @return array{ok: bool, path: ?string, message: string}
     */
    private function verifyLiveSiteScript(string $origin, string $siteKey): array
    {
        if ($origin === '' || ! str_starts_with($origin, 'https://') || $siteKey === '') {
            return [
                'ok' => false,
                'path' => null,
                'message' => 'Enter a valid HTTPS primary website origin before checking installation.',
            ];
        }

        $host = strtolower((string) parse_url($origin, PHP_URL_HOST));
        $port = parse_url($origin, PHP_URL_PORT);
        $user = parse_url($origin, PHP_URL_USER);
        $pass = parse_url($origin, PHP_URL_PASS);
        if ($host === '' || $user !== null || $pass !== null || ($port !== null && (int) $port !== 443)) {
            return ['ok' => false, 'path' => null, 'message' => 'Only standard HTTPS (port 443) website origins are allowed.'];
        }

        try {
            $pinnedIp = app(AiConnectionStore::class)->assertSafePublicHttpsUrl($origin, false);
        } catch (ValidationException $e) {
            return [
                'ok' => false,
                'path' => null,
                'message' => $e->validator->errors()->first() ?: 'Blocked non-public website host.',
            ];
        }

        if (! is_string($pinnedIp) || $pinnedIp === '') {
            return [
                'ok' => false,
                'path' => null,
                'message' => 'Could not resolve a public IP address for this website origin.',
            ];
        }

        $formattedIp = str_contains($pinnedIp, ':') ? '['.$pinnedIp.']' : $pinnedIp;
        $needle = 'capture/'.$siteKey.'/forms.js';
        foreach (['/', '/contact', '/contact.html'] as $path) {
            try {
                $response = $this->httpClient()
                    ->timeout(8)
                    ->withoutRedirecting()
                    ->withOptions([
                        'curl' => [
                            CURLOPT_RESOLVE => ["{$host}:443:{$formattedIp}"],
                        ],
                        'progress' => static function (int|float $dlTotal, int|float $dlNow): void {
                            if ($dlNow > 524288 || $dlTotal > 524288) {
                                throw new \RuntimeException('Website HTML response exceeded maximum allowed size.');
                            }
                        },
                    ])
                    ->withHeaders(['User-Agent' => 'AtelierBOQ-SiteCheck/1.0'])
                    ->get($origin.$path);
                if ($response->successful() && str_contains(substr($response->body(), 0, 524288), $needle)) {
                    return [
                        'ok' => true,
                        'path' => $path,
                        'message' => "Script verified live on {$origin}{$path}.",
                    ];
                }
            } catch (\Throwable) {
                // Try next candidate path.
            }
        }

        return [
            'ok' => false,
            'path' => null,
            'message' => "Script not found on {$origin} (checked /, /contact, /contact.html). Paste the <script> tag before </head> and try again.",
        ];
    }
}
