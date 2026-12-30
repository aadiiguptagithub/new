@use('App\Domain\Crm\LeadSource')
@use('App\Domain\Integrations\IntegrationCatalog')
@use('App\Domain\Integrations\MetaPages')
@use('App\Support\DisplayTime')
@use('Carbon\CarbonImmutable')
@use('Illuminate\Support\Str')
@php
    $connStatus = $activeConnection->status ?? 'not_configured';
    $statusLabel = match ($connStatus) {
        'connected' => 'Connected',
        'paused' => 'Paused',
        'needs_attention' => 'Needs attention',
        default => 'Not set up',
    };
    $isSiteArchetype = $meta['archetype'] === 'site_capture';
    $isAdInbound = $meta['archetype'] === 'ad_inbound';
    $isConversionOutbound = $meta['archetype'] === 'conversion_outbound';
    $isPlanLocked = (in_array($provider, ['meta_ads', 'meta_capi'], true) && ! ($metaPlanIncluded ?? false))
        || (in_array($provider, ['google_ads', 'google_oci'], true) && ! ($googlePlanIncluded ?? false));
@endphp

@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => $meta['name'],
    'breadcrumbTitle' => $meta['name'],
    'description' => $meta['detail_subtitle'],
])
    @slot('pageBeforeHeading')
        <nav class="intg-breadcrumb" aria-label="Breadcrumb">
            <a href="{{ route('workspace.integrations.index') }}"><x-icon name="back" />Integrations</a>
        </nav>
    @endslot

    @slot('pageIdentity')
        @include('workspace.integrations.brand-icon', ['brand' => $meta['brand']])
    @endslot

    @slot('pageStatus')
        <span class="intg-connected-pill">
            <span class="intg-status-dot {{ $connStatus === 'connected' ? 'is-connected' : ($connStatus === 'paused' ? 'is-paused' : ($connStatus === 'needs_attention' ? 'is-attention' : '')) }}" aria-hidden="true"></span>
            <span>{{ $statusLabel }}</span>
        </span>
    @endslot

    @slot('pageActions')
        <a class="button" href="{{ route('workspace.integrations.setup-lab', ['connector' => $meta['lab_id']]) }}#laravel-{{ $meta['lab_id'] }}">
            <x-icon name="code" />Setup guide
        </a>

        @if($isSiteArchetype && $connections->isNotEmpty())
            <x-button type="button" data-dialog-open="add-site-drawer">
                <x-icon name="add" />Add website
            </x-button>
        @endif

        @if(! $isPlanLocked && $provider === 'google_ads')
            <x-button type="button" data-dialog-open="add-google-ads-drawer">
                <x-icon name="add" />Connect account
            </x-button>
            @if($activeConnection)
                <form method="post" action="{{ route('workspace.integrations.test', ['google_ads', $activeConnection->public_id]) }}" class="intg-inline-form">
                    @csrf
                    <x-button type="submit"><x-icon name="activity" />Verify mapping</x-button>
                </form>
                <form method="post" action="{{ route('workspace.integrations.test', ['google_ads', $activeConnection->public_id]) }}" class="intg-inline-form">
                    @csrf
                    <input type="hidden" name="create_live_lead" value="1">
                    <x-button type="submit" primary><x-icon name="send" />Send test lead</x-button>
                </form>
            @endif
        @endif

        @if(! $isPlanLocked && $provider === 'meta_ads' && $connStatus === 'paused' && $maskedSecrets['access_token']['present'])
            <form method="post" action="{{ route('workspace.integrations.toggle', ['meta_ads', $activeConnection->public_id]) }}" class="intg-inline-form">
                @csrf
                <x-button type="submit" primary>Resume</x-button>
            </form>
        @endif

        @if(! $isPlanLocked && $provider === 'meta_ads' && $activeConnection)
            <form method="post" action="{{ route('workspace.integrations.meta.check', $activeConnection->public_id) }}" class="intg-inline-form">
                @csrf
                <x-button type="submit" :disabled="! $maskedSecrets['access_token']['present']">
                    <x-icon name="refresh" />Check connection
                </x-button>
            </form>
        @endif

        @if($isConversionOutbound && $activeConnection)
            @if($connStatus !== 'not_configured' || $provider === 'meta_capi')
                <form method="post" action="{{ route('workspace.integrations.toggle', [$provider, $activeConnection->public_id]) }}" class="intg-inline-form">
                    @csrf
                    <x-button
                        type="submit"
                        :primary="$connStatus !== 'connected'"
                        :disabled="$provider === 'google_oci' && $connStatus !== 'connected' && ! ($googleChecklist['can_enable'] ?? false)"
                        title="{{ $provider === 'google_oci' && ! ($googleChecklist['can_enable'] ?? false) ? 'Uploads can be switched on after steps 1 to 3 are saved.' : '' }}"
                    >
                        {{ $connStatus === 'connected'
                            ? 'Pause reporting'
                            : ($provider === 'google_oci' ? 'Upload conversions' : 'Report conversions') }}
                    </x-button>
                </form>
            @endif

            <form method="post" action="{{ route('workspace.integrations.test', [$provider, $activeConnection->public_id]) }}" class="intg-inline-form">
                @csrf
                <x-button type="submit">
                    <x-icon name="activity" />
                    {{ $provider === 'google_oci' ? 'Validate sample payload' : 'Send test event' }}
                </x-button>
            </form>
        @endif

        @if(! $isConversionOutbound && $activeConnection && $connStatus !== 'not_configured' && $provider !== 'meta_ads')
            <form method="post" action="{{ route('workspace.integrations.toggle', [$provider, $activeConnection->public_id]) }}" class="intg-inline-form">
                @csrf
                <x-button type="submit" :primary="$connStatus !== 'connected'">
                    {{ $connStatus === 'connected' ? 'Pause capture' : 'Resume capture' }}
                </x-button>
            </form>
        @endif

        @if($activeConnection && ! $isSiteArchetype && ($connStatus !== 'not_configured' || $maskedSecrets['access_token']['present'] ?? false))
            <form method="post" action="{{ route('workspace.integrations.destroy', [$provider, $activeConnection->public_id]) }}" class="intg-inline-form">
                @csrf
                @method('DELETE')
                <button
                    type="submit"
                    class="button intg-btn-danger-outline"
                    data-intg-confirm="Disconnect {{ $meta['name'] }} and clear stored credentials? Delivery history will be kept."
                >
                    Disconnect
                </button>
            </form>
        @endif
    @endslot

    @if(($meta['requires_meta_plan'] && ! $metaPlanIncluded) || (($meta['requires_google_plan'] ?? false) && ! ($googlePlanIncluded ?? false)))
        <div class="intg-plan-banner" role="note">
            <x-icon name="sparkle" />
            <div>
                <strong>Paid plan connector</strong>
                <p>Meta &amp; Google Ads integrations are not included in your current plan. Upgrade in <a href="{{ route('workspace.account.billing') }}">Plan &amp; Billing</a> to connect and receive live ad leads.</p>
            </div>
        </div>
    @endif

    @if(session('revealed_secret') && is_array(session('revealed_secret')))
        @php
            $revSec = session('revealed_secret');
        @endphp
        <div class="intg-health-banner is-ok" role="status">
            <span class="intg-status-dot is-connected" aria-hidden="true"></span>
            <div>
                <strong>One-time {{ $revSec['kind'] ?? 'secret' }} generated — copy &amp; save it now:</strong>
                <code>{{ $revSec['value'] ?? '' }}</code>
            </div>
            <button type="button" class="button" data-copy-text="{{ $revSec['value'] ?? '' }}"><x-icon name="copy" />Copy key</button>
        </div>
    @endif

    @if(session('created_test_lead_id'))
        <div class="intg-health-banner is-ok" role="status">
            <span class="intg-status-dot is-connected" aria-hidden="true"></span>
            <div>
                <strong>Sample lead delivered straight into your Leads directory!</strong>
            </div>
            <a class="button button-primary" href="{{ route('workspace.leads.show', session('created_test_lead_id')) }}">Open created Lead <x-icon name="forward" class="icon-inline" /></a>
            <a class="button" href="{{ route('workspace.leads.index') }}">View in Leads table</a>
        </div>
    @endif

    @if($errors->any())
        <div class="intg-health-banner is-warn" role="alert">
            <span class="intg-status-dot is-attention" aria-hidden="true"></span>
            <div>
                <strong>{{ $errors->first() }}</strong>
            </div>
        </div>
    @endif

    @if($activeConnection && $activeConnection->last_check_message && ! $metaChecklist)
        <div class="intg-health-banner {{ $activeConnection->last_check_status === 'ok' ? 'is-ok' : 'is-warn' }}" role="status">
            <span class="intg-status-dot {{ $activeConnection->last_check_status === 'ok' ? 'is-connected' : 'is-attention' }}" aria-hidden="true"></span>
            <div>
                <strong>{{ $activeConnection->last_check_status === 'ok' ? 'Last check passed' : 'Attention needed' }}</strong>
                @if($activeConnection->last_checked_at)
                    <small> · {{ CarbonImmutable::parse((string) $activeConnection->last_checked_at, 'UTC')->diffForHumans() }}</small>
                @endif
                <span> · {{ $activeConnection->last_check_message }}</span>
            </div>
        </div>
    @endif

    @if($metaChecklist && ! $isPlanLocked)
        @include('workspace.integrations.meta-checklist', ['checklist' => $metaChecklist])
    @endif

    {{-- =========================================================================
         ARCHETYPE 1: WEBSITE & WORDPRESS (1-Script Auto-Discovery + Server Webhook)
         ========================================================================= --}}
    @if($isPlanLocked)
        <x-card title="{{ $meta['name'] }} needs a plan upgrade" description="Your current plan includes Website, WordPress, and Popup Widget capture only. Upgrade in Plan & Billing to unlock Meta Ads, Meta Conversions API, Google Ads and Google Offline Conversions.">
            <div class="row">
                <a class="button button-primary" href="{{ route('workspace.account.billing') }}">
                    <x-icon name="layers" />See plans and upgrade
                </a>
                <a class="button" href="{{ route('workspace.integrations.index') }}"><x-icon name="back" />Back to Integrations</a>
            </div>
        </x-card>
    @elseif($isSiteArchetype)
        @if($connections->isEmpty())
            <x-card
                :title="'Connect your '.$meta['name'].' website'"
                description="You get one script for the website. It discovers forms automatically; nothing becomes a live lead until you map a form and turn it on."
            >
                <ol class="intg-step-strip">
                    <li><strong>1. Add website &amp; get script</strong><span>Register your HTTPS domain and any staging aliases.</span></li>
                    <li><strong>2. Paste in site &lt;head&gt;</strong><span>Preserves UTM tags and Google/Meta click IDs across pages.</span></li>
                    <li><strong>3. Map fields &amp; turn on</strong><span>Match form inputs to BOQ fields or POST via server webhook.</span></li>
                </ol>

                <form method="post" action="{{ route('workspace.integrations.sites.store', $provider) }}" class="stack">
                    @csrf
                    <div class="intg-two-col">
                        <x-input
                            name="origin"
                            label="Website address *"
                            placeholder="https://yourstudio.com"
                            :value="old('origin', '')"
                            required
                        />
                        <x-input
                            name="name"
                            label="Name in the CRM (optional)"
                            placeholder="Main Studio Website"
                            :value="old('name', '')"
                        />
                    </div>

                    @if($provider === 'wordpress')
                        <div class="intg-two-col">
                            <label class="field">
                                <span>WordPress form plugin</span>
                                <select name="plugin">
                                    @foreach(IntegrationCatalog::WORDPRESS_PLUGINS as $plugKey => $plugLabel)
                                        <option value="{{ $plugKey }}">{{ $plugLabel }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <div class="field">
                                <span>Lead assignment</span>
                                <p class="intg-hint">Managed automatically via <a href="{{ route('workspace.distribution.index') }}">Auto Distribution rules</a>.</p>
                            </div>
                        </div>
                    @endif

                    <details class="intg-alias-toggle">
                        <summary>+ The site also opens on another address (www / staging / landing subdomain)</summary>
                        <label class="field intg-mt-sm">
                            <span>Additional allowed origins (one per line)</span>
                            <textarea name="aliases" rows="2" placeholder="https://staging.yourstudio.com">{{ old('aliases', '') }}</textarea>
                        </label>
                    </details>

                    <div class="row">
                        <x-button type="submit" primary>Add website and get the script</x-button>
                    </div>
                </form>
            </x-card>
        @else
            @if($connections->count() > 1)
                <div class="intg-site-selector" role="navigation" aria-label="Connected websites">
                    @foreach($connections as $siteConn)
                        @php
                            $isCurrSite = $activeConnection && $siteConn->public_id === $activeConnection->public_id;
                        @endphp
                        <a
                            class="intg-site-pill {{ $isCurrSite ? 'is-active' : '' }}"
                            href="{{ route('workspace.integrations.provider', ['provider' => $provider, 'connection' => $siteConn->public_id]) }}"
                        >
                            <span class="intg-status-dot {{ $siteConn->status === 'connected' ? 'is-connected' : 'is-paused' }}" aria-hidden="true"></span>
                            <strong>{{ $siteConn->name }}</strong>
                            <small class="tabular">{{ (int) $siteConn->leads_count }} leads</small>
                        </a>
                    @endforeach
                </div>
            @endif

            @if($activeConnection)
                @php
                    $siteDomainLabel = parse_url((string) $activeConnection->external_account_id, PHP_URL_HOST) ?: (string) $activeConnection->external_account_id;
                    $activeFormsCount = $formMappings->where('status', 'creating_leads')->count();
                    $totalFormsCount = $formMappings->count();
                    $totalSiteLeads = (int) $activeConnection->leads_count;
                    $wpPluginLabel = $provider === 'wordpress'
                        ? (IntegrationCatalog::WORDPRESS_PLUGINS[$settings['plugin'] ?? 'cf7'] ?? 'WordPress')
                        : 'Website';
                @endphp
                <div class="intg-site-summary-strip" aria-label="Connected website summary">
                    <code>{{ $siteDomainLabel }}</code>
                    <span class="intg-summary-sep" aria-hidden="true">·</span>
                    <span>{{ $wpPluginLabel }}</span>
                    <span class="intg-summary-sep" aria-hidden="true">·</span>
                    <span class="tabular">{{ $totalFormsCount }} {{ Str::plural('form', $totalFormsCount) }}, {{ $activeFormsCount }} active</span>
                    <span class="intg-summary-sep" aria-hidden="true">·</span>
                    <span class="tabular">{{ $totalSiteLeads }} {{ Str::plural('lead', $totalSiteLeads) }}</span>
                    <span class="intg-summary-sep" aria-hidden="true">·</span>
                    @if($activeConnection->last_received_at)
                        <span class="intg-summary-ok"><x-icon name="check" class="icon-inline" /> Last lead {{ CarbonImmutable::parse((string) $activeConnection->last_received_at, 'UTC')->diffForHumans() }}</span>
                    @elseif($activeConnection->script_last_seen_at)
                        <span class="intg-summary-ok"><x-icon name="check" class="icon-inline" /> Script seen {{ CarbonImmutable::parse((string) $activeConnection->script_last_seen_at, 'UTC')->diffForHumans() }}</span>
                    @else
                        <span>Waiting for first submission</span>
                    @endif
                </div>

                <x-card
                    title="Script"
                    description="Keep this script on every page before </head>. Removing it stops automatic form capture and UTM click tracking."
                >
                    <x-slot:actions>
                        <div class="row">
                            <form method="post" action="{{ route('workspace.integrations.test', [$provider, $activeConnection->public_id]) }}">
                                @csrf
                                <x-button type="submit"><x-icon name="refresh" />Check installation</x-button>
                            </form>
                            <form method="post" action="{{ route('workspace.integrations.test', [$provider, $activeConnection->public_id]) }}">
                                @csrf
                                <input type="hidden" name="create_live_lead" value="1">
                                <x-button type="submit" primary><x-icon name="send" />Send test lead to Leads</x-button>
                            </form>
                        </div>
                    </x-slot:actions>

                    <div class="intg-heartbeat-box {{ $activeConnection->script_last_seen_at ? 'is-live' : '' }}" role="status">
                        <span class="intg-status-dot {{ $activeConnection->script_last_seen_at ? 'is-connected' : '' }}" aria-hidden="true"></span>
                        @if($activeConnection->script_last_seen_at)
                            <span><strong>Script is active</strong> · Last seen {{ CarbonImmutable::parse((string) $activeConnection->script_last_seen_at, 'UTC')->diffForHumans() }} on <code>{{ $activeConnection->script_last_seen_path ?: '/' }}</code></span>
                        @else
                            <span><strong>Waiting for first page view</strong> · Paste the script below on <code>{{ $activeConnection->external_account_id }}</code> and open any page.</span>
                        @endif
                    </div>

                    <div class="intg-code-block">
                        <code>{{ $endpoints['script_tag'] ?? '' }}</code>
                        <button type="button" class="button" data-copy-text="{{ $endpoints['script_tag'] ?? '' }}">
                            <x-icon name="copy" />Copy script tag
                        </button>
                    </div>

                    @if($provider === 'wordpress' && ! empty($endpoints['wp_head_snippet']))
                        <details class="intg-alias-toggle">
                            <summary>+ Coding method: Paste via WordPress <code>functions.php</code> (<code>wp_head</code>)</summary>
                            <div class="intg-mt-sm stack">
                                <div class="row intg-justify-between">
                                    <span class="muted">Auto-loads the capture script across every WordPress page without editing <code>header.php</code>.</span>
                                    <button type="button" class="button" data-copy-text="{{ $endpoints['wp_head_snippet'] }}">
                                        <x-icon name="copy" />Copy PHP snippet
                                    </button>
                                </div>
                                <pre class="intg-pre">{{ $endpoints['wp_head_snippet'] }}</pre>
                            </div>
                        </details>
                    @endif

                    <div class="intg-guide-callout">
                        <h4>{{ $meta['install_title'] ?? 'How to install' }}</h4>
                        <ol>
                            @foreach($meta['guide_steps'] as $stepText)
                                <li>{{ $stepText }}</li>
                            @endforeach
                        </ol>
                        <p class="muted">Cart, checkout, search, and password/login forms are automatically excluded.</p>
                    </div>
                </x-card>

                <x-card
                    title="Forms on this website"
                    description="Every form a visitor submits is detected here. Map its fields and set it to Creating leads."
                >
                    <x-slot:actions>
                        <a class="button" href="{{ route('workspace.integrations.provider', ['provider' => $provider, 'connection' => $activeConnection->public_id]) }}">
                            <x-icon name="refresh" />Refresh
                        </a>
                    </x-slot:actions>

                    @if($formMappings->isEmpty())
                        <div class="client-empty">
                            <strong>No forms detected yet.</strong>
                            <p>Submit a form on your website or click “Check installation” above to populate your first form.</p>
                        </div>
                    @else
                        <div class="intg-forms-list">
                            @foreach($formMappings as $fMap)
                                @php
                                    $decodedMap = json_decode((string) $fMap->field_map, true) ?: [];
                                    $decodedSample = json_decode((string) ($fMap->sample_payload ?? '{}'), true) ?: [];
                                    $allFieldKeys = array_values(array_unique(array_merge(array_keys($decodedMap), array_keys($decodedSample))));
                                    $formReceipts = $receiptsByForm->get($fMap->id, collect());
                                    $dialogId = 'form-map-modal-'.$fMap->public_id;
                                    $editFormDomId = 'form-map-edit-'.$fMap->public_id;
                                    $badgeTone = match ($fMap->status) {
                                        'creating_leads' => 'is-processed',
                                        'paused' => 'is-skipped',
                                        'ignored' => 'is-failed',
                                        default => 'is-discovered',
                                    };
                                    $badgeText = match ($fMap->status) {
                                        'creating_leads' => 'Creating leads',
                                        'paused' => 'Paused',
                                        'ignored' => 'Not a lead form',
                                        default => 'Needs mapping',
                                    };
                                    $rawExtId = (string) $fMap->external_form_id;
                                    $cleanExtId = str_contains($rawExtId, 'htdocs/')
                                        ? '/'.basename($rawExtId)
                                        : $rawExtId;
                                    $cleanPagePath = trim((string) ($fMap->page_path ?? ''));
                                    $showPagePath = $cleanPagePath !== '' && $cleanPagePath !== $cleanExtId && $cleanPagePath !== $rawExtId;
                                @endphp
                                <div class="intg-form-row">
                                    <div class="intg-form-meta">
                                        <strong>{{ $fMap->form_name }}</strong>
                                        <small>
                                            <code>{{ $cleanExtId }}</code>
                                            @if($showPagePath) · {{ $cleanPagePath }} @endif
                                            · {{ count($allFieldKeys) }} {{ Str::plural('field', count($allFieldKeys)) }}
                                            @if($fMap->last_submitted_at) · last {{ CarbonImmutable::parse((string) $fMap->last_submitted_at, 'UTC')->diffForHumans() }} @endif
                                        </small>
                                    </div>
                                    <div class="intg-form-actions">
                                        <span class="tabular muted">{{ (int) $fMap->leads_count }} leads · {{ (int) $fMap->submissions_count }} submitted</span>
                                        <span class="intg-pill-badge {{ $badgeTone }}">{{ $badgeText }}</span>
                                        <x-button type="button" data-dialog-open="{{ $dialogId }}">Edit</x-button>
                                    </div>
                                </div>

                                <x-drawer :id="$dialogId" :title="$fMap->form_name" :description="'Form ID: '.$cleanExtId.' · '.((int) $fMap->submissions_count).' submissions · '.((int) $fMap->leads_count).' leads'">
                                    <div class="intg-modal-tabs" role="tablist" data-intg-modal-tabs>
                                        <button type="button" role="tab" class="intg-modal-tab is-active" aria-selected="true" data-intg-tab-target="map-{{ $fMap->public_id }}">
                                            Field mapping ({{ count($allFieldKeys) }})
                                        </button>
                                        <button type="button" role="tab" class="intg-modal-tab" aria-selected="false" data-intg-tab-target="sub-{{ $fMap->public_id }}">
                                            Submissions ({{ $formReceipts->count() }})
                                        </button>
                                    </div>

                                    <div data-intg-tab-pane="map-{{ $fMap->public_id }}" class="stack">
                                        <form id="{{ $editFormDomId }}" method="post" action="{{ route('workspace.integrations.forms.save', [$provider, $activeConnection->public_id, $fMap->public_id]) }}" class="stack">
                                            @csrf
                                            <div class="intg-two-col">
                                                <x-input
                                                    name="form_name"
                                                    label="Form name in the CRM"
                                                    :value="$fMap->form_name"
                                                    required
                                                />
                                                <label class="field">
                                                    <span>Form capture status</span>
                                                    <select name="status">
                                                        <option value="creating_leads" @selected($fMap->status === 'creating_leads')>Creating leads (Active)</option>
                                                        <option value="paused" @selected($fMap->status === 'paused')>Paused</option>
                                                        <option value="discovered" @selected($fMap->status === 'discovered')>Discovered (Hold leads)</option>
                                                        <option value="ignored" @selected($fMap->status === 'ignored')>Not a lead form (Ignore)</option>
                                                    </select>
                                                </label>
                                            </div>

                                            <div class="intg-map-table" role="region" aria-label="Match each field to a BOQ lead field">
                                                <div class="intg-map-head">
                                                    <span>Incoming form field &amp; latest sample</span>
                                                    <span>Atelier BOQ destination</span>
                                                </div>
                                                @foreach($allFieldKeys as $rawKey)
                                                    @php
                                                        $selTarget = $decodedMap[$rawKey] ?? IntegrationCatalog::guessFieldTarget($rawKey);
                                                        $sampleVal = $decodedSample[$rawKey] ?? '';
                                                        $friendlyKey = IntegrationCatalog::friendlyFieldLabel((string) $rawKey);
                                                    @endphp
                                                    <div class="intg-map-row">
                                                        <div class="intg-map-src">
                                                            <strong>{{ $friendlyKey }}</strong>
                                                            <small>
                                                                <code>{{ $rawKey }}</code>
                                                                @if($sampleVal !== '') · Sample: {{ Str::limit((string) $sampleVal, 56) }} @endif
                                                            </small>
                                                        </div>
                                                        <select name="field_map[{{ $rawKey }}]" aria-label="Mapping for {{ $rawKey }}">
                                                            @foreach($crmFieldTargets as $tKey => $tLabel)
                                                                <option value="{{ $tKey }}" @selected($selTarget === $tKey)>{{ $tLabel }}</option>
                                                            @endforeach
                                                        </select>
                                                    </div>
                                                @endforeach
                                            </div>

                                            <p class="muted">Custom fields are appended to the lead’s enquiry notes under their field label. UTM tags and Google/Meta click IDs are captured automatically.</p>
                                        </form>

                                        <div class="intg-drawer-actions-bar">
                                            <div class="intg-drawer-actions-left">
                                                <form method="post" action="{{ route('workspace.integrations.forms.destroy', [$provider, $activeConnection->public_id, $fMap->public_id]) }}" class="intg-inline-form">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button
                                                        type="submit"
                                                        class="button intg-btn-danger-outline"
                                                        data-intg-confirm="Remove form '{{ $fMap->form_name }}' from this website?"
                                                    >
                                                        Remove form
                                                    </button>
                                                </form>

                                                @if($fMap->status !== 'ignored')
                                                    <form method="post" action="{{ route('workspace.integrations.forms.status', [$provider, $activeConnection->public_id, $fMap->public_id]) }}" class="intg-inline-form">
                                                        @csrf
                                                        @method('PATCH')
                                                        <input type="hidden" name="status" value="ignored">
                                                        <button type="submit" class="button">Not a lead form</button>
                                                    </form>
                                                @endif

                                                <form method="post" action="{{ route('workspace.integrations.forms.status', [$provider, $activeConnection->public_id, $fMap->public_id]) }}" class="intg-inline-form">
                                                    @csrf
                                                    @method('PATCH')
                                                    <input type="hidden" name="status" value="{{ $fMap->status === 'creating_leads' ? 'paused' : 'creating_leads' }}">
                                                    <button type="submit" class="button">
                                                        {{ $fMap->status === 'creating_leads' ? 'Pause' : 'Resume' }}
                                                    </button>
                                                </form>
                                            </div>

                                            <div class="intg-drawer-actions-right">
                                                <x-button type="button" data-dialog-close>Cancel</x-button>
                                                <button type="submit" form="{{ $editFormDomId }}" class="button button-primary">Save mapping</button>
                                            </div>
                                        </div>
                                    </div>

                                    <div data-intg-tab-pane="sub-{{ $fMap->public_id }}" hidden>
                                        @if($formReceipts->isEmpty())
                                            <div class="client-empty">
                                                <strong>No submissions recorded yet.</strong>
                                                <p>Run a sample test or submit your live website form to inspect captured fields and UTMs here.</p>
                                            </div>
                                        @else
                                            <div class="stack">
                                                @foreach($formReceipts as $subRec)
                                                    @php
                                                        $snap = json_decode((string) ($subRec->payload_snapshot ?? '{}'), true) ?: [];
                                                        $attrSnap = json_decode((string) ($subRec->attribution ?? '{}'), true) ?: [];
                                                    @endphp
                                                    <details class="intg-sub-accordion">
                                                        <summary>
                                                            <span>
                                                                <strong>{{ $subRec->summary ?: $subRec->external_event_id }}</strong>
                                                                <small class="muted"> · {{ DisplayTime::format($subRec->received_at, 'd M Y, g:i a') }}</small>
                                                            </span>
                                                            <span class="row">
                                                                @if($subRec->lead_public_id)
                                                                    <a class="button" href="{{ route('workspace.leads.show', $subRec->lead_url_reference ?? $subRec->lead_public_id) }}">
                                                                        {{ $subRec->lead_name ?: 'Lead' }} <x-icon name="external" class="icon-inline" />
                                                                    </a>
                                                                @endif
                                                                <span class="intg-pill-badge is-{{ str_replace('_', '-', $subRec->status) }}">{{ str_replace('_', ' ', ucfirst($subRec->status)) }}</span>
                                                            </span>
                                                        </summary>
                                                        <div class="intg-sub-body">
                                                            <dl class="intg-kv-grid">
                                                                @foreach($snap as $k => $v)
                                                                    <div><dt>{{ $k }}</dt><dd>{{ $v !== '' ? $v : '—' }}</dd></div>
                                                                @endforeach
                                                                @foreach($attrSnap as $ak => $av)
                                                                    <div><dt>{{ $ak }}</dt><dd><code>{{ $av }}</code></dd></div>
                                                                @endforeach
                                                            </dl>
                                                            <small class="intg-block-muted">
                                                                Received {{ DisplayTime::format($subRec->received_at, 'd M Y, g:i:s a') }} IST
                                                                @if($subRec->page_url) · {{ $subRec->page_url }} @endif
                                                            </small>
                                                        </div>
                                                    </details>
                                                @endforeach
                                            </div>
                                        @endif
                                    </div>
                                </x-drawer>
                            @endforeach
                        </div>
                    @endif
                </x-card>

                <x-card title="Website settings" description="Submissions are accepted only from your primary domain and listed alias origins.">
                    @php
                        $siteSettingsFormId = 'site-settings-form-'.$activeConnection->public_id;
                    @endphp
                    <form id="{{ $siteSettingsFormId }}" method="post" action="{{ route('workspace.integrations.save', $provider) }}" class="stack">
                        @csrf
                        <input type="hidden" name="connection_id" value="{{ $activeConnection->public_id }}">
                        <div class="intg-two-col">
                            <x-input name="name" label="Name in CRM" :value="$activeConnection->name" required />
                            <x-input name="origin" label="Primary website origin" :value="$activeConnection->external_account_id" required />
                        </div>

                        <div class="intg-two-col">
                            @if($provider === 'wordpress')
                                <label class="field">
                                    <span>WordPress form plugin</span>
                                    <select name="plugin">
                                        @foreach(IntegrationCatalog::WORDPRESS_PLUGINS as $pKey => $pLabel)
                                            <option value="{{ $pKey }}" @selected(($settings['plugin'] ?? 'cf7') === $pKey)>{{ $pLabel }}</option>
                                        @endforeach
                                    </select>
                                </label>
                            @endif
                            <div class="field">
                                <span>Lead assignment</span>
                                <p class="intg-hint">Incoming leads are routed automatically via <a href="{{ route('workspace.distribution.index') }}">Auto Distribution rules</a>.</p>
                            </div>
                        </div>

                        <label class="field">
                            <span>Also accept from (staging / alternate domains, one per line)</span>
                            <textarea name="aliases" rows="2" placeholder="https://staging.yourstudio.com">{{ implode("\n", $settings['aliases'] ?? []) }}</textarea>
                        </label>

                        <label class="intg-check-card">
                            <input type="hidden" name="capture_forms" value="0">
                            <input type="checkbox" name="capture_forms" value="1" @checked($activeConnection->status === 'connected')>
                            <div>
                                <strong>Capture forms on this website</strong>
                                <small>Uncheck to pause lead creation across all forms on this domain without removing the script.</small>
                            </div>
                        </label>
                    </form>

                    <div class="intg-danger-foot">
                        <form method="post" action="{{ route('workspace.integrations.destroy', [$provider, $activeConnection->public_id]) }}" class="intg-inline-form">
                            @csrf
                            @method('DELETE')
                            <button
                                type="submit"
                                class="button intg-btn-danger-outline"
                                data-intg-confirm="Remove '{{ $activeConnection->name }}'? Its script key and server webhook URL will stop accepting leads. Delivery history will be kept."
                            >
                                Remove website
                            </button>
                        </form>
                        <button type="submit" form="{{ $siteSettingsFormId }}" class="button button-primary">Save website settings</button>
                    </div>
                </x-card>

                <details class="card intg-webhook-accordion">
                    <summary class="card-heading">
                        <div>
                            <h2>Send leads from a server instead (webhook)</h2>
                            <p class="muted">For backends, WordPress PHP hooks (<code>wpforms_process_complete</code>, <code>elementor_pro/forms/new_record</code>, <code>gform_after_submission</code>), or Zapier/Make relays.</p>
                        </div>
                    </summary>
                    <div class="card-body stack">
                        <div>
                            <strong class="intg-label-sm">AUTHENTICATED WEBHOOK URL</strong>
                            <div class="intg-code-block">
                                <code>{{ $endpoints['webhook_url'] ?? '' }}</code>
                                <button type="button" class="button" data-copy-text="{{ $endpoints['webhook_url'] ?? '' }}">
                                    <x-icon name="copy" />Copy URL
                                </button>
                            </div>
                        </div>

                        <div class="intg-secret-row">
                            <div>
                                <strong class="intg-label-sm">WEBHOOK HEADER KEY (<code>X-Atelier-Webhook-Key</code>)</strong>
                                <p class="muted">Stored encrypted: <code>{{ $maskedSecrets['webhook_secret']['masked'] ?: 'Not generated' }}</code>. Rotate to reveal a fresh key once.</p>
                            </div>
                            <form method="post" action="{{ route('workspace.integrations.secret.regenerate', [$provider, $activeConnection->public_id]) }}">
                                @csrf
                                <input type="hidden" name="secret_kind" value="webhook_secret">
                                <x-button type="submit"><x-icon name="refresh" />Generate new webhook key</x-button>
                            </form>
                        </div>

                        <div>
                            <div class="row intg-justify-between">
                                <strong class="intg-label-sm">API EXAMPLE (cURL)</strong>
                                <button type="button" class="button" data-copy-text="{{ $endpoints['curl_example'] ?? '' }}">
                                    <x-icon name="copy" />Copy API example
                                </button>
                            </div>
                            <pre class="intg-pre">{{ $endpoints['curl_example'] ?? '' }}</pre>
                        </div>

                        @if($provider === 'wordpress' && ! empty($endpoints['wp_php_snippet']))
                            <div>
                                <div class="row intg-justify-between">
                                    <strong class="intg-label-sm">CUSTOM WORDPRESS PHP FORM (<code>wp_remote_post</code>)</strong>
                                    <button type="button" class="button" data-copy-text="{{ $endpoints['wp_php_snippet'] }}">
                                        <x-icon name="copy" />Copy PHP webhook code
                                    </button>
                                </div>
                                <pre class="intg-pre">{{ $endpoints['wp_php_snippet'] }}</pre>
                            </div>
                        @endif
                    </div>
                </details>
            @endif
        @endif

        <x-drawer id="add-site-drawer" :title="'Add another '.$meta['name'].' website'" description="Each website receives its own script key, domain allowlist, and form mappings.">
            <form method="post" action="{{ route('workspace.integrations.sites.store', $provider) }}" class="stack">
                @csrf
                <x-input name="origin" label="Website address *" placeholder="https://second-site.com" required />
                <x-input name="name" label="Name in CRM (optional)" placeholder="Landing Page Microsite" />
                @if($provider === 'wordpress')
                    <label class="field">
                        <span>WordPress form plugin</span>
                        <select name="plugin">
                            @foreach(IntegrationCatalog::WORDPRESS_PLUGINS as $plugKey => $plugLabel)
                                <option value="{{ $plugKey }}">{{ $plugLabel }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
                <label class="field">
                    <span>Also accept from (optional, one per line)</span>
                    <textarea name="aliases" rows="2" placeholder="https://www.second-site.com"></textarea>
                </label>
                <div class="row intg-justify-end">
                    <x-button type="button" data-dialog-close>Cancel</x-button>
                    <x-button type="submit" primary>Add website</x-button>
                </div>
            </form>
        </x-drawer>
    @endif

    {{-- =========================================================================
         ARCHETYPE 2: AD PLATFORM LEAD IMPORT (META LEAD ADS & GOOGLE ADS LEAD FORMS)
         ========================================================================= --}}
    @if($isAdInbound && $activeConnection)
        @if($provider === 'meta_ads')
            @php
                $metaPages = is_array($settings['pages'] ?? null) ? $settings['pages'] : [];
                if ($metaPages === [] && ! empty($settings['page_id'])) {
                    $fallbackPid = (string) $settings['page_id'];
                    $fallbackForms = [];
                    if (! empty($settings['form_id'])) {
                        $fallbackFid = (string) $settings['form_id'];
                        $fallbackForms[$fallbackFid] = [
                            'id' => $fallbackFid,
                            'name' => 'Instant Form · '.$fallbackFid,
                            'status' => 'ACTIVE',
                            'leads_count' => 0,
                            'capture' => true,
                        ];
                    }
                    $metaPages[$fallbackPid] = [
                        'id' => $fallbackPid,
                        'name' => $settings['page_name'] ?? ('Facebook Page '.$fallbackPid),
                        'enabled' => true,
                        'subscribed' => false,
                        'forms' => $fallbackForms,
                    ];
                }
                $metaAdAccounts = is_array($settings['ad_accounts'] ?? null) ? $settings['ad_accounts'] : [];
            @endphp

            {{-- ROW 1: Access token --}}
            <x-card
                title="Access token"
                description="Business Settings → System users → Generate token. Assign your pages and ad accounts to that system user."
            >
                <form method="post" action="{{ route('workspace.integrations.save', 'meta_ads') }}" class="stack">
                    @csrf
                    <input type="hidden" name="connection_id" value="{{ $activeConnection->public_id }}">
                    <input type="hidden" name="save_mode" value="access_token">

                    <label class="field">
                        <span>System user access token {{ $maskedSecrets['access_token']['present'] ? '(Saved: '.$maskedSecrets['access_token']['masked'].')' : '' }}</span>
                        <div class="intg-secret-input-wrap">
                            <input
                                type="password"
                                name="access_token"
                                placeholder="{{ $maskedSecrets['access_token']['present'] ? 'Paste new token or leave blank to re-check saved token' : 'EAAB...' }}"
                                autocomplete="off"
                            >
                            <button type="button" class="button intg-secret-eye" data-intg-secret-toggle aria-pressed="false">Show</button>
                        </div>
                        <small class="intg-perm-hint">Permissions: <code>leads_retrieval</code>, <code>pages_show_list</code>, <code>pages_read_engagement</code>, <code>pages_manage_metadata</code>, <code>ads_read</code></small>
                    </label>

                    <div class="row">
                        <x-button type="submit" primary>Save &amp; check</x-button>
                    </div>
                </form>
            </x-card>

            {{-- ROW 2: Facebook pages (Auto-Fetched Pages + Expandable Instant Forms + Capture Switches + Add by ID) --}}
            <x-card
                title="Facebook pages"
                description="New leads of a page that is on come in by themselves. “Subscribe” makes them arrive within seconds, once the App Secret and the webhook are set up. “Fetch last 30 days” brings older leads in without duplicates."
            >
                <x-slot:actions>
                    <form method="post" action="{{ route('workspace.integrations.meta.discover', $activeConnection->public_id) }}">
                        @csrf
                        <x-button type="submit" :disabled="! $maskedSecrets['access_token']['present']">
                            <x-icon name="refresh" />Find pages
                        </x-button>
                    </form>
                </x-slot:actions>

                <div class="stack">
                    @if($metaPages === [])
                        <div class="client-empty">
                            <strong>No Facebook pages visible yet.</strong>
                            <p>Paste your System user access token above and click “Save &amp; check” to auto-fetch all pages and Instant Forms, or add a Page by ID below.</p>
                        </div>
                    @else
                        <div class="intg-fb-pages-stack">
                            @foreach($metaPages as $pId => $pageItem)
                                @php
                                    $pageForms = is_array($pageItem['forms'] ?? null) ? $pageItem['forms'] : [];
                                    $isSubscribed = (bool) ($pageItem['subscribed'] ?? false);
                                    $pageOn = MetaPages::fetches($metaPages, $pId);
                                    $checkedAtStr = ! empty($pageItem['checked_at'])
                                        ? CarbonImmutable::parse((string) $pageItem['checked_at'], 'UTC')->diffForHumans()
                                        : ($activeConnection->last_checked_at
                                            ? CarbonImmutable::parse((string) $activeConnection->last_checked_at, 'UTC')->diffForHumans()
                                            : null);
                                @endphp
                                <div class="intg-fb-page-block">
                                    <div class="intg-fb-page-row">
                                        <div>
                                            <div class="intg-fb-page-title">
                                                <strong>{{ $pageItem['name'] ?? ('Facebook Page '.$pId) }}</strong>
                                                @if($isSubscribed)
                                                    <span class="intg-pill-badge is-processed">Subscribed</span>
                                                @endif
                                            </div>
                                            <div class="intg-fb-page-sub">
                                                <code>{{ $pId }}</code>
                                                @if($checkedAtStr)
                                                    <span>· checked {{ $checkedAtStr }}</span>
                                                @endif
                                                @if(count($pageForms) > 0)
                                                    <span>· {{ count($pageForms) }} {{ Str::plural('form', count($pageForms)) }}</span>
                                                @endif
                                            </div>
                                        </div>

                                        <div class="row">
                                            <form method="post" action="{{ route('workspace.integrations.meta.pages.toggle', [$activeConnection->public_id, $pId]) }}" class="intg-inline-form">
                                                @csrf
                                                <input type="hidden" name="auto" value="0">
                                                <label class="intg-capture-toggle {{ $pageOn ? 'is-on' : '' }}">
                                                    <input type="checkbox" name="auto" value="1" @checked($pageOn) data-intg-autosubmit>
                                                    <span class="intg-switch-track" aria-hidden="true"></span>
                                                    <span>{{ $pageOn ? 'New leads ON' : 'New leads OFF' }}</span>
                                                </label>
                                            </form>

                                            @if(! $isSubscribed)
                                                <form method="post" action="{{ route('workspace.integrations.meta.pages.subscribe', [$activeConnection->public_id, $pId]) }}" class="intg-inline-form">
                                                    @csrf
                                                    <button type="submit" class="button" title="Meta then announces each new lead of this page at once" @disabled(! $maskedSecrets['access_token']['present'])>Subscribe</button>
                                                </form>
                                            @endif

                                            <form data-meta-fetch="{{ $pId }}" data-no-soft-nav method="post" action="{{ route('workspace.integrations.meta.pages.backfill', [$activeConnection->public_id, $pId]) }}" class="intg-inline-form">
                                                @csrf
                                                <button type="submit" class="button" @disabled($connStatus !== 'connected' || ! ($pageItem['enabled'] ?? true) || ! collect($pageForms)->contains(fn ($form) => $form['capture'] ?? true))>Fetch last 30 days</button>
                                            </form>

                                            <form method="post" action="{{ route('workspace.integrations.meta.pages.destroy', [$activeConnection->public_id, $pId]) }}" class="intg-inline-form">
                                                @csrf
                                                @method('DELETE')
                                                <button
                                                    type="submit"
                                                    class="button intg-btn-danger-outline"
                                                    data-intg-confirm="Remove Facebook page '{{ $pageItem['name'] ?? $pId }}' from Meta Lead Ads?"
                                                >
                                                    Delete
                                                </button>
                                            </form>
                                        </div>
                                    </div>

                                    <div role="status" class="muted" data-meta-progress="{{ $pId }}"></div>
                                    @php
                                        $capturingCount = collect($pageForms)->filter(fn ($f): bool => (bool) ($f['capture'] ?? true))->count();
                                        $accordionOpen = (string) request()->query('open_forms', '') === (string) $pId;
                                    @endphp
                                    <details class="intg-forms-accordion" id="page-forms-{{ $pId }}" @if($accordionOpen) open @endif>
                                        <summary class="intg-forms-accordion-summary">
                                            <span class="intg-forms-accordion-title">
                                                <x-icon name="chevron" />
                                                <span>Forms ({{ count($pageForms) }})</span>
                                                <span class="intg-forms-count-pill">{{ $capturingCount }} capturing</span>
                                            </span>
                                            <small class="muted">{{ $accordionOpen ? 'Hide forms' : 'Show forms' }}</small>
                                        </summary>
                                        <div class="intg-fb-forms-drawer">
                                            @if($pageForms === [])
                                                <div class="intg-fb-form-row">
                                                    <small class="muted">No Instant Forms cached for this page yet — click “Find pages” above to refresh forms from Meta.</small>
                                                </div>
                                            @else
                                                @foreach($pageForms as $fId => $fItem)
                                                    @php
                                                        $formCaptureOn = (bool) ($fItem['capture'] ?? true);
                                                        $formMetaStatus = strtoupper((string) ($fItem['status'] ?? 'ACTIVE'));
                                                        $isArchivedForm = $formMetaStatus !== 'ACTIVE';
                                                        $formLeadsCount = (int) ($fItem['leads_count'] ?? 0);
                                                        $qCount = is_array($fItem['questions'] ?? null) ? count($fItem['questions']) : 0;
                                                    @endphp
                                                    <div class="intg-fb-form-row">
                                                        <div class="intg-fb-form-meta">
                                                            <strong>{{ $fItem['name'] ?? ('Instant Form · '.$fId) }}</strong>
                                                            <small>
                                                                <code>{{ $fId }}</code>
                                                                · <span class="tabular">{{ $formLeadsCount }} leads</span>
                                                                @if($qCount > 0) · {{ $qCount }} fields @endif
                                                                @if($isArchivedForm)
                                                                    · <span class="intg-archived-tag">archived in Meta</span>
                                                                @endif
                                                            </small>
                                                            @if($qCount > 0)
                                                                <details class="intg-payload-details">
                                                                    <summary>View {{ $qCount }} form questions</summary>
                                                                    <dl class="intg-kv-grid intg-mt-sm">
                                                                        @foreach(($fItem['questions'] ?? []) as $qKey => $qLabel)
                                                                            <div><dt>{{ $qLabel }}</dt><dd><code>{{ $qKey }}</code></dd></div>
                                                                        @endforeach
                                                                    </dl>
                                                                </details>
                                                            @endif
                                                        </div>

                                                        <form method="post" action="{{ route('workspace.integrations.meta.forms.toggle', [$activeConnection->public_id, $pId]) }}" class="intg-inline-form">
                                                            @csrf
                                                            <input type="hidden" name="form_id" value="{{ $fId }}">
                                                            <input type="hidden" name="capture" value="0">
                                                            <label class="intg-capture-toggle {{ $formCaptureOn ? 'is-on' : '' }}">
                                                                <input
                                                                    type="checkbox"
                                                                    name="capture"
                                                                    value="1"
                                                                    @checked($formCaptureOn)
                                                                    data-intg-autosubmit
                                                                >
                                                                <span class="intg-switch-track" aria-hidden="true"></span>
                                                                <span>{{ $formCaptureOn ? 'Capture ON' : 'Capture OFF' }}</span>
                                                            </label>
                                                        </form>
                                                    </div>
                                                @endforeach
                                            @endif
                                        </div>
                                    </details>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    {{-- Inline Add Page by ID Bar --}}
                    <form method="post" action="{{ route('workspace.integrations.meta.discover', $activeConnection->public_id) }}" class="intg-inline-add-bar">
                        @csrf
                        <p class="intg-inline-add-title">Page missing? Add it by ID</p>
                        <x-input name="manual_page_id" label="Facebook Page ID" placeholder="107069481310943" required />
                        <x-input name="manual_page_name" label="Page name (optional)" placeholder="Studio Facebook Page" />
                        <x-button type="submit">Add page</x-button>
                    </form>
                </div>
            </x-card>

            {{-- ROW 3: Ad accounts (Auto-Fetched Ad Accounts + Delete + Add by ID) --}}
            <x-card
                title="Ad accounts"
                description="The ad accounts your token sees. Meta does not name the account in a lead, so leads come in from all of them. To leave leads out, switch off Capture of the form."
            >
                <div class="stack">
                    @if($metaAdAccounts !== [])
                        <div class="intg-ad-accounts-stack">
                            @foreach($metaAdAccounts as $actId => $actInfo)
                                @php
                                    $actEnabled = (bool) ($actInfo['enabled'] ?? true);
                                @endphp
                                <div class="intg-ad-account-row">
                                    <div class="intg-ad-account-meta">
                                        <strong>{{ $actInfo['name'] ?? $actId }}</strong>
                                        <small><code>{{ $actId }}</code></small>
                                    </div>
                                    <div class="row">
                                        <form method="post" action="{{ route('workspace.integrations.meta.ad-accounts.toggle', [$activeConnection->public_id, $actId]) }}" class="intg-inline-form">
                                            @csrf
                                            <input type="hidden" name="enabled" value="0">
                                            <label class="intg-capture-toggle {{ $actEnabled ? 'is-on' : '' }}">
                                                <input
                                                    type="checkbox"
                                                    name="enabled"
                                                    value="1"
                                                    @checked($actEnabled)
                                                    data-intg-autosubmit
                                                >
                                                <span class="intg-switch-track" aria-hidden="true"></span>
                                                <span>{{ $actEnabled ? 'ON' : 'OFF' }}</span>
                                            </label>
                                        </form>
                                        <form method="post" action="{{ route('workspace.integrations.meta.ad-accounts.destroy', [$activeConnection->public_id, $actId]) }}" class="intg-inline-form">
                                            @csrf
                                            @method('DELETE')
                                            <button
                                                type="submit"
                                                class="button intg-btn-danger-outline"
                                                data-intg-confirm="Remove ad account '{{ $actInfo['name'] ?? $actId }}'?"
                                            >
                                                Delete
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    <form method="post" action="{{ route('workspace.integrations.meta.discover', $activeConnection->public_id) }}" class="intg-inline-add-bar">
                        @csrf
                        <p class="intg-inline-add-title">Account missing? Add by ID</p>
                        <x-input name="manual_ad_account_id" label="Ad Account ID" placeholder="act_880168977261990" required />
                        <x-input name="manual_ad_account_name" label="Account name (optional)" placeholder="Studio Meta Ads Account" />
                        <x-button type="submit">Add account</x-button>
                    </form>
                </div>
            </x-card>

            {{-- ROW 4: Meta app and webhook (Left) | Webhook setup in Meta (Right) --}}
            <div class="intg-two-col-cards">
                <x-card
                    title="Meta app and webhook"
                    description="From developers.facebook.com: your app, then App settings and Webhooks. The same app is used for WhatsApp."
                >
                    <form method="post" action="{{ route('workspace.integrations.save', 'meta_ads') }}" class="stack">
                        @csrf
                        <input type="hidden" name="connection_id" value="{{ $activeConnection->public_id }}">
                        <input type="hidden" name="save_mode" value="app_webhook">

                        <x-input name="app_id" label="App ID (optional)" placeholder="100000000000003" :value="$settings['app_id'] ?? ''" />

                        <label class="field">
                            <span>App Secret {{ $maskedSecrets['app_secret']['present'] ? '(Saved: '.$maskedSecrets['app_secret']['masked'].')' : '(optional)' }}</span>
                            <div class="intg-secret-input-wrap">
                                <input
                                    type="password"
                                    name="app_secret"
                                    placeholder="{{ $maskedSecrets['app_secret']['present'] ? 'Leave blank to keep saved App Secret' : 'Paste Meta App Secret' }}"
                                    autocomplete="off"
                                >
                                <button type="button" class="button intg-secret-eye" data-intg-secret-toggle aria-pressed="false">Show</button>
                            </div>
                        </label>

                        <label class="field">
                            <span>Webhook verify token {{ $maskedSecrets['verify_token']['present'] ? '(Saved: '.$maskedSecrets['verify_token']['masked'].')' : '' }}</span>
                            <div class="intg-secret-input-wrap">
                                <input
                                    type="password"
                                    name="verify_token"
                                    placeholder="Leave blank to keep generated verify token"
                                    autocomplete="off"
                                >
                                <button type="button" class="button intg-secret-eye" data-intg-secret-toggle aria-pressed="false">Show</button>
                            </div>
                        </label>

                        <div class="field">
                            <span>Lead assignment</span>
                            <p class="intg-hint">Imported Meta leads are routed automatically via <a href="{{ route('workspace.distribution.index') }}">Auto Distribution rules</a>.</p>
                        </div>

                        @if(! $maskedSecrets['app_secret']['present'])
                            <p class="muted">App ID and App Secret are not needed for new leads: the automatic fetch brings them in without them. Add them only if Meta should announce a lead within seconds.</p>
                        @endif

                        <div class="row">
                            <x-button type="submit" primary>Check &amp; save</x-button>
                        </div>
                    </form>
                </x-card>

                <x-card
                    title="Webhook setup in Meta"
                    description="Paste these two values in your app's webhook settings, then subscribe to the fields below."
                >
                    <div class="stack">
                        <div>
                            <strong class="intg-label-sm">Callback URL</strong>
                            <div class="intg-code-block">
                                <code>{{ $endpoints['webhook_url'] ?? '' }}</code>
                                <button type="button" class="button" data-copy-text="{{ $endpoints['webhook_url'] ?? '' }}">
                                    <x-icon name="copy" />Copy
                                </button>
                            </div>
                        </div>

                        <div class="intg-secret-row">
                            <div>
                                <strong class="intg-label-sm">Verify token</strong>
                                <p class="muted">
                                    @if($maskedSecrets['verify_token']['present'])
                                        Stored encrypted: <code>{{ $maskedSecrets['verify_token']['masked'] }}</code>. Rotate to reveal a fresh token once.
                                    @else
                                        Created when you save the app.
                                    @endif
                                </p>
                            </div>
                            <form method="post" action="{{ route('workspace.integrations.secret.regenerate', ['meta_ads', $activeConnection->public_id]) }}">
                                @csrf
                                <input type="hidden" name="secret_kind" value="verify_token">
                                <x-button type="submit"><x-icon name="refresh" />Generate token</x-button>
                            </form>
                        </div>

                        <div>
                            <strong class="intg-label-sm">Subscribe to these webhook fields</strong>
                            <div class="intg-webhook-field-row">
                                <code>leadgen</code>
                                <span>Object: Page. Sends every new lead.</span>
                            </div>
                        </div>
                    </div>
                </x-card>
            </div>
        @else
            {{-- Google Ads Lead Forms --}}
            @if($connections->count() > 1)
                <div class="intg-site-selector" role="navigation" aria-label="Connected Google Ads accounts">
                    @foreach($connections as $gConn)
                        @php
                            $isCurrGoogle = $gConn->public_id === $activeConnection->public_id;
                        @endphp
                        <a
                            class="intg-site-pill {{ $isCurrGoogle ? 'is-active' : '' }}"
                            href="{{ route('workspace.integrations.provider', ['provider' => 'google_ads', 'connection' => $gConn->public_id]) }}"
                        >
                            <span class="intg-status-dot {{ $gConn->status === 'connected' ? 'is-connected' : ($gConn->status === 'paused' ? 'is-paused' : '') }}" aria-hidden="true"></span>
                            <strong>{{ $gConn->name }}</strong>
                            <small class="tabular">{{ (int) $gConn->leads_count }} leads</small>
                        </a>
                    @endforeach
                </div>
            @endif

            <div class="intg-two-col-cards">
                <x-card title="Webhook URL & Google Key" description="Paste both values into your Google Ads Lead Form asset → Lead delivery option (Webhook).">
                    <div class="stack">
                        <div>
                            <strong class="intg-label-sm">WEBHOOK URL</strong>
                            <div class="intg-code-block">
                                <code>{{ $endpoints['webhook_url'] ?? '' }}</code>
                                <button type="button" class="button" data-copy-text="{{ $endpoints['webhook_url'] ?? '' }}">
                                    <x-icon name="copy" />Copy Webhook URL
                                </button>
                            </div>
                        </div>

                        <div class="intg-secret-row">
                            <div>
                                <strong class="intg-label-sm">GOOGLE KEY (<code>google_key</code>)</strong>
                                <p class="muted">Stored encrypted: <code>{{ $maskedSecrets['google_key']['masked'] ?: 'Not set' }}</code>. Verified in constant time; <code>is_test: true</code> payloads are automatically isolated from production leads.</p>
                            </div>
                            <form method="post" action="{{ route('workspace.integrations.secret.regenerate', ['google_ads', $activeConnection->public_id]) }}">
                                @csrf
                                <input type="hidden" name="secret_kind" value="google_key">
                                <x-button type="submit"><x-icon name="refresh" />Generate new Google key</x-button>
                            </form>
                        </div>
                    </div>
                </x-card>

                <x-card title="Google Ads Account & Lead Form Asset" description="Scope this webhook to your 10-digit Google Ads customer ID and optional lead form asset ID.">
                    <form method="post" action="{{ route('workspace.integrations.save', 'google_ads') }}" class="stack">
                        @csrf
                        <input type="hidden" name="connection_id" value="{{ $activeConnection->public_id }}">
                        <div class="intg-two-col">
                            <x-input name="name" label="Account / webhook label" placeholder="Google Search Lead Form" :value="$activeConnection->name" />
                            <x-input name="customer_id" label="Google Ads Customer ID (10 digits, optional)" placeholder="123-456-7890" :value="$settings['customer_id'] ?? ''" />
                        </div>
                        <div class="intg-two-col">
                            <x-input name="form_id" label="Lead Form Asset ID (optional)" placeholder="200000000001" :value="$settings['form_id'] ?? ''" />
                            <div class="field">
                                <span>Lead assignment</span>
                                <p class="intg-hint">Incoming Google Ads leads are routed automatically via <a href="{{ route('workspace.distribution.index') }}">Auto Distribution rules</a>.</p>
                            </div>
                        </div>
                        <label class="field">
                            <span>Custom Google Key {{ $maskedSecrets['google_key']['present'] ? '(Saved: '.$maskedSecrets['google_key']['masked'].')' : '' }}</span>
                            <div class="intg-secret-input-wrap">
                                <input
                                    type="password"
                                    name="google_key"
                                    placeholder="Leave blank to keep current generated Google Key"
                                    autocomplete="off"
                                >
                                <button type="button" class="button intg-secret-eye" data-intg-secret-toggle aria-pressed="false">Show</button>
                            </div>
                        </label>
                        <div class="row">
                            <x-button type="submit" primary>Save Google Ads Lead Form settings</x-button>
                        </div>
                    </form>
                </x-card>
            </div>

            <x-drawer id="add-google-ads-drawer" title="Connect Google Ads Lead Form webhook" description="Create a dedicated Webhook URL and confidential Google Key for another Google Ads account or campaign.">
                <form method="post" action="{{ route('workspace.integrations.google.accounts.store') }}" class="stack">
                    @csrf
                    <x-input name="name" label="Account or campaign name *" placeholder="Google Search · Luxury Villas" required />
                    <x-input name="customer_id" label="Google Ads Customer ID (optional, 10 digits)" placeholder="123-456-7890" />
                    <x-input name="form_id" label="Lead Form Asset ID (optional)" placeholder="200000000001" />
                    <div class="field">
                        <span>Lead assignment</span>
                        <p class="intg-hint">Incoming Google Ads leads are routed automatically via <a href="{{ route('workspace.distribution.index') }}">Auto Distribution rules</a>.</p>
                    </div>
                    <div class="row intg-justify-end">
                        <x-button type="button" data-dialog-close>Cancel</x-button>
                        <x-button type="submit" primary>Create webhook</x-button>
                    </div>
                </form>
            </x-drawer>

            @if($formMappings->isNotEmpty())
                @php
                    $adForm = $formMappings->first();
                    $adMap = json_decode((string) $adForm->field_map, true) ?: [];
                    $adSample = json_decode((string) ($adForm->sample_payload ?? '{}'), true) ?: [];
                    $adKeys = array_values(array_unique(array_merge(array_keys($adMap), array_keys($adSample))));
                @endphp
                <x-card title="Field mapping" description="Map incoming Google Ads user_column_data field codes to Atelier BOQ lead fields.">
                    <form method="post" action="{{ route('workspace.integrations.forms.save', ['google_ads', $activeConnection->public_id, $adForm->public_id]) }}" class="stack">
                        @csrf
                        <input type="hidden" name="form_name" value="{{ $adForm->form_name }}">
                        <input type="hidden" name="status" value="creating_leads">
                        <div class="intg-map-table">
                            <div class="intg-map-head">
                                <span>Provider field &amp; sample</span>
                                <span>Atelier BOQ destination</span>
                            </div>
                            @foreach($adKeys as $rKey)
                                @php
                                    $friendlyAdKey = IntegrationCatalog::friendlyFieldLabel((string) $rKey);
                                @endphp
                                <div class="intg-map-row">
                                    <div class="intg-map-src">
                                        <strong>{{ $friendlyAdKey }}</strong>
                                        <small>
                                            <code>{{ $rKey }}</code>
                                            @if(! empty($adSample[$rKey])) · Sample: {{ $adSample[$rKey] }} @endif
                                        </small>
                                    </div>
                                    <select name="field_map[{{ $rKey }}]" aria-label="Mapping for {{ $rKey }}">
                                        @foreach($crmFieldTargets as $tKey => $tLabel)
                                            <option value="{{ $tKey }}" @selected(($adMap[$rKey] ?? 'custom') === $tKey)>{{ $tLabel }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            @endforeach
                        </div>
                        <div class="row">
                            <x-button type="submit" primary>Save field mapping</x-button>
                        </div>
                    </form>
                </x-card>
            @endif
        @endif

        @if($provider === 'meta_ads' && $connStatus === 'connected')
            <span hidden data-meta-live="{{ route('workspace.integrations.provider', ['provider' => 'meta_ads', 'connection' => $activeConnection->public_id]) }}" data-latest="{{ $recentReceipts->first()?->id }}"></span>
        @endif
        {{-- Deliveries Log Card --}}
        <x-card
            title="Deliveries"
            :description="$provider === 'meta_ads'
                ? 'The last 100 lead notifications from Meta for your pages.'
                : 'The last 100 webhook notifications received for this Google Ads account.'"
            data-intg-delivery-scope
        >
            <x-slot:actions>
                <div class="row">
                    @if($provider === 'meta_ads')
                        <form method="post" action="{{ route('workspace.integrations.test', ['meta_ads', $activeConnection->public_id]) }}" class="intg-inline-form">
                            @csrf
                            <x-button type="submit"><x-icon name="activity" />Sample test</x-button>
                        </form>
                    @endif
                    <select aria-label="Filter deliveries by status" class="intg-compact-select" data-intg-delivery-filter>
                        <option value="all">All</option>
                        <option value="processed">Processed</option>
                        <option value="test_verified">Test verified</option>
                        <option value="skipped">Skipped</option>
                        <option value="failed">Failed</option>
                    </select>
                    <a class="button" href="{{ route('workspace.integrations.provider', ['provider' => $provider, 'connection' => $activeConnection->public_id]) }}">
                        <x-icon name="refresh" />Refresh
                    </a>
                </div>
            </x-slot:actions>

            @if($recentReceipts->isEmpty())
                <div class="client-empty">
                    <strong>{{ $provider === 'meta_ads' ? 'No lead received yet.' : 'No lead notifications received yet.' }}</strong>
                    <p>{{ $provider === 'meta_ads' ? 'Subscribe a page, then use Meta’s Lead Ads Testing Tool (or click “Last 30 days” on a page above).' : 'Click “Send test data” in Google Ads Lead Form webhook options to verify your connection.' }}</p>
                </div>
            @else
                <div class="table-scroll">
                    <table class="client-table">
                        <thead>
                            <tr>
                                <th scope="col">Received (IST)</th>
                                <th scope="col">Event ID</th>
                                <th scope="col">Summary &amp; Captured Data</th>
                                <th scope="col">Status</th>
                                <th scope="col">BOQ Lead</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($recentReceipts as $rec)
                                @php
                                    $adRecSnap = json_decode((string) ($rec->payload_snapshot ?? '{}'), true) ?: [];
                                    $adRecAttr = json_decode((string) ($rec->attribution ?? '{}'), true) ?: [];
                                    $adRecJson = array_filter(['fields' => $adRecSnap, 'attribution' => $adRecAttr]);
                                @endphp
                                <tr data-intg-delivery-row data-delivery-status="{{ $rec->status }}">
                                    <td class="tabular">{{ DisplayTime::format($rec->received_at, 'd M Y, g:i a') }}</td>
                                    <td><code>{{ Str::limit($rec->external_event_id, 28) }}</code></td>
                                    <td>
                                        <span>{{ $rec->summary }}</span>
                                        @if($adRecJson !== [])
                                            <details class="intg-payload-details">
                                                <summary>Inspect all captured fields</summary>
                                                <pre class="intg-pre">{{ json_encode($adRecJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                                            </details>
                                        @endif
                                    </td>
                                    <td><span class="intg-pill-badge is-{{ str_replace('_', '-', $rec->status) }}">{{ str_replace('_', ' ', ucfirst($rec->status)) }}</span></td>
                                    <td>
                                        @if($rec->lead_public_id)
                                            <a class="button" href="{{ route('workspace.leads.show', $rec->lead_url_reference ?? $rec->lead_public_id) }}">{{ $rec->lead_name ?: 'Open lead' }} <x-icon name="external" class="icon-inline" /></a>
                                        @else
                                            <span class="muted">{{ $rec->is_test ? 'Isolated test' : '—' }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>
    @endif

    {{-- =========================================================================
         ARCHETYPE 3: CONVERSION EXPORT (META CONVERSIONS API & GOOGLE ADS DATA MANAGER)
         ========================================================================= --}}
    @if($isConversionOutbound && $activeConnection)
        @if($provider === 'google_oci' && $googleChecklist)
            <x-card title="Setup progress" description="Complete steps 1 to 3 before switching live Google Ads conversion uploads on.">
                <div class="intg-checklist-grid">
                    @foreach($googleChecklist['steps'] as $idx => $chk)
                        <div class="intg-checklist-step {{ $chk['done'] ? 'is-done' : '' }}">
                            <span class="intg-step-badge">@if($chk['done'])<x-icon name="check" />@else{{ $idx + 1 }}@endif</span>
                            <div>
                                <strong>{{ $chk['title'] }} <small>({{ $chk['done'] ? 'done' : 'to do' }})</small></strong>
                                <p class="muted">{{ $chk['hint'] }}</p>
                            </div>
                        </div>
                    @endforeach
                </div>
            </x-card>

            <x-card
                title="Google sign-in (Data Manager API OAuth)"
                description="Enable Data Manager API in Google Cloud Console, paste the Authorised Redirect URI below into your Web OAuth Client, and sign in."
            >
                <x-slot:actions>
                    <a
                        class="button"
                        href="https://console.cloud.google.com/apis/library/datamanager.googleapis.com"
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        Enable Data Manager API <x-icon name="external" class="icon-inline" />
                    </a>
                </x-slot:actions>

                <form method="post" action="{{ route('workspace.integrations.google.oauth.start', $activeConnection->public_id) }}" class="stack">
                    @csrf
                    <div>
                        <strong class="intg-label-sm">AUTHORISED REDIRECT URI</strong>
                        <div class="intg-code-block">
                            <code>{{ $endpoints['oauth_redirect'] ?? '' }}</code>
                            <button type="button" class="button" data-copy-text="{{ $endpoints['oauth_redirect'] ?? '' }}">
                                <x-icon name="copy" />Copy Redirect URI
                            </button>
                        </div>
                    </div>

                    <div class="intg-two-col">
                        <label class="field">
                            <span>OAuth Client ID {{ $maskedSecrets['oauth_client_id']['present'] ? '(Saved: '.$maskedSecrets['oauth_client_id']['masked'].')' : '*' }}</span>
                            <div class="intg-secret-input-wrap">
                                <input
                                    type="password"
                                    name="oauth_client_id"
                                    placeholder="{{ $maskedSecrets['oauth_client_id']['present'] ? 'Leave blank to keep saved Client ID' : 'xxxx.apps.googleusercontent.com' }}"
                                    autocomplete="off"
                                >
                                <button type="button" class="button intg-secret-eye" data-intg-secret-toggle aria-pressed="false">Show</button>
                            </div>
                        </label>

                        <label class="field">
                            <span>OAuth Client Secret {{ $maskedSecrets['oauth_client_secret']['present'] ? '(Saved: '.$maskedSecrets['oauth_client_secret']['masked'].')' : '*' }}</span>
                            <div class="intg-secret-input-wrap">
                                <input
                                    type="password"
                                    name="oauth_client_secret"
                                    placeholder="{{ $maskedSecrets['oauth_client_secret']['present'] ? 'Leave blank to keep saved Client Secret' : 'GOCSPX-...' }}"
                                    autocomplete="off"
                                >
                                <button type="button" class="button intg-secret-eye" data-intg-secret-toggle aria-pressed="false">Show</button>
                            </div>
                        </label>
                    </div>

                    <div class="intg-info-tip">
                        <strong>Google Cloud tip:</strong> Publish your OAuth Consent Screen to <em>In production</em> — apps left in <em>Testing</em> mode expire refresh tokens after 7 days.
                    </div>

                    <div class="intg-secret-row">
                        <div>
                            <strong>OAuth refresh token status:</strong>
                            @if($maskedSecrets['oauth_refresh_token']['present'])
                                <span class="intg-pill-badge is-processed">Authorized ({{ $maskedSecrets['oauth_refresh_token']['masked'] }})</span>
                            @else
                                <span class="intg-pill-badge is-discovered">Not signed in yet</span>
                            @endif
                        </div>
                        <x-button type="submit" primary>
                            Save &amp; sign in with Google <x-icon name="forward" class="icon-inline" />
                        </x-button>
                    </div>
                </form>
            </x-card>
        @endif

        {{-- Unified Conversion Configuration Form (Matches Udified Meta CAPI & Google Conversions Layout) --}}
        <form method="post" action="{{ route('workspace.integrations.save', $provider) }}" class="stack">
            @csrf
            <input type="hidden" name="connection_id" value="{{ $activeConnection->public_id }}">
            @if($provider === 'meta_capi')
                <input type="hidden" name="report_enabled" value="{{ $activeConnection->status === 'paused' ? '0' : '1' }}">
            @endif

            {{-- ROW 1 (2-Column): Dataset / Account (Left) | Stages to report / upload (Right) --}}
            <div class="intg-two-col-cards">
                @if($provider === 'meta_capi')
                    <x-card title="Dataset" description="Events Manager → your dataset → Settings.">
                        <div class="stack">
                            <x-input
                                name="dataset_id"
                                label="Dataset (Pixel) ID"
                                placeholder="100000000000005"
                                :value="$activeConnection->external_account_id ?? ''"
                                required
                            />

                            <label class="field">
                                <span>Access token {{ $maskedSecrets['access_token']['present'] ? '(Saved: '.$maskedSecrets['access_token']['masked'].')' : '' }}</span>
                                <div class="intg-secret-input-wrap">
                                    <input
                                        type="password"
                                        name="access_token"
                                        placeholder="{{ $maskedSecrets['access_token']['present'] ? 'Leave blank to keep saved token' : 'EAAB...' }}"
                                        autocomplete="off"
                                    >
                                    <button type="button" class="button intg-secret-eye" data-intg-secret-toggle aria-pressed="false">Show</button>
                                </div>
                            </label>

                            <label class="field">
                                <span>Test event code {{ $maskedSecrets['test_event_code']['present'] ? '(Saved: '.$maskedSecrets['test_event_code']['masked'].')' : '' }}</span>
                                <div class="intg-secret-input-wrap">
                                    <input
                                        type="password"
                                        name="test_event_code"
                                        placeholder="TEST12345"
                                        autocomplete="off"
                                    >
                                    <button type="button" class="button intg-secret-eye" data-intg-secret-toggle aria-pressed="false">Show</button>
                                </div>
                            </label>

                            <x-input
                                name="currency"
                                label="Currency of lead value"
                                placeholder="INR"
                                :value="$settings['currency'] ?? 'INR'"
                                maxlength="3"
                                required
                            />

                            <p class="muted">The test code is only used by “Send test event”. Real conversions are never marked as tests.</p>
                        </div>
                    </x-card>
                @else
                    <x-card title="Google Ads Account" description="10-digit Google Ads Customer ID that owns your offline conversion actions.">
                        <div class="stack">
                            <x-input name="customer_id" label="Google Ads Customer ID (10 digits)" placeholder="123-456-7890" :value="$settings['customer_id'] ?? ($activeConnection->external_account_id ?? '')" />
                            <x-input name="manager_account_id" label="Manager (MCC) Account ID (optional)" placeholder="987-654-3210" :value="$settings['manager_account_id'] ?? ''" />
                            <x-input name="currency" label="Currency of lead value" placeholder="INR" :value="$settings['currency'] ?? 'INR'" maxlength="3" required />
                        </div>
                    </x-card>
                @endif

                <x-card
                    :title="$provider === 'meta_capi' ? 'Stages to report' : 'Stages to upload'"
                    :description="$provider === 'meta_capi'
                        ? 'Use the same event names in Events Manager when you set up your CRM funnel. Leave a stage blank to skip it.'
                        : 'Map your Atelier BOQ statuses to numeric Google Ads Conversion Action IDs (ctId). Leave a stage blank to skip it.'"
                >
                    @php
                        $savedStages = is_array($settings['stage_mappings'] ?? null) ? $settings['stage_mappings'] : [];
                    @endphp
                    <div class="intg-map-table">
                        <div class="intg-map-head">
                            <span>When a lead becomes</span>
                            <span>{{ $provider === 'meta_capi' ? 'Event name sent' : 'Conversion action ID' }}</span>
                        </div>
                        @foreach($statuses as $stRow)
                            @php
                                $mappedVal = $savedStages[$stRow->public_id] ?? ($savedStages[$stRow->name] ?? '');
                            @endphp
                            <div class="intg-map-row">
                                <div class="intg-map-src">
                                    <strong>{{ $stRow->name }}</strong>
                                </div>
                                <input
                                    type="text"
                                    name="stage_mappings[{{ $stRow->public_id }}]"
                                    value="{{ $mappedVal }}"
                                    placeholder="{{ $provider === 'meta_capi' ? 'e.g. QualifiedLead' : 'e.g. 200000002001' }}"
                                    autocomplete="off"
                                >
                            </div>
                        @endforeach
                        <div class="intg-map-row">
                            <div class="intg-map-src">
                                <strong>Deal Won</strong>
                            </div>
                            <input
                                type="text"
                                name="stage_mappings[Deal Won]"
                                value="{{ $savedStages['Deal Won'] ?? ($savedStages['Converted'] ?? '') }}"
                                placeholder="{{ $provider === 'meta_capi' ? 'ConvertedLead' : '200000002002' }}"
                                autocomplete="off"
                            >
                        </div>
                    </div>
                    <p class="muted intg-mt-sm">Each lead reports each event once. Leads that refused consent are never sent.</p>
                </x-card>
            </div>

            {{-- ROW 2 (Full-Width): Which leads to report --}}
            @php
                $currScope = $settings['lead_scope'] ?? 'provider_only';
                $selSources = is_array($settings['selected_sources'] ?? null) ? $settings['selected_sources'] : [];
            @endphp
            <x-card
                :title="$provider === 'meta_capi' ? 'Which leads to report' : 'Which leads to upload'"
                description="Decides which leads are sent automatically when they reach a mapped stage."
            >
                <div class="stack" data-intg-scope-group>
                    <label class="intg-radio-card">
                        <input type="radio" name="lead_scope" value="provider_only" @checked($currScope === 'provider_only')>
                        <div>
                            <strong>{{ $provider === 'meta_capi' ? 'Only leads from Meta ads' : 'Only leads from Google Ads' }}</strong>
                            <small>{{ $provider === 'meta_capi' ? 'Leads with a Meta lead ID (lead forms) or a Meta click ID. Recommended: Meta optimises on the people its ads brought in.' : 'Leads with Google Ads source or a captured gclid / gbraid / wbraid click identifier. Recommended.' }}</small>
                        </div>
                    </label>

                    <label class="intg-radio-card">
                        <input type="radio" name="lead_scope" value="selected_sources" @checked($currScope === 'selected_sources')>
                        <div>
                            <strong>Leads from chosen sources</strong>
                            <small>Pick the sources below. Matched by {{ $provider === 'meta_capi' ? 'Meta lead ID' : 'click ID' }} when present, otherwise by hashed email and phone.</small>
                            <div class="intg-source-chips intg-mt-sm" data-intg-selected-sources @if($currScope !== 'selected_sources') hidden @endif>
                                @foreach(LeadSource::cases() as $srcCase)
                                    <label class="intg-mini-check">
                                        <input type="checkbox" name="selected_sources[]" value="{{ $srcCase->value }}" @checked(in_array($srcCase->value, $selSources, true))>
                                        <span>{{ $srcCase->label() }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </div>
                    </label>

                    <label class="intg-radio-card">
                        <input type="radio" name="lead_scope" value="all_leads" @checked($currScope === 'all_leads')>
                        <div>
                            <strong>Every lead</strong>
                            <small>Any lead with an email or phone, matched by hashed contact details.</small>
                        </div>
                    </label>
                </div>
            </x-card>

            {{-- ROW 3 (Full-Width): What to send --}}
            @php
                $keyDefs = $provider === 'meta_capi' ? IntegrationCatalog::META_CAPI_MATCH_KEYS : IntegrationCatalog::GOOGLE_OCI_MATCH_KEYS;
                $savedKeys = is_array($settings['match_keys'] ?? null) ? $settings['match_keys'] : array_keys($keyDefs);
            @endphp
            <x-card
                title="What to send"
                :description="$provider === 'meta_capi'
                    ? 'The details Meta uses to find the person. More keys, better match rate. Switch off anything your privacy policy does not cover.'
                    : 'Contact identifiers normalized and SHA-256 hashed before transmission to Google Data Manager API.'"
            >
                <strong class="intg-label-sm">MATCH KEYS</strong>
                <div class="intg-match-grid">
                    @foreach($keyDefs as $mKey => $mInfo)
                        <label class="intg-check-card">
                            <input type="checkbox" name="match_keys[]" value="{{ $mKey }}" @checked(in_array($mKey, $savedKeys, true))>
                            <div>
                                <strong>{{ $mInfo['label'] }}</strong>
                                <small>{{ $mInfo['hint'] }}</small>
                            </div>
                        </label>
                    @endforeach
                </div>

                @if($provider === 'meta_capi')
                    <div class="intg-two-col intg-mt-md">
                        <x-input name="country" label="Country" :value="strtoupper($settings['country'] ?? 'IN')" maxlength="2" />
                        <x-input name="crm_source_name" label="CRM name sent to Meta" :value="$settings['crm_source_name'] ?? 'Atelier BOQ'" />
                    </div>
                @endif

                <div class="intg-two-col intg-mt-md">
                    <label class="intg-check-card">
                        <input type="hidden" name="send_lead_value" value="0">
                        <input type="checkbox" name="send_lead_value" value="1" @checked((bool) ($settings['send_lead_value'] ?? false))>
                        <div>
                            <strong>Send lead value</strong>
                            <small>The lead's total value in {{ $settings['currency'] ?? 'INR' }}, when it has one. Lets {{ $provider === 'meta_capi' ? 'Meta' : 'Google' }} optimise for higher-value leads.</small>
                        </div>
                    </label>
                    <label class="intg-check-card">
                        <input type="hidden" name="require_consent" value="0">
                        <input type="checkbox" name="require_consent" value="1" @checked((bool) ($settings['require_consent'] ?? true))>
                        <div>
                            <strong>Require recorded ad-data consent</strong>
                            <small>Skips automatic conversion export when consent is refused or unknown.</small>
                        </div>
                    </label>
                </div>

                @if($provider === 'google_oci')
                    <label class="intg-check-card intg-mt-sm">
                        <input type="checkbox" name="upload_enabled" value="1" @checked($activeConnection->status === 'connected') @disabled(! ($googleChecklist['can_enable'] ?? false))>
                        <div>
                            <strong>Switch live Google Ads conversion uploads on</strong>
                            <small>{{ ($googleChecklist['can_enable'] ?? false) ? 'Prerequisites complete — ready to queue live conversions.' : 'Complete steps 1 to 3 above to unlock live uploads.' }}</small>
                        </div>
                    </label>
                @endif

                <div class="row intg-mt-md">
                    <x-button type="submit" primary>Save</x-button>
                </div>
            </x-card>
        </form>

        {{-- ROW 4 (Full-Width): Conversions --}}
        <x-card
            title="Conversions"
            :description="$provider === 'meta_capi'
                ? 'Everything reported to Meta. A lead reports each event once.'
                : 'Everything uploaded to Google Ads Data Manager API. A lead reports each event once.'"
            data-intg-delivery-scope
        >
            <x-slot:actions>
                <div class="row">
                    <select aria-label="Filter conversions by status" class="intg-compact-select" data-intg-delivery-filter>
                        <option value="all">All</option>
                        <option value="sent">Sent</option>
                        <option value="waiting">Waiting</option>
                        <option value="failed">Rejected</option>
                        <option value="skipped">Skipped</option>
                    </select>
                    <a class="button" href="{{ route('workspace.integrations.provider', ['provider' => $provider, 'connection' => $activeConnection->public_id]) }}">
                        <x-icon name="refresh" />Refresh
                    </a>
                    @if($conversionStats['rejected'] > 0)
                        <form method="post" action="{{ route('workspace.integrations.conversions.retry') }}" class="intg-inline-form">
                            @csrf
                            <input type="hidden" name="connection_id" value="{{ $activeConnection->public_id }}">
                            <x-button type="submit"><x-icon name="refresh" />Retry failed ({{ $conversionStats['rejected'] }})</x-button>
                        </form>
                    @endif
                </div>
            </x-slot:actions>

            <div class="intg-conv-kpi-bar">
                <div class="intg-stat-pills">
                    <div class="intg-stat-pill is-sent"><span>Sent</span><strong class="tabular">{{ $conversionStats['sent'] }}</strong></div>
                    <div class="intg-stat-pill is-waiting"><span>Waiting</span><strong class="tabular">{{ $conversionStats['waiting'] }}</strong></div>
                    <div class="intg-stat-pill is-rejected"><span>Rejected</span><strong class="tabular">{{ $conversionStats['rejected'] }}</strong></div>
                    <div class="intg-stat-pill is-skipped"><span>Skipped</span><strong class="tabular">{{ $conversionStats['skipped'] }}</strong></div>
                </div>
                <small class="muted">last 30 days</small>
            </div>

            @if($conversionDeliveries->isEmpty())
                <div class="client-empty">
                    <strong>Nothing yet.</strong>
                    <p>Move a lead from this platform to a mapped stage to report the first one.</p>
                </div>
            @else
                <div class="table-scroll">
                    <table class="client-table">
                        <thead>
                            <tr>
                                <th scope="col">Occurred (IST)</th>
                                <th scope="col">Lead</th>
                                <th scope="col">Stage → Event</th>
                                <th scope="col">Consent</th>
                                <th scope="col">Status &amp; Diagnostics</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($conversionDeliveries as $dRow)
                                @php
                                    $outPreview = json_decode((string) ($dRow->payload_preview ?? '{}'), true) ?: [];
                                @endphp
                                <tr data-intg-delivery-row data-delivery-status="{{ $dRow->status }}">
                                    <td class="tabular">{{ DisplayTime::format($dRow->occurred_at, 'd M Y, g:i a') }}</td>
                                    <td>
                                        @if($dRow->lead_public_id)
                                            <a href="{{ route('workspace.leads.show', $dRow->lead_url_reference ?? $dRow->lead_public_id) }}">{{ $dRow->lead_name ?: $dRow->lead_public_id }} <x-icon name="external" class="icon-inline" /></a>
                                        @else
                                            <span class="muted">Sample test lead</span>
                                        @endif
                                    </td>
                                    <td>{{ $dRow->stage_name }} → <code>{{ $dRow->destination_action }}</code></td>
                                    <td>{{ ucfirst($dRow->consent_state) }}</td>
                                    <td>
                                        <div class="row">
                                            <span class="intg-pill-badge is-{{ $dRow->status }}">{{ ucfirst($dRow->status) }}</span>
                                            @if($dRow->status === 'rejected')
                                                <form method="post" action="{{ route('workspace.integrations.conversions.retry') }}" class="intg-inline-form">
                                                    @csrf
                                                    <input type="hidden" name="connection_id" value="{{ $activeConnection->public_id }}">
                                                    <input type="hidden" name="delivery_id" value="{{ $dRow->public_id }}">
                                                    <button type="submit" class="button">Retry</button>
                                                </form>
                                            @endif
                                        </div>
                                        <small class="intg-block-muted">{{ $dRow->diagnostics }}</small>
                                        @if($outPreview !== [])
                                            <details class="intg-payload-details">
                                                <summary>Inspect JSON ({{ (int) ($dRow->attempts ?? 0) }} attempt{{ ((int) ($dRow->attempts ?? 0)) === 1 ? '' : 's' }})</summary>
                                                <pre class="intg-pre">{{ json_encode($outPreview, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                                            </details>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>
    @endif
@endcomponent
