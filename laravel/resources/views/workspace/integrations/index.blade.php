@use('App\Support\DisplayTime')
@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => 'Integrations',
    'breadcrumbTitle' => 'Integrations',
    'description' => 'Bring leads in from your ads, websites and CMS forms, and tell the ad platforms which ones became studio clients.',
])
    @slot('pageStatus')
        <span class="intg-connected-pill">
            <span class="intg-status-dot is-connected" aria-hidden="true"></span>
            <span class="tabular">{{ $connectedCount }} of {{ $availableCount }} connected</span>
        </span>
    @endslot

    @slot('pageActions')
        <a class="button" href="{{ route('workspace.integrations.setup-lab') }}">
            <x-icon name="code" />Setup Lab &amp; Guide
        </a>
        <a class="button" data-panel-refresh href="{{ route('workspace.integrations.index', $showDeliveries ? ['tab' => 'deliveries'] : []) }}">
            <x-icon name="refresh" />Refresh
        </a>
        <button
            type="button"
            class="button {{ $showDeliveries ? 'button-primary' : '' }}"
            aria-pressed="{{ $showDeliveries ? 'true' : 'false' }}"
            data-intg-delivery-toggle
        >
            <x-icon name="activity" />Delivery log
        </button>
    @endslot

    <x-kpi-cards aria-label="Integration summary" :items="[
        ['label' => 'Connected', 'value' => $connectedCount, 'note' => 'Sending or receiving now', 'icon' => 'check'],
        ['label' => 'Available', 'value' => $availableCount, 'note' => 'Ready to connect', 'icon' => 'layers'],
        ['label' => 'Needs attention', 'value' => $attentionCount, 'note' => $attentionCount > 0 ? 'Open it and read the message' : 'Nothing to fix', 'icon' => 'warning', 'tone' => $attentionCount > 0 ? 'danger' : null],
        ['label' => 'Last lead received', 'value' => $lastLeadHuman, 'note' => 'From any channel', 'icon' => 'clock'],
    ]" />

    {{-- Main Channels View (Filter Bar + 6 Core Connector Cards + Published BOQ Popup Widgets) --}}
    <div class="stack" data-intg-channels-panel @if($showDeliveries) hidden @endif>
        <div class="intg-filter-bar" role="toolbar" aria-label="Filter integrations">
            <div class="intg-cat-tabs" role="group" aria-label="Integration category">
                <button type="button" class="intg-cat-tab is-active" data-intg-cat="all">All channels</button>
                @if(($metaPlanIncluded ?? false) || ($googlePlanIncluded ?? false))
                    <button type="button" class="intg-cat-tab" data-intg-cat="ads">Ads &amp; social</button>
                @endif
                <button type="button" class="intg-cat-tab" data-intg-cat="forms">Websites &amp; forms</button>
                <button type="button" class="intg-cat-tab" data-intg-cat="widgets">BOQ popup widgets</button>
            </div>

            <div class="intg-filter-right">
                <label class="intg-search-box">
                    <x-icon name="search" />
                    <input
                        type="search"
                        placeholder="Search integrations"
                        aria-label="Search integrations"
                        autocomplete="off"
                        data-intg-search
                    >
                </label>
                <button
                    type="button"
                    class="intg-connected-toggle"
                    aria-pressed="false"
                    data-intg-connected-only
                >
                    <span class="intg-status-dot" aria-hidden="true"></span>
                    <span>Connected only</span>
                </button>
            </div>
        </div>

        <section class="intg-cards-grid" aria-label="Lead and conversion integrations" data-intg-grid>
            @foreach($cards as $card)
                @php
                    $isConnected = $card['status'] === 'connected';
                    $isPaused = $card['status'] === 'paused';
                    $isAttention = $card['status'] === 'needs_attention';
                    $detailUrl = route('workspace.integrations.provider', ['provider' => $card['slug']]);
                    $searchHay = strtolower($card['name'].' '.$card['category_label'].' '.$card['direction_label'].' '.$card['summary']);
                @endphp
                <article
                    class="intg-card {{ $isConnected ? 'is-connected' : ($isAttention ? 'is-attention' : '') }}"
                    data-intg-card
                    data-category="{{ $card['category'] }}"
                    data-connected="{{ $isConnected ? '1' : '0' }}"
                    data-search="{{ $searchHay }}"
                >
                    <div class="intg-card-top">
                        <div class="intg-card-head">
                            @include('workspace.integrations.brand-icon', ['brand' => $card['brand']])
                            <div class="intg-card-titles">
                                <h3><a href="{{ $detailUrl }}">{{ $card['name'] }}</a></h3>
                                <p>{{ $card['category_label'] }} · {{ $card['direction_label'] }}</p>
                            </div>
                        </div>
                        @if(($card['requires_meta_plan'] && ! $metaPlanIncluded) || (($card['requires_google_plan'] ?? false) && ! ($googlePlanIncluded ?? false)))
                            <span class="intg-plan-tag" title="Not included in your current plan. Upgrade in Plan &amp; Billing.">Paid plan</span>
                        @endif
                    </div>

                    <p class="intg-card-desc">{{ $card['summary'] }}</p>

                    <div class="intg-card-status-row">
                        <span class="intg-status-inline">
                            <span class="intg-status-dot {{ $isConnected ? 'is-connected' : ($isPaused ? 'is-paused' : ($isAttention ? 'is-attention' : '')) }}" aria-hidden="true"></span>
                            <span>{{ $card['status_label'] }}</span>
                        </span>
                        <small class="intg-activity-meta">{{ $card['activity_label'] }}</small>
                    </div>
                    @if($card['note'])
                        <p class="intg-card-note">{{ $card['note'] }}</p>
                    @endif

                    @php
                        $isPlanLocked = ($card['requires_meta_plan'] && ! $metaPlanIncluded) || (($card['requires_google_plan'] ?? false) && ! ($googlePlanIncluded ?? false));
                    @endphp
                    <div class="intg-card-foot">
                        <a class="intg-details-link" href="{{ route('workspace.integrations.setup-lab', ['connector' => $card['lab_id']]) }}#laravel-{{ $card['lab_id'] }}">
                            <x-icon name="external" /><span>Setup guide</span>
                        </a>
                        @if($isPlanLocked)
                            <a class="button button-primary intg-cta-connect" href="{{ route('workspace.account.billing') }}">
                                <span>Upgrade plan</span><x-icon name="forward" />
                            </a>
                        @elseif($isConnected || $isPaused || $isAttention)
                            <a class="button intg-cta-manage" href="{{ $detailUrl }}">
                                <x-icon name="sliders" /><span>Manage</span>
                            </a>
                        @else
                            <a class="button button-primary intg-cta-connect" href="{{ $detailUrl }}">
                                <span>Connect</span><x-icon name="forward" />
                            </a>
                        @endif
                    </div>
                </article>
            @endforeach
        </section>

        <div class="client-empty" data-intg-empty hidden>
            <strong>No integrations match your filter.</strong>
            <p>Clear your search or turn off “Connected only” to view all channels.</p>
        </div>

        {{-- Native BOQ Published Popup Widgets Section --}}
        <x-card
            title="Atelier BOQ Popup & Hosted Widgets"
            description="Owned popup forms built directly inside Atelier BOQ with 10 studio color palettes."
            data-intg-widgets-card
        >
            <x-slot:actions>
                <div class="row">
                    <a class="button" href="{{ route('workspace.widget-studio.index') }}"><x-icon name="palette" />Popup Form Designs</a>
                    <a class="button button-primary" href="{{ route('workspace.lead-forms.index') }}"><x-icon name="form" />Manage Lead Forms</a>
                </div>
            </x-slot:actions>

            @if($publishedWidgets->isNotEmpty())
                <div class="intg-widgets-list">
                    @foreach($publishedWidgets as $wForm)
                        <div class="intg-widget-row">
                            <div class="intg-widget-info">
                                <strong>{{ $wForm->title }}</strong>
                                <small>Published BOQ widget · {{ route('public.widget.show', $wForm->public_id) }}</small>
                            </div>
                            <div class="row">
                                <button type="button" class="button" data-copy-text="{{ route('public.widget.show', $wForm->public_id) }}">
                                    <x-icon name="copy" />Copy link
                                </button>
                                <a class="button" href="{{ route('public.widget.show', $wForm->public_id) }}" target="_blank" rel="noopener noreferrer">
                                    <x-icon name="external" />Open widget
                                </a>
                            </div>
                        </div>
                    @endforeach
                </div>
            @else
                <p class="muted">No BOQ popup forms published yet. Create a lead form to generate an embeddable studio popup.</p>
            @endif
        </x-card>
    </div>

    {{-- Inline Toggled Delivery Log Panel (Matches SmoothSales CRM Delivery Log Toggle) --}}
    <section class="stack" aria-label="Delivery log" data-intg-deliveries-panel data-intg-delivery-scope @if(! $showDeliveries) hidden @endif>
        @php
            $hasRejectedConversions = $outboundDeliveries->contains(fn ($d) => $d->status === 'rejected');
        @endphp
        <x-card
            title="Delivery log"
            description="The last 100 inbound webhook receipts and outbound conversion deliveries across Meta, Google Ads, Website, and WordPress."
        >
            <x-slot:actions>
                <div class="row">
                    <select
                        name="delivery_status"
                        aria-label="Filter by delivery status"
                        class="intg-compact-select"
                        data-intg-delivery-filter
                    >
                        <option value="all" @selected($deliveryStatusFilter === 'all')>All statuses</option>
                        <option value="processed" @selected($deliveryStatusFilter === 'processed')>Processed</option>
                        <option value="sent" @selected($deliveryStatusFilter === 'sent')>Sent / Validated</option>
                        <option value="test_verified" @selected($deliveryStatusFilter === 'test_verified')>Test verified</option>
                        <option value="discovered" @selected($deliveryStatusFilter === 'discovered')>Discovered (unmapped)</option>
                        <option value="waiting" @selected($deliveryStatusFilter === 'waiting')>Waiting</option>
                        <option value="skipped" @selected($deliveryStatusFilter === 'skipped')>Skipped</option>
                        <option value="failed" @selected($deliveryStatusFilter === 'failed')>Failed / Rejected</option>
                    </select>
                    <a class="button" href="{{ route('workspace.integrations.index', ['tab' => 'deliveries']) }}">
                        <x-icon name="refresh" />Refresh
                    </a>
                    @if($hasRejectedConversions)
                        <form method="post" action="{{ route('workspace.integrations.conversions.retry') }}" class="intg-inline-form">
                            @csrf
                            <x-button type="submit"><x-icon name="refresh" />Retry failed</x-button>
                        </form>
                    @endif
                </div>
            </x-slot:actions>

            <h3 class="intg-subhead">Inbound Lead Receipts ({{ $inboundDeliveries->count() }})</h3>
            @if($inboundDeliveries->isEmpty())
                <div class="client-empty">
                    <strong>Nothing received yet.</strong>
                    <p>Connect a website or ad platform, or run a sample test from any connector screen.</p>
                </div>
            @else
                <div class="table-scroll">
                    <table class="client-table">
                        <thead>
                            <tr>
                                <th scope="col">Received (IST)</th>
                                <th scope="col">Channel</th>
                                <th scope="col">Event / Summary &amp; Payload</th>
                                <th scope="col">Status</th>
                                <th scope="col">BOQ Lead</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($inboundDeliveries as $rec)
                                @php
                                    $recSnap = json_decode((string) ($rec->payload_snapshot ?? '{}'), true) ?: [];
                                    $recAttr = json_decode((string) ($rec->attribution ?? '{}'), true) ?: [];
                                    $recInspector = array_filter([
                                        'event_id' => $rec->external_event_id,
                                        'form_id' => $rec->external_form_id ?? null,
                                        'page_url' => $rec->page_url,
                                        'fields' => $recSnap,
                                        'attribution' => $recAttr,
                                    ], fn ($v) => $v !== null && $v !== '' && $v !== []);
                                @endphp
                                <tr data-intg-delivery-row data-delivery-status="{{ $rec->status }}">
                                    <td class="tabular">{{ DisplayTime::format($rec->received_at, 'd M Y, g:i a') }}</td>
                                    <td>
                                        <strong>{{ $rec->connection_name }}</strong>
                                        <small class="intg-block-muted">{{ strtoupper($rec->provider) }}{{ $rec->is_test ? ' · TEST' : '' }}</small>
                                    </td>
                                    <td>
                                        <span>{{ $rec->summary ?: $rec->external_event_id }}</span>
                                        @if($rec->error_message)
                                            <small class="intg-err-note">{{ $rec->error_message }}</small>
                                        @elseif($rec->page_url)
                                            <small class="intg-block-muted">{{ $rec->page_url }}</small>
                                        @endif
                                        @if($recInspector !== [])
                                            <details class="intg-payload-details">
                                                <summary>Inspect payload</summary>
                                                <pre class="intg-pre">{{ json_encode($recInspector, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                                            </details>
                                        @endif
                                    </td>
                                    <td>
                                        <span class="intg-pill-badge is-{{ str_replace('_', '-', $rec->status) }}">{{ str_replace('_', ' ', ucfirst($rec->status)) }}</span>
                                    </td>
                                    <td>
                                        @if($rec->lead_public_id)
                                            <a class="button" href="{{ route('workspace.leads.show', $rec->lead_url_reference ?? $rec->lead_public_id) }}">
                                                {{ $rec->lead_name ?: 'Open lead' }} <x-icon name="external" class="icon-inline" />
                                            </a>
                                        @else
                                            <span class="muted">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if($outboundDeliveries->isNotEmpty())
                <h3 class="intg-subhead intg-mt-lg">Outbound Ad Conversions ({{ $outboundDeliveries->count() }})</h3>
                <div class="table-scroll">
                    <table class="client-table">
                        <thead>
                            <tr>
                                <th scope="col">Occurred (IST)</th>
                                <th scope="col">Destination</th>
                                <th scope="col">Stage → Action</th>
                                <th scope="col">Consent</th>
                                <th scope="col">Status &amp; Diagnostics</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($outboundDeliveries as $conv)
                                @php
                                    $convPreview = json_decode((string) ($conv->payload_preview ?? '{}'), true) ?: [];
                                @endphp
                                <tr data-intg-delivery-row data-delivery-status="{{ $conv->status }}">
                                    <td class="tabular">{{ DisplayTime::format($conv->occurred_at, 'd M Y, g:i a') }}</td>
                                    <td>
                                        <strong>{{ $conv->connection_name }}</strong>{{ $conv->is_test ? ' (Test)' : '' }}
                                        @if($conv->lead_public_id)
                                            <small class="intg-block-muted">
                                                <a href="{{ route('workspace.leads.show', $conv->lead_url_reference ?? $conv->lead_public_id) }}">{{ $conv->lead_name ?: $conv->lead_public_id }} <x-icon name="external" class="icon-inline" /></a>
                                            </small>
                                        @endif
                                    </td>
                                    <td>{{ $conv->stage_name }} → <code>{{ $conv->destination_action }}</code></td>
                                    <td>{{ ucfirst($conv->consent_state) }}</td>
                                    <td>
                                        <div class="row">
                                            <span class="intg-pill-badge is-{{ $conv->status }}">{{ ucfirst($conv->status) }}</span>
                                            @if($conv->status === 'rejected')
                                                <form method="post" action="{{ route('workspace.integrations.conversions.retry') }}" class="intg-inline-form">
                                                    @csrf
                                                    <input type="hidden" name="delivery_id" value="{{ $conv->public_id }}">
                                                    <button type="submit" class="button">Retry</button>
                                                </form>
                                            @endif
                                        </div>
                                        <small class="intg-block-muted">{{ $conv->diagnostics }}</small>
                                        @if($convPreview !== [])
                                            <details class="intg-payload-details">
                                                <summary>Inspect JSON ({{ (int) ($conv->attempts ?? 0) }} attempt{{ ((int) ($conv->attempts ?? 0)) === 1 ? '' : 's' }})</summary>
                                                <pre class="intg-pre">{{ json_encode($convPreview, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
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
    </section>
@endcomponent
