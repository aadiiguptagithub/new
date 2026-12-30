@use('App\Domain\Integrations\IntegrationCatalog')
@php
    $sampleValues = ['Aarav Khanna', 'aarav@example.test', '+919811223344', '3BHK interior BOQ estimate'];
    $stageLabels = ['New Lead', 'Qualified', 'Deal Won', 'Lost'];
    $liveSlugs = [
        'metaLead' => 'meta_ads',
        'metaCapi' => 'meta_capi',
        'website' => 'website',
        'googleLead' => 'google_ads',
        'googleConv' => 'google_oci',
        'wordpress' => 'wordpress',
    ];
    $brandByLabId = [
        'metaLead' => 'meta',
        'metaCapi' => 'meta',
        'website' => 'website',
        'googleLead' => 'google',
        'googleConv' => 'google',
        'wordpress' => 'wordpress',
    ];
    $archDetails = [
        'metaLead' => [
            'title' => 'Meta Lead Ads — Laravel 13 Architecture',
            'subtitle' => 'Instant Form → check every minute (cron) or every 5 minutes (visits) → Graph API '.config('services.meta.graph_version').' → BOQ lead',
            'points' => [
                'MetaAutoSync asks each page once for the lead totals of its forms and fetches only a form whose total moved, so one small request covers up to 100 forms. The server cron job does this every minute; without it any request does it every 5 minutes, after its answer was sent.',
                'What was already looked for is kept in integration_connections.sync_state. A stopped server, a lost job or an expired token loses no lead: the next check goes on where the last one ended.',
                'Optional and faster: Meta announces a lead to the webhook, which verifies X-Hub-Signature-256 with the App Secret. FetchMetaLeadgenJob then reads that single lead.',
                'Every answer of the form is kept: name, phone, email and city go to their own fields and all custom questions to the requirements of the lead. Campaign, ad set, ad and form are saved with it, and a lead is never added twice (unique tenant_id, connection_id, external_event_id).',
            ],
        ],
        'metaCapi' => [
            'title' => 'Meta Conversions API — Laravel 13 Architecture',
            'subtitle' => 'Committed BOQ stage transition → MySQL outbox → Graph API '.config('services.meta.graph_version').' POST /{dataset-id}/events',
            'points' => [
                'Fires after commit when an eligible lead moves into a mapped pipeline status, writing an immutable event_key (lead_public_id:EventName) to integration_conversion_deliveries so each lead reports each funnel event at most once.',
                'Transmits action_source=system_generated and custom_data.event_source=crm with unhashed Meta 15–17 digit lead_id (when present), unhashed fbc/fbp cookies, and SHA-256 hashed email, phone, name, city, country, and CRM external_id.',
                'Isolates test verification via Meta Test Event Code on Send test event without marking real studio conversions as test traffic, and never uploads leads that refused consent.',
            ],
        ],
        'website' => [
            'title' => 'Website Capture — Laravel 13 Architecture',
            'subtitle' => '1-script form discovery (/capture/{siteKey}/forms.js), CORS origin allowlist & authenticated server webhook',
            'points' => [
                'Serves a zero-dependency browser script that preserves first-touch & last-touch UTMs, gclid/gbraid/wbraid, fbclid/fbc/fbp, and Google Ads ValueTrack parameters across page navigation.',
                'Enforces strict Origin / alias validation against your registered domain, automatically skips login/password/search/cart/checkout forms, and strips sensitive secret/token fields server-side.',
                'Supports direct server-to-server JSON POSTs to /webhooks/lead-intake/website/{connection} authenticated with X-Atelier-Webhook-Key in constant time.',
            ],
        ],
        'googleLead' => [
            'title' => 'Google Ads Lead Forms — Laravel 13 Architecture',
            'subtitle' => 'Per-account webhook URL → constant-time google_key verification → gclid & user_column_data mapping',
            'points' => [
                'Issues an isolated webhook endpoint and encrypted google_key per connected Google Ads account or campaign.',
                'Verifies google_key with hash_equals(), maps gcl_id to gclid plus campaign_id/adgroup_id/creative_id, and maps standard & custom user_column_data fields into Atelier BOQ.',
                'Isolates Google Ads "Send test data" payloads (is_test: true) as test_verified receipts so test pings never pollute live studio leads.',
            ],
        ],
        'googleConv' => [
            'title' => 'Google Ads Conversions — Laravel 13 Architecture',
            'subtitle' => 'Single-use OAuth 2.0 state → MySQL-locked refresh token → Data Manager API v1 events:ingest',
            'points' => [
                'Validates single-use OAuth state tokens from MySQL cache bound to (tenant_id, user_id, connection_public_id) before exchanging authorization codes for offline Data Manager tokens.',
                'Serializes access-token refresh using MySQL Cache::lock() and uploads click conversions (gclid/gbraid/wbraid) plus SHA-256 hex-encoded Enhanced Conversion email/phone identifiers.',
                'Supports non-billable validateOnly: true staging verification before live conversion uploads are switched on.',
            ],
        ],
        'wordpress' => [
            'title' => 'WordPress Forms — Laravel 13 Architecture',
            'subtitle' => 'Contact Form 7, WPForms, Elementor, Gravity Forms & custom coded HTML/PHP forms',
            'points' => [
                'Captures AJAX & standard form submissions automatically via wp_head script (including custom coded WordPress templates) while stripping *_nonce, _wpcf7_*, and honeypot fields.',
                'Provides ready-to-paste wp_head and wp_remote_post() PHP snippets authenticated with X-Atelier-Webhook-Key for server-side hooks.',
                'Preserves full landing page URL, page title, referrer, UTMs, and Google/Meta click IDs on every enquiry.',
            ],
        ],
    ];
    $requestedConnector = (string) request()->query('connector', '');
    $validIds = array_column($labProviders, 'id');
    $initialActiveId = in_array($requestedConnector, $validIds, true) ? $requestedConnector : ($validIds[0] ?? 'metaLead');
@endphp

@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => 'Integration Setup Lab & Laravel Guide',
    'breadcrumbTitle' => 'Setup Lab',
    'description' => 'Focused setup walkthrough, field or stage mapping simulator, sample JSON payloads, and Laravel 13 architecture guide for your selected integration.',
])
    @slot('pageBeforeHeading')
        <nav class="intg-breadcrumb" aria-label="Breadcrumb">
            <a href="{{ route('workspace.integrations.index') }}"><x-icon name="back" />Back to Integrations</a>
        </nav>
    @endslot

    @slot('pageStatus')
        <span class="intg-connected-pill" data-lab-active-pill>
            <span class="intg-status-dot is-connected" aria-hidden="true"></span>
            <span data-lab-active-name>{{ collect($labProviders)->firstWhere('id', $initialActiveId)['name'] ?? 'Setup Guide' }}</span>
        </span>
    @endslot

    @slot('pageActions')
        <a class="button button-primary" href="{{ route('workspace.integrations.index') }}">
            <x-icon name="plug" />All Integrations
        </a>
    @endslot

    <div class="stack" data-intg-lab-root data-lab-initial="{{ $initialActiveId }}">
        {{-- Clean Horizontal Connector Switcher Pill Bar (Shows active connector clearly, switches focus cleanly) --}}
        <div class="intg-lab-switcher" role="tablist" aria-label="Select integration guide">
            @foreach($labProviders as $provTab)
                @php
                    $isInitial = $provTab['id'] === $initialActiveId;
                @endphp
                <button
                    type="button"
                    role="tab"
                    class="intg-lab-pill {{ $isInitial ? 'is-active' : '' }}"
                    aria-selected="{{ $isInitial ? 'true' : 'false' }}"
                    data-lab-select="{{ $provTab['id'] }}"
                    data-lab-title="{{ $provTab['name'] }}"
                >
                    @include('workspace.integrations.brand-icon', ['brand' => $brandByLabId[$provTab['id']] ?? 'website'])
                    <span class="intg-lab-pill-copy">
                        <strong>{{ $provTab['name'] }}</strong>
                        <small data-lab-badge="{{ $provTab['id'] }}">{{ $provTab['direction'] }}</small>
                    </span>
                </button>
            @endforeach
        </div>

        {{-- Focused Single-Connector Workspace (Only the opened connector is shown!) --}}
        @foreach($labProviders as $prov)
            @php
                $isActivePane = $prov['id'] === $initialActiveId;
                $isLead = $prov['kind'] === 'lead';
                $liveSlug = $liveSlugs[$prov['id']] ?? 'website';
                $arch = $archDetails[$prov['id']] ?? ['title' => $prov['name'], 'subtitle' => $prov['summary'], 'points' => []];
                $endpointText = $prov['id'] === 'googleConv'
                    ? $oauthCallbackUrl
                    : ($prov['id'] === 'metaCapi' ? $prov['endpoint'] : $formsHostUrl.$prov['endpoint']);
                if ($prov['id'] === 'metaLead' && $metaWebhookUrl !== null) {
                    $endpointText = $metaWebhookUrl;
                }
                $providerPayload = $isLead
                    ? [
                        'event_id' => 'sample-'.$prov['id'].'-001',
                        'channel' => $prov['id'],
                        'fields' => collect($prov['sourceFields'] ?? [])->mapWithKeys(fn ($f, $i) => [$f[0] => $sampleValues[$i] ?? ''])->all(),
                        'attribution' => [
                            'utm_source' => $prov['id'] === 'metaLead' ? 'facebook' : 'google',
                            'utm_medium' => 'cpc',
                            'campaign_id' => '19568477235',
                            'gclid' => $prov['id'] === 'metaLead' ? null : 'SAMPLE_CLICK_01',
                        ],
                        'ad_data_consent' => 'granted',
                    ]
                    : [
                        'destination' => $prov['name'],
                        'event_name_or_action' => collect($prov['stageValues'] ?? [])->first(fn ($v) => $v !== '') ?: 'QualifiedLead',
                        'action_source' => 'system_generated',
                        'event_source' => 'crm',
                        'lead_event_source' => 'Atelier BOQ',
                        'consent' => 'CONSENT_GRANTED',
                    ];
                $boqPayload = $isLead
                    ? [
                        'lead' => [
                            'name' => $sampleValues[0],
                            'email' => $sampleValues[1],
                            'phone' => $sampleValues[2],
                            'requirements' => $sampleValues[3],
                        ],
                        'source' => $prov['id'] === 'metaLead' ? 'meta' : ($prov['id'] === 'googleLead' ? 'google_ads' : 'organic_website'),
                        'deduplicate' => true,
                        'environment' => 'setup_lab',
                    ]
                    : [
                        'lead_id' => '01JSAMPLEBOQLEAD',
                        'stage' => 'Qualified',
                        'queue_after_commit' => true,
                        'unique_event_key' => '01JSAMPLEBOQLEAD:QualifiedLead',
                    ];
                $providerJson = json_encode($providerPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                $boqJson = json_encode($boqPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            @endphp

            <div
                class="stack"
                data-lab-connector-pane="{{ $prov['id'] }}"
                @if(! $isActivePane) hidden @endif
            >
                {{-- Top Focused Banner for This Specific Connector --}}
                <div class="intg-lab-hero-card">
                    <div class="intg-lab-hero-left">
                        @include('workspace.integrations.brand-icon', ['brand' => $brandByLabId[$prov['id']] ?? 'website'])
                        <div>
                            <div class="row">
                                <h2>{{ $prov['name'] }} Setup Guide</h2>
                                <span class="intg-pill-badge is-discovered" data-lab-status>{{ $prov['direction'] }}</span>
                            </div>
                            <p class="muted">{{ $prov['summary'] }}</p>
                        </div>
                    </div>
                    <div class="row">
                        <a class="button button-primary" href="{{ route('workspace.integrations.provider', $liveSlug) }}">
                            Open {{ $prov['name'] }} live setup <x-icon name="forward" class="icon-inline" />
                        </a>
                    </div>
                </div>

                @isset($checklists[$prov['id']])
                    @include('workspace.integrations.meta-checklist', ['checklist' => $checklists[$prov['id']]])
                @endisset

                {{-- 2-Column Focused Guide: Step-by-Step Checklist & Endpoint (Left) | Interactive Simulator (Right) --}}
                <div class="intg-two-col-cards">
                    <x-card title="Step-by-step live setup" description="Follow these steps to connect and verify {{ $prov['name'] }} in your workspace.">
                        <div class="stack">
                            <ol class="intg-lab-numbered-steps">
                                @foreach($prov['guide'] as $sIdx => $gStep)
                                    <li>
                                        <span class="intg-step-badge">{{ $sIdx + 1 }}</span>
                                        <div>{{ $gStep }}</div>
                                    </li>
                                @endforeach
                            </ol>

                            <div>
                                <strong class="intg-label-sm">ENDPOINT / CALLBACK</strong>
                                <div class="intg-code-block">
                                    <code>{{ $endpointText }}</code>
                                    <button type="button" class="button" data-copy-text="{{ $endpointText }}">
                                        <x-icon name="copy" />Copy
                                    </button>
                                </div>
                            </div>
                        </div>
                    </x-card>

                    <section class="card" data-lab-card="{{ $prov['id'] }}">
                        <div class="card-heading">
                            <div>
                                <h2>Interactive payload &amp; mapping preview</h2>
                                <p class="muted">Test how {{ $prov['name'] }} fields and stages map inside Atelier BOQ.</p>
                            </div>
                        </div>
                        <div class="card-body stack">
                            <div class="intg-lab-steps" role="tablist">
                                <button type="button" role="tab" class="intg-step-btn is-active" aria-selected="true" data-intg-tab-target="step-{{ $prov['id'] }}-1">1. Account fields</button>
                                <button type="button" role="tab" class="intg-step-btn" aria-selected="false" data-intg-tab-target="step-{{ $prov['id'] }}-2">2. {{ $isLead ? 'Field mapping' : 'Stage mapping' }}</button>
                                <button type="button" role="tab" class="intg-step-btn" aria-selected="false" data-intg-tab-target="step-{{ $prov['id'] }}-3">3. Sample JSON</button>
                            </div>

                            <div data-intg-tab-pane="step-{{ $prov['id'] }}-1">
                                <div class="intg-two-col">
                                    @foreach($prov['fields'] as $fSpec)
                                        <label class="field">
                                            <span>{{ $fSpec['label'] }}</span>
                                            @if(isset($fSpec['options']))
                                                <select>
                                                    @foreach($fSpec['options'] as $optPair)
                                                        <option value="{{ $optPair[0] }}" @selected($optPair[0] === $fSpec['demo'])>{{ $optPair[1] }}</option>
                                                    @endforeach
                                                </select>
                                            @else
                                                <input type="text" value="{{ $fSpec['demo'] }}">
                                            @endif
                                        </label>
                                    @endforeach
                                </div>
                            </div>

                            <div data-intg-tab-pane="step-{{ $prov['id'] }}-2" hidden>
                                <div class="intg-map-table">
                                    <div class="intg-map-head">
                                        <span>{{ $isLead ? 'Source field' : 'BOQ lead stage' }}</span>
                                        <span>{{ $isLead ? 'BOQ CRM target' : ($prov['stageLabel'] ?? 'Destination action') }}</span>
                                    </div>
                                    @if($isLead)
                                        @foreach(($prov['sourceFields'] ?? []) as $sf)
                                            <div class="intg-map-row">
                                                <div class="intg-map-src">
                                                    <strong>{{ $sf[1] }}</strong>
                                                    <small><code>{{ $sf[0] }}</code></small>
                                                </div>
                                                <select aria-label="Map {{ $sf[0] }}">
                                                    <option value="name" @selected($sf[2] === 'name')>Lead name</option>
                                                    <option value="email" @selected($sf[2] === 'email')>Email</option>
                                                    <option value="phone" @selected($sf[2] === 'phone')>Phone</option>
                                                    <option value="message" @selected($sf[2] === 'message')>Enquiry / notes</option>
                                                    <option value="ignore">Ignore</option>
                                                </select>
                                            </div>
                                        @endforeach
                                    @else
                                        @foreach($stageLabels as $sIdx => $sLbl)
                                            <div class="intg-map-row">
                                                <div class="intg-map-src"><strong>{{ $sLbl }}</strong></div>
                                                <input type="text" value="{{ $prov['stageValues'][$sIdx] ?? '' }}" placeholder="{{ $prov['stageLabel'] ?? 'Action' }}">
                                            </div>
                                        @endforeach
                                    @endif
                                </div>
                            </div>

                            <div data-intg-tab-pane="step-{{ $prov['id'] }}-3" class="stack" hidden>
                                <div class="intg-modal-tabs" role="tablist">
                                    <button type="button" role="tab" class="intg-modal-tab is-active" aria-selected="true" data-intg-tab-target="json-{{ $prov['id'] }}-p">Provider payload</button>
                                    <button type="button" role="tab" class="intg-modal-tab" aria-selected="false" data-intg-tab-target="json-{{ $prov['id'] }}-b">BOQ normalized record</button>
                                </div>
                                <div data-intg-tab-pane="json-{{ $prov['id'] }}-p">
                                    <pre class="intg-pre">{{ $providerJson }}</pre>
                                </div>
                                <div data-intg-tab-pane="json-{{ $prov['id'] }}-b" hidden>
                                    <pre class="intg-pre">{{ $boqJson }}</pre>
                                </div>
                                <div class="row">
                                    <button type="button" class="button button-primary" data-lab-run="{{ $prov['id'] }}">Simulate payload check</button>
                                    <button type="button" class="button" data-copy-text="{{ $providerJson }}">Copy JSON example</button>
                                </div>
                                <div class="intg-health-banner is-ok" data-lab-outcome hidden>
                                    Sample payload verified for {{ $prov['name'] }} in Setup Lab.
                                </div>
                            </div>
                        </div>
                    </section>
                </div>

                {{-- Focused Laravel 13 Implementation Reference ONLY for This Selected Connector --}}
                <x-card
                    title="Laravel 13 Implementation Reference"
                    :description="$arch['subtitle']"
                >
                    <div class="stack">
                        <h3 class="intg-subhead">{{ $arch['title'] }}</h3>
                        <ol class="intg-lab-numbered-steps">
                            @foreach($arch['points'] as $pIdx => $pt)
                                <li>
                                    <span class="intg-step-badge">{{ $pIdx + 1 }}</span>
                                    <div>{{ $pt }}</div>
                                </li>
                            @endforeach
                        </ol>

                        <details class="intg-alias-toggle">
                            <summary>+ Shared Atelier BOQ security &amp; MySQL idempotency foundation</summary>
                            <div class="intg-mt-sm stack">
                                <p class="muted">
                                    Connector configuration is protected behind Workspace auth, tenant scope, and <code>Permission::ManageCompany</code>, while public receivers run statelessly on <code>{{ $formsHostUrl }}</code> with constant-time signature checks, encrypted credentials via <code>IntegrationCredentialVault</code>, and MySQL unique idempotency keys on <code>integration_webhook_receipts</code> and <code>integration_conversion_deliveries</code>.
                                </p>
                            </div>
                        </details>
                    </div>
                </x-card>
            </div>
        @endforeach
    </div>
@endcomponent
