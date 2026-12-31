@use('App\Domain\Crm\LeadJourney')
@use('App\Domain\Crm\LeadSource')
@use('App\Support\FormAnswer')
@use('Illuminate\Support\Carbon')
@use('Illuminate\Support\Str')

@php
    $canAccessBoq = \Illuminate\Support\Facades\Gate::any([
        \App\Domain\Identity\Permission::ViewBoq->value,
        \App\Domain\Identity\Permission::EditBoq->value,
    ]);
    $canAccessSiteVisits = app(\App\Domain\Crm\SiteVisitWorkflow::class)->canAccessSiteVisits(request()->attributes->get('membership'));
    $sections = [
        'overview' => ['Overview', 'grid', null],
        'conversation' => ['Conversations', 'message', $notes->total()],
        ...(($whatsapp ?? null) !== null ? ['whatsapp' => ['WhatsApp', 'whatsapp', $whatsapp['unread'] > 0 ? $whatsapp['unread'] : null]] : []),
        'requirements' => ['Requirements', 'file', $responses->total()],
        'site_visit' => ['Site visit', 'location', $siteVisitsCount],
    ];
    if ($canAccessBoq) {
        $sections['commercial'] = ['BOQ & quotation', 'layers', null];
    }
    if (($convertedClient ?? null) && ($convertedProject ?? null)) {
        // A client has one profile, so its tab carries no number (the project count is shown inside the tab).
        $sections['client'] = ['Client profile', 'user', null];
        // The number is this project's uploaded files; nothing is shown while there are none.
        $projectFileCount = (int) ($projectDocsCount ?? (($projectDocuments ?? null)?->total() ?? 0));
        $sections['project'] = ['Project & files', 'folder', $projectFileCount > 0 ? $projectFileCount : null];
    }
    $initials = Str::of((string) $lead->name)->explode(' ')->filter()
        ->take(2)->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))->implode('');
    $source = LeadSource::from($lead->source);
    $intake = json_decode($lead->intake ?? '{}', true);
    $visitStatus = LeadJourney::siteVisitStatus($journey);
    $followUp = $journey->next_follow_up ?? $lead->callback_at;
    $platformCode = strtoupper((string) ($intake['source_platform'] ?? ''));
    $platformLabel = match ($platformCode) {
        'WIDGET' => 'BOQ Popup Widget',
        'WORDPRESS' => 'WordPress',
        'WEBSITE' => 'Website Script / Webhook',
        'META' => 'Meta Lead Ads',
        'GOOGLE' => 'Google Ads Lead Forms',
        default => null,
    };
    $latestReceipt = ($inboundReceipts ?? collect())->first();
    $latestReceiptAttr = $latestReceipt && ! empty($latestReceipt->attribution)
        ? (json_decode((string) $latestReceipt->attribution, true) ?: [])
        : [];
    $effectiveFormName = $intake['form_name'] ?? ($resolvedFormTitle ?? null);
    $effectivePageUrl = $intake['website_page'] ?? ($latestReceipt->page_url ?? null);
    $effectiveLandingUrl = $intake['landing_page'] ?? ($latestReceiptAttr['landing_page'] ?? null);
    $effectiveReferrer = $intake['referrer'] ?? ($latestReceiptAttr['referrer'] ?? null);
    $utmPair = implode(' / ', array_filter([
        $intake['utm_source'] ?? ($latestReceiptAttr['utm_source'] ?? null),
        $intake['utm_medium'] ?? ($latestReceiptAttr['utm_medium'] ?? null),
    ]));
    $utmCampaignVal = $intake['utm_campaign'] ?? ($latestReceiptAttr['utm_campaign'] ?? null);
    $utmIdVal = $intake['utm_id'] ?? ($latestReceiptAttr['utm_id'] ?? null);
    $utmTermVal = $intake['utm_term'] ?? ($latestReceiptAttr['utm_term'] ?? null);
    $utmContentVal = $intake['utm_content'] ?? ($latestReceiptAttr['utm_content'] ?? null);
    $customUrlParams = [];
    if (! empty($intake['custom_url_params']) && is_string($intake['custom_url_params'])) {
        $decodedCustomUrl = json_decode($intake['custom_url_params'], true);
        if (is_array($decodedCustomUrl)) {
            $customUrlParams = $decodedCustomUrl;
        }
    } elseif (! empty($latestReceiptAttr['custom_params']) && is_string($latestReceiptAttr['custom_params'])) {
        $decodedCustomUrl = json_decode($latestReceiptAttr['custom_params'], true);
        if (is_array($decodedCustomUrl)) {
            $customUrlParams = $decodedCustomUrl;
        }
    }
    $clickIds = array_filter([
        'Google click ID (gclid)' => $intake['gclid'] ?? ($latestReceiptAttr['gclid'] ?? null),
        'gbraid' => $intake['gbraid'] ?? ($latestReceiptAttr['gbraid'] ?? null),
        'wbraid' => $intake['wbraid'] ?? ($latestReceiptAttr['wbraid'] ?? null),
        'dclid' => $intake['dclid'] ?? ($latestReceiptAttr['dclid'] ?? null),
        'Microsoft click ID (msclkid)' => $intake['msclkid'] ?? ($latestReceiptAttr['msclkid'] ?? null),
        'TikTok click ID (ttclid)' => $intake['ttclid'] ?? ($latestReceiptAttr['ttclid'] ?? null),
        'LinkedIn click ID (li_fat_id)' => $intake['li_fat_id'] ?? ($latestReceiptAttr['li_fat_id'] ?? null),
        'Facebook click ID (fbclid)' => $intake['fbclid'] ?? ($latestReceiptAttr['fbclid'] ?? null),
        'Meta click cookie (fbc)' => $intake['fbc'] ?? ($latestReceiptAttr['fbc'] ?? null),
        'Meta browser ID (fbp)' => $intake['fbp'] ?? ($latestReceiptAttr['fbp'] ?? null),
        'External ad lead ID' => $intake['external_lead_id'] ?? ($latestReceiptAttr['external_lead_id'] ?? null),
    ], fn ($v) => is_string($v) && trim($v) !== '');
    $isMetaDetail = in_array($source->value, ['meta', 'facebook', 'instagram'], true) || $platformCode === 'META';
    $isGoogleDetail = $source->value === 'google_ads' || $platformCode === 'GOOGLE';
    if ($isMetaDetail && isset($clickIds['External ad lead ID'])) {
        $clickIds = ['Meta lead ID' => $clickIds['External ad lead ID']] + array_diff_key($clickIds, ['External ad lead ID' => true]);
    }
    $rawMetaSub = strtolower(trim((string) ($intake['platform'] ?? ($intake['site_source_name'] ?? ($latestReceiptAttr['platform'] ?? ($latestReceiptAttr['site_source_name'] ?? ''))))));
    $metaSubLabel = match (true) {
        in_array($rawMetaSub, ['ig', 'instagram'], true) || $source->value === 'instagram' => 'Instagram',
        in_array($rawMetaSub, ['fb', 'facebook'], true) || $source->value === 'facebook' => 'Facebook',
        in_array($rawMetaSub, ['msg', 'messenger'], true) => 'Messenger',
        in_array($rawMetaSub, ['an', 'audience_network'], true) => 'Audience Network',
        default => null,
    };
    $rawGoogleNet = strtolower(trim((string) ($intake['network'] ?? ($latestReceiptAttr['network'] ?? ''))));
    $googleSubLabel = match ($rawGoogleNet) {
        'g' => 'Search',
        's' => 'Search Partners',
        'd' => 'Display',
        'ytv', 'yts', 'youtube' => 'YouTube',
        'x' => 'Performance Max',
        'vp' => 'Video Partners',
        default => ($rawGoogleNet !== '' ? ucfirst($rawGoogleNet) : null),
    };
    $resolvedPlatformDisplay = match (true) {
        $isMetaDetail => $metaSubLabel ? 'Meta ('.$metaSubLabel.')' : 'Meta',
        $isGoogleDetail => $googleSubLabel ? 'Google ('.$googleSubLabel.')' : 'Google',
        default => $platformLabel,
    };
    $rawTraffic = strtolower(trim((string) ($intake['traffic'] ?? '')));
    $hasPaidSignal = ! empty($lead->ad_id) || ! empty($lead->campaign_id) || ! empty($lead->ad_set_id) || ! empty($intake['fbclid']) || ! empty($intake['gclid']) || ! empty($intake['gbraid']) || ! empty($intake['wbraid']);
    if ($rawTraffic === '' && ($isMetaDetail || $isGoogleDetail)) {
        $rawTraffic = $hasPaidSignal ? 'paid' : 'organic';
    }
    $resolvedTrafficDisplay = match (true) {
        $isMetaDetail && $rawTraffic === 'paid' => 'Paid Ad (Meta Ads)',
        $isMetaDetail && $rawTraffic === 'organic' => 'Organic / Direct ('.($metaSubLabel ?? 'Meta').' Page)',
        $isGoogleDetail && $rawTraffic === 'paid' => 'Paid Ad (Google Ads)',
        $isGoogleDetail && $rawTraffic === 'organic' => 'Organic / Direct (Google)',
        $rawTraffic !== '' => ucfirst($rawTraffic),
        default => 'Not captured',
    };
    $resolvedChannelDisplay = match (true) {
        $isMetaDetail && $rawTraffic === 'paid' => 'Meta lead ad',
        $isMetaDetail => 'Meta ('.($metaSubLabel ?? 'Direct').')',
        $isGoogleDetail && $rawTraffic === 'paid' => 'Google Ads',
        $isGoogleDetail => 'Google',
        default => $source->label(),
    };
    $attribution = array_filter([
        'Channel' => $resolvedChannelDisplay,
        'Platform' => $resolvedPlatformDisplay,
        'Traffic type' => $resolvedTrafficDisplay,
        'Page' => $intake['page_name'] ?? ($latestReceiptAttr['page_name'] ?? null),
        'Form' => $effectiveFormName,
        'Website domain' => $intake['site_domain'] ?? null,
        'Campaign' => $intake['campaign_name'] ?? ($latestReceiptAttr['campaign_name'] ?? null),
        'Ad set' => $intake['ad_set_name'] ?? ($latestReceiptAttr['ad_set_name'] ?? null),
        'Ad' => $intake['ad_name'] ?? ($latestReceiptAttr['ad_name'] ?? null),
        'UTM source / medium' => $utmPair !== '' ? $utmPair : null,
        'UTM campaign' => $utmCampaignVal,
        'UTM ID' => $utmIdVal,
        'UTM term' => $utmTermVal,
        'UTM content' => $utmContentVal,
        'Keyword' => $intake['keyword'] ?? ($latestReceiptAttr['keyword'] ?? null),
        'Ad group name' => $intake['adgroupname'] ?? ($latestReceiptAttr['adgroupname'] ?? null),
        'Match type' => $intake['matchtype'] ?? ($latestReceiptAttr['matchtype'] ?? null),
        'Ad network' => $intake['network'] ?? ($latestReceiptAttr['network'] ?? null),
        'Device / model' => trim(implode(' · ', array_filter([
            $intake['device'] ?? ($latestReceiptAttr['device'] ?? null),
            $intake['devicemodel'] ?? ($latestReceiptAttr['devicemodel'] ?? null),
        ]))) ?: null,
        'Target / placement' => trim(implode(' · ', array_filter([
            $intake['target'] ?? ($latestReceiptAttr['target'] ?? null),
            $intake['placement'] ?? ($latestReceiptAttr['placement'] ?? null),
            $intake['extension'] ?? ($latestReceiptAttr['extension'] ?? null),
        ]))) ?: null,
        'Google Ads source' => $intake['gad_source'] ?? ($latestReceiptAttr['gad_source'] ?? null),
        'Form ID' => $lead->form_id ?: ($intake['form_id'] ?? null),
        'Campaign ID' => $lead->campaign_id ?: ($intake['campaign_id'] ?? null),
        'Ad set ID' => $lead->ad_set_id ?: ($intake['ad_set_id'] ?? null),
        'Ad group ID' => $lead->ad_group_id ?: ($intake['ad_group_id'] ?? null),
        'Ad / creative ID' => $lead->ad_id ?: ($intake['creative'] ?? ($latestReceiptAttr['creative'] ?? null)),
        'Created' => ! empty($lead->created_at) ? \App\Support\DisplayTime::format($lead->created_at, 'd M Y, g:i A') : null,
    ], fn ($v, $k) => in_array($k, ['Channel', 'Platform', 'Traffic type'], true) || ($v !== null && $v !== ''), ARRAY_FILTER_USE_BOTH);
    [$calls, $remarks] = $notes->getCollection()->partition(fn ($note) => $note->kind === 'lead.call');
    $waRaw = preg_replace('/\D+/', '', (string) (($intake['whatsapp'] ?? null) ?: $lead->phone));
    if (strlen($waRaw) === 11 && str_starts_with($waRaw, '0')) {
        $waRaw = '91'.substr($waRaw, 1);
    } elseif (strlen($waRaw) === 10) {
        $waRaw = '91'.$waRaw;
    }
    $waHref = $waRaw !== '' ? 'https://wa.me/'.$waRaw : null;
@endphp
@php
    $headerTitle = match ($tab) {
        'client' => ($convertedClient->name ?? 'Client profile'),
        'project' => ($convertedProject->name ?? 'Project details'),
        default => 'Lead details',
    };
    $headerDescription = match ($tab) {
        'client' => 'Converted customer profile, linked interior projects, and private client files.',
        'project' => 'Confirmed interior project specifications, BOQ scope, and site documents.',
        default => 'Manage the complete enquiry, costing, client, and project lifecycle in one place.',
    };
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => $headerTitle, 'breadcrumbTitle' => match ($tab) { 'client' => 'Clients', 'project' => 'Projects', default => 'Lead details' }, 'description' => $headerDescription])
    @php
        $leadRef = $lead->url_reference ?? $lead->public_id;
        $leadTabUrl = fn (string $reference, string $key): string => route(match ($key) {
            'conversation' => 'workspace.leads.conversations',
            'whatsapp' => 'workspace.leads.whatsapp',
            'requirements' => 'workspace.leads.requirements',
            'site_visit' => 'workspace.leads.site-visit',
            'commercial' => 'workspace.leads.commercial',
            'client' => 'workspace.leads.client',
            'project' => 'workspace.leads.project',
            default => 'workspace.leads.show',
        }, $reference);
    @endphp
    @if(in_array($tab, ['client', 'project'], true) || ($convertedClient ?? null) !== null)
    @slot('pageActions')
        @if($tab === 'client')
            <a class="button" href="{{ route('workspace.clients.index') }}"><x-icon name="back" />All clients</a>
        @elseif($tab === 'project')
            <a class="button" href="{{ route('workspace.projects.index') }}"><x-icon name="back" />All projects</a>
        @endif
        @if(($convertedClient ?? null) !== null)
            @can(App\Domain\Identity\Permission::EditLeads->value)
                <form method="post" action="{{ route('workspace.clients.enquiries.store', $convertedClient->public_id) }}" data-submit-once>
                    @csrf
                    <input type="hidden" name="request_key" value="{{ (string) Str::uuid() }}">
                    <x-button primary><x-icon name="add" />New enquiry for this client</x-button>
                </form>
            @endcan
        @endif
    @endslot
    @endif
    <div class="lead-detail">
        @php
            $detailSubCount = max(1, (int) ($lead->submission_count ?? 1));
            // A new lead of an existing client is that client's 2nd, 3rd … enquiry, not a first one.
            $clientEnquiryNo = max(1, (int) ($clientEnquiryNumber ?? 1));
            $enquiryOrdinal = $clientEnquiryNo.(($clientEnquiryNo % 100 >= 11 && $clientEnquiryNo % 100 <= 13) ? 'th' : (['th', 'st', 'nd', 'rd'][$clientEnquiryNo % 10] ?? 'th')).' enquiry';
            $detailAltPhones = array_values(array_filter(json_decode((string) ($lead->alternate_phones ?? '[]'), true) ?: []));
            $detailAltEmails = array_values(array_filter(json_decode((string) ($lead->alternate_emails ?? '[]'), true) ?: []));
            $heroCallCount = (int) ($journey->call_attempts_count ?? 0);
            $heroLastCall = $journey->latest_call_attempt ?? null;
            $heroBudget = ! empty($intake['budget']) && is_numeric($intake['budget'])
                ? '₹'.\App\Support\DisplayTime::formatInr((float) $intake['budget'])
                : ($intake['budget'] ?? null);
            $heroAddedAgo = Carbon::parse($lead->created_at, 'UTC')->diffForHumans();
        @endphp
        <div class="ld-toolbar">
            <div class="ld-toolbar-nav">
                <a class="button" href="{{ route('workspace.leads.index') }}"><x-icon name="list" />All leads</a>
                @if($neighbours !== null)
                    <nav class="lead-walk" aria-label="Other leads of this list">
                        @foreach(['previous' => 'Previous', 'next' => 'Next'] as $side => $sideLabel)
                            @php $beside = $neighbours[$side]; @endphp
                            @if($beside)
                                {{-- The same tab of the other lead; a client or project tab may not exist there. --}}
                                <a class="button" rel="{{ $side === 'next' ? 'next' : 'prev' }}" href="{{ $leadTabUrl($beside->url_reference ?? $beside->public_id, in_array($tab, ['client', 'project'], true) ? 'overview' : $tab) }}" title="{{ $sideLabel }} lead: {{ $beside->name }}" aria-label="{{ $sideLabel }} lead: {{ $beside->name }}"><x-icon name="forward" :class="$side === 'previous' ? 'lead-walk-back' : null" /><span>{{ $sideLabel }}</span></a>
                            @else
                                <button type="button" class="button" disabled title="{{ $side === 'next' ? 'This is the last lead of the list' : 'This is the first lead of the list' }}" aria-label="{{ $sideLabel }} lead"><x-icon name="forward" :class="$side === 'previous' ? 'lead-walk-back' : null" /><span>{{ $sideLabel }}</span></button>
                            @endif
                        @endforeach
                    </nav>
                @endif
            </div>
            <div class="ld-hero-cta-row" role="group" aria-label="Lead actions">
                @if($lead->phone)
                    <button type="button" class="button is-call-cta" data-dialog-open="call-outcome" data-dial-phone="{{ $lead->phone }}"><x-icon name="phone" />Call</button>
                @else
                    <button type="button" class="button is-call-cta" data-dialog-open="call-outcome"><x-icon name="phone" />Log call</button>
                @endif
                @if($waHref)
                    <a class="button is-wa-cta" href="{{ $waHref }}" target="_blank" rel="noopener noreferrer"><x-icon name="whatsapp" />WhatsApp</a>
                @endif
                <button type="button" class="button" data-dialog-open="schedule-follow-up"><x-icon name="clock" />Follow-up</button>
                <button type="button" class="button" data-dialog-open="schedule-site-visit"><x-icon name="location" />Site visit</button>
                <button type="button" class="button" data-dialog-open="complete-lead-drawer"><x-icon name="check" />{{ ! empty($distributionMeta['completed_at']) ? 'Closing note' : 'Complete lead' }}</button>
                @include('workspace.leads.conversion-action', ['label' => 'Convert to Client'])
                <details class="ld-more-menu ld-hero-more">
                    <summary class="button ld-hero-more-btn" aria-label="More lead actions" title="More lead actions"><x-icon name="more" /></summary>
                    <div class="ld-more-popover" role="menu">
                        <button type="button" class="ld-more-item mobile-only-item" role="menuitem" data-dialog-open="schedule-site-visit"><x-icon name="location" /><span>Site visit</span></button>
                        <button type="button" class="ld-more-item mobile-only-item" role="menuitem" data-dialog-open="complete-lead-drawer"><x-icon name="check" /><span>{{ ! empty($distributionMeta['completed_at']) ? 'Closing note' : 'Complete lead' }}</span></button>
                        <button type="button" class="ld-more-item" role="menuitem" data-dialog-open="lead-profile"><x-icon name="edit" /><span>Edit profile</span></button>
                        @if(\Illuminate\Support\Facades\Gate::allows(\App\Domain\Identity\Permission::DeleteLeads->value))
                        <form method="post" action="{{ route(! empty($lead->archived_at) ? 'workspace.leads.restore' : 'workspace.leads.archive', $lead->url_reference ?? $lead->public_id) }}" data-submit-once
                            data-confirm="{{ ! empty($lead->archived_at) ? 'Restore this lead? Previously open work will return with its original due dates.' : 'Archive this lead? Its activity history is kept and open work is held until restore.' }}">
                            @csrf
                            @method('PATCH')
                            <button type="submit" class="ld-more-item" role="menuitem"><x-icon name="archive" /><span>{{ ! empty($lead->archived_at) ? 'Restore lead' : 'Archive lead' }}</span></button>
                        </form>
                        @if((int) ($journey->boqs ?? 0) === 0 && (int) ($journey->quotations_count ?? 0) === 0 && (int) ($journey->converted ?? 0) === 0)
                            <form method="post" action="{{ route('workspace.leads.destroy', $lead->url_reference ?? $lead->public_id) }}" data-submit-once data-confirm="Permanently delete this lead, its activity history and all site visit files? Archive preserves the history.">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="ld-more-item is-danger" role="menuitem"><x-icon name="trash" /><span>Delete lead</span></button>
                            </form>
                        @endif
                        @endif
                    </div>
                </details>
            </div>
        </div>
        <section class="card lead-detail-profile ld-hero-card">
            <div class="ld-hero-top">
                <div class="lead-detail-person">
                    <span class="lead-detail-avatar" aria-hidden="true">{{ $initials }}</span>
                    <div class="lead-detail-person-copy">
                        <div class="lead-detail-name">
                            <h2>{{ $lead->name }}</h2>
                            <x-badge>{{ $status->name }}</x-badge>
                            <span class="ld-count-chip {{ $detailSubCount > 1 ? 'is-repeat' : '' }}" title="Submitted {{ $detailSubCount }} {{ Str::plural('time', $detailSubCount) }}">{{ $detailSubCount > 1 ? 'Repeat · '.$detailSubCount.'×' : $enquiryOrdinal }}</span>
                            <span class="ld-ref-chip">#{{ substr($lead->public_id, -6) }}</span>
                            @if($heroLastCall)
                                <x-badge :tone="$heroLastCall->outcome_tone" data-last-call-outcome title="Outcome of the last call · {{ $heroLastCall->at_ist }}">Last call · {{ $heroLastCall->outcome }}</x-badge>
                            @endif
                            @if(($returningClient ?? null) !== null)
                                <x-badge tone="warning">Repeat client</x-badge>
                            @endif
                            @if(($convertedClient ?? null) && ($convertedProject ?? null))
                                <x-badge tone="success">{{ ucfirst($convertedProject->status) }} project</x-badge>
                            @endif
                            @if(! empty($lead->archived_at))
                                <x-badge tone="neutral">Archived</x-badge>
                            @endif
                        </div>
                        <p class="ld-hero-meta">
                            @if($lead->phone)
                                <a class="ld-hero-inline-link" href="tel:{{ preg_replace('/\s+/', '', (string) $lead->phone) }}">{{ $lead->phone }}</a>
                            @else
                                <span>No phone</span>
                            @endif
                            @if($lead->email)
                                <span aria-hidden="true">·</span>
                                <a class="ld-hero-inline-link" href="mailto:{{ $lead->email }}">{{ $lead->email }}</a>
                            @endif
                            <span aria-hidden="true">·</span>
                            <span>{{ $intake['service'] ?? 'Interior enquiry' }}</span>
                            <span aria-hidden="true">·</span>
                            <span class="ld-source-badge ld-src-{{ str_replace('_', '-', $source->value) }}">{{ $source->label() }}</span>
                            <span aria-hidden="true">·</span>
                            <span>Submitted {{ \App\Support\DisplayTime::format($lead->created_at, 'd M Y, g:i a', true) }}</span>
                        </p>
                        @if($detailAltPhones !== [] || $detailAltEmails !== [] || ($otherNames ?? []) !== [])
                            <div class="lead-detail-contact ld-detail-alternates">
                                @if(($otherNames ?? []) !== [])
                                    <span class="ld-alt-pill" data-other-names title="Someone else enquired with the same phone or email">Also enquired: {{ implode(', ', $otherNames) }}</span>
                                @endif
                                @if($detailAltPhones !== [])
                                    <span class="ld-alt-pill">Alt phone: {{ implode(', ', $detailAltPhones) }}</span>
                                @endif
                                @if($detailAltEmails !== [])
                                    <span class="ld-alt-pill">Alt email: {{ implode(', ', $detailAltEmails) }}</span>
                                @endif
                            </div>
                        @endif
                    </div>
                </div>
            </div>

            <div class="ld-hero-metrics">
                <div class="ld-hero-metric">
                    <span class="ld-hero-metric-label">Owner <x-info-tip text="Co-worker responsible for following up and closing this lead. Only the Owner, a Manager or a Sales co-worker can hold a lead." /></span>
                    @php
                        $canPickOwner = ($canReassignLead ?? false) && $ownerChoices->isNotEmpty();
                        $isQueuedHero = ! empty($distributionMeta['queued']);
                        $ownerOutsideChoices = $assignedMember !== null && ! $ownerChoices->contains('public_id', $assignedMember->public_id);
                    @endphp
                    @if(! $canPickOwner)
                        <div class="ld-owner-readonly">
                            <span>{{ $isQueuedHero ? 'Waiting (FIFS)' : ($assignedMember?->name ?? 'Unassigned') }}</span>
                            @if($isQueuedHero)
                                <span class="ld-owner-tag is-queued">FIFS Queue</span>
                            @elseif(! empty($distributionMeta['rule_name']))
                                <span class="ld-owner-tag" title="Routed by {{ $distributionMeta['rule_name'] }}">Auto</span>
                            @endif
                        </div>
                    @else
                        <form method="post" action="{{ route('workspace.leads.assign', $lead->public_id) }}" class="ld-hero-owner-form">
                            @csrf
                            @method('PATCH')
                            <select name="assignee" aria-label="Lead owner" class="ld-hero-owner-select" data-auto-submit-select>
                                <option value="">Unassigned</option>
                                @if($ownerOutsideChoices)
                                    <option value="{{ $assignedMember->public_id }}" selected disabled>{{ $assignedMember->name }} (cannot hold leads)</option>
                                @endif
                                @foreach($ownerChoices as $member)
                                    <option value="{{ $member->public_id }}" @selected(($assignedMember?->public_id ?? '') === $member->public_id)>{{ $member->name }}{{ ($currentMemberPublicId ?? null) === $member->public_id ? ' (Me)' : '' }}</option>
                                @endforeach
                            </select>
                        </form>
                    @endif
                </div>
                <div class="ld-hero-metric">
                    <span class="ld-hero-metric-label">Next follow-up <x-info-tip text="Upcoming scheduled call or callback reminder. Appears in Today’s Work when due." /></span>
                    <button type="button" class="ld-hero-metric-btn {{ $followUp ? 'is-active' : '' }}" data-dialog-open="schedule-follow-up">
                        <strong>{{ $followUp ? \App\Support\DisplayTime::format($followUp, 'd M Y, g:i a', true) : 'Not planned' }}</strong>
                        <small>{{ $followUp ? 'Click to reschedule' : 'Click to schedule' }}</small>
                    </button>
                </div>
                <div class="ld-hero-metric">
                    <span class="ld-hero-metric-label">Last call <x-info-tip text="Most recent logged call disposition and total call attempts recorded for this lead." /></span>
                    <button type="button" class="ld-hero-metric-btn {{ $heroCallCount > 0 ? 'is-active' : '' }}" data-dialog-open="call-outcome" @if($lead->phone) data-dial-phone="{{ $lead->phone }}" @endif>
                        <strong>{{ $heroLastCall ? $heroLastCall->detail_label : 'Not called yet' }}</strong>
                        <small>{{ $heroCallCount }} {{ $heroCallCount === 1 ? 'call' : 'calls' }}{{ $heroLastCall ? ' · '.$heroLastCall->at_ist : '' }}</small>
                    </button>
                </div>
                <div class="ld-hero-metric">
                    <span class="ld-hero-metric-label">Deal value <x-info-tip text="Estimated client budget from intake, or automatically filled from the accepted quotation total upon conversion." /></span>
                    <div class="ld-hero-metric-val">
                        <strong>{{ $heroBudget ?: 'Not set' }}</strong>
                        <small>Added {{ $heroAddedAgo }}</small>
                    </div>
                </div>
            </div>

            <div class="ld-hero-pipeline">
                <div class="ld-hero-stage-head">
                    <span class="ld-hero-metric-label">Stage <x-info-tip text="Quick-switch the lead’s pipeline stage. Moving to a mapped stage automatically reports conversions to Meta/Google Ads." /></span>
                    <small class="muted">Click to switch status</small>
                </div>
                <div class="ld-stage-bar" role="group" aria-label="Pipeline stage selector">
                    @foreach($statuses as $option)
                        @php
                            $stageForbidden = ($status->stage !== 'new' && $option->stage === 'new')
                                || ($status->stage === 'closed' && $option->stage === 'qualified');
                        @endphp
                        <form method="post" action="{{ route('workspace.leads.quick-status', $lead->public_id) }}" class="ld-stage-pill-form" data-submit-once>
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="status" value="{{ $option->public_id }}">
                            <button type="submit" class="ld-stage-pill {{ $status->public_id === $option->public_id ? 'is-current' : '' }}" @disabled($stageForbidden) @if($stageForbidden) title="Select an active status before moving to this stage" @endif>{{ $option->name }}</button>
                        </form>
                    @endforeach
                </div>
            </div>

            <x-lead-journey :journey="$journey" :status-name="$status->name" />
        </section>

        @if(($returningClient ?? null) !== null)
            @include('workspace.leads.returning-client')
        @elseif(($detachedClient ?? null) !== null)
            <section class="card returning-client" role="note" aria-label="Client link removed" data-detached-client>
                <div class="returning-client-head">
                    <span class="returning-client-title muted">This lead was taken off the client {{ $detachedClient->name }}.</span>
                    <form method="post" action="{{ route('workspace.leads.client.link', [$leadRef, 'relink']) }}" data-submit-once>
                        @csrf
                        <button type="submit" class="button"><x-icon name="undo" />Link again</button>
                    </form>
                </div>
            </section>
        @endif
        <nav class="card lead-detail-tabs" aria-label="Lead detail sections" data-page-tabs>
            @foreach($sections as $key => [$label, $icon, $count])
                <a href="{{ $leadTabUrl($leadRef, $key) }}"
                    @if($tab === $key) aria-current="page" @endif>
                    <x-icon :name="$icon" />{{ $label }}
                    @if($count !== null)<span aria-hidden="true">{{ $count }}</span>@endif
                </a>
            @endforeach
        </nav>

        @if($tab === 'overview')
        <section class="lead-detail-section" aria-label="Overview">
            <div class="lead-detail-columns">
                <div class="lead-detail-column">
                    <section class="card lead-detail-card ld-pro-card">
                        <div class="lead-detail-card-heading">
                            <div class="ld-card-title-wrap">
                                <h2><x-icon name="user" />Lead &amp; property profile <x-info-tip text="Core contact, property specifications, and budget collected from forms or discovery calls." /></h2>
                                <p class="ld-card-sub">Captured enquiry profile, site details, and client requirements.</p>
                            </div>
                            <x-button type="button" data-dialog-open="lead-profile"><x-icon name="edit" />Edit profile</x-button>
                        </div>
                        @php
                            $profileFields = [
                                'Service required' => $intake['service'] ?? null,
                                'Property type' => $intake['property_type'] ?? null,
                                'Property area' => ! empty($intake['property_area']) ? $intake['property_area'].' sq.ft' : null,
                                'Estimated budget' => ! empty($intake['budget']) && is_numeric($intake['budget']) ? '₹'.\App\Support\DisplayTime::formatInr((float) $intake['budget']) : ($intake['budget'] ?? null),
                                'City' => $intake['city'] ?? null,
                                'Company' => $intake['company'] ?? null,
                                'WhatsApp' => $intake['whatsapp'] ?? $lead->phone,
                                'Contact consent' => ($intake['contact_permission'] ?? '') === 'recorded' ? 'Recorded' : null,
                            ];
                            $filledProfile = array_filter($profileFields, fn ($v) => $v !== null && $v !== '');
                            $missingProfileKeys = array_keys(array_filter($profileFields, fn ($v) => $v === null || $v === ''));
                            $reqLines = FormAnswer::lines($lead->requirements);
                        @endphp
                        @if($filledProfile !== [])
                            <dl class="lead-attribution-fields ld-kv-grid">
                                @foreach($filledProfile as $pLabel => $pVal)
                                    <div class="ld-kv-tile"><dt>{{ $pLabel }}</dt><dd>{{ $pVal }}</dd></div>
                                @endforeach
                            </dl>
                        @else
                            <div class="ld-empty-box">No property details captured yet. Click <strong>Edit profile</strong> to add city, property type, area, and budget.</div>
                        @endif
                        @if($missingProfileKeys !== [])
                            <div class="ld-missing-strip">
                                <span>Not captured yet: {{ implode(', ', $missingProfileKeys) }}</span>
                                <button type="button" class="ld-inline-action" data-dialog-open="lead-profile">+ Add details</button>
                            </div>
                        @endif
                        @if(! empty($intake['property_address']))
                            <div class="ld-subblock ld-card-pane">
                                <small class="ld-subblock-title">Property / site address <x-info-tip text="Used automatically when scheduling site visits and generating project records." /></small>
                                <p class="ld-subblock-copy">{{ $intake['property_address'] }}</p>
                            </div>
                        @endif
                        @if($reqLines !== [])
                            <div class="ld-subblock ld-card-pane">
                                <small class="ld-subblock-title">Project requirements <x-info-tip text="Latest enquiry message appears on top. Repeat submissions are separated below for full context." /></small>
                                <div class="ld-req-list">
                                    @foreach($reqLines as $rLine)
                                        @if($rLine['question'] !== null)
                                            <div class="ld-req-item">
                                                <span class="ld-req-key">{{ $rLine['question'] }}</span>
                                                <span class="ld-req-val">{{ $rLine['answer'] }}</span>
                                            </div>
                                        @else
                                            <p class="ld-req-note">{{ $rLine['answer'] }}</p>
                                        @endif
                                    @endforeach
                                </div>
                            </div>
                        @endif
                        @if(! empty($intake['internal_notes']))
                            <div class="ld-subblock ld-card-pane">
                                <small class="ld-subblock-title">Internal notes <x-info-tip text="Private notes visible only to your internal studio team—never shown to the client." /></small>
                                <p class="ld-subblock-copy ld-internal-note-box">{{ $intake['internal_notes'] }}</p>
                            </div>
                        @endif
                    </section>
                    <section class="card lead-detail-card ld-pro-card sv-lead-card">
                        @php
                            $leadVisitsList = $leadSiteVisits ?? collect();
                            $leadRefSlug = $lead->url_reference ?? $lead->public_id;
                            $defaultLeadLoc = trim((string) ($intake['property_address'] ?? $intake['city'] ?? ''));
                            $defaultLeadVisitIst = \Carbon\CarbonImmutable::now('Asia/Kolkata')->addDay()->setTime(11, 0)->format('Y-m-d\TH:i');
                        @endphp
                        <div class="sv-lead-card-head">
                            <div>
                                <h2>
                                    <x-icon name="location" />Site visits
                                    @if($leadVisitsList->isNotEmpty())
                                        <span class="ld-count-chip {{ $leadVisitsList->count() > 1 ? 'is-repeat' : '' }}">{{ $leadVisitsList->count() }}</span>
                                    @elseif($visitStatus === 'No visit required')
                                        <x-badge tone="neutral">Not required</x-badge>
                                    @endif
                                    <x-info-tip text="Site visit schedule and assigned visitor." />
                                </h2>
                                <p class="muted">
                                    {{ $visitStatus === 'No visit required' ? 'Site visit not required for this lead.' : ($visitStatus ?? 'No visit scheduled yet.') }}
                                    @if($journey->next_site_visit)
                                        · Next {{ \Carbon\CarbonImmutable::parse($journey->next_site_visit, 'UTC')->setTimezone('Asia/Kolkata')->format('d M Y, g:i a') }} IST
                                    @endif
                                </p>
                            </div>
                            <div class="row">
                                <button type="button" class="button button-primary" data-dialog-open="schedule-site-visit"><x-icon name="add" />Schedule site visit</button>
                                @if($visitStatus === null)
                                    <form method="post" action="{{ route('workspace.leads.visits.skip', $lead->public_id) }}" data-submit-once>
                                        @csrf
                                        <x-button>No visit required</x-button>
                                    </form>
                                @endif
                            </div>
                        </div>

                        @if($leadVisitsList->isNotEmpty())
                            <div class="sv-lead-list">
                                @foreach($leadVisitsList as $svIndex => $sv)
                                    @php
                                        $svIst = \Carbon\CarbonImmutable::parse($sv->starts_at, 'UTC')->setTimezone('Asia/Kolkata');
                                        $svRescheds = (int) ($sv->reschedule_count ?? 0);
                                        $svPrevIst = ! empty($sv->previous_starts_at)
                                            ? \Carbon\CarbonImmutable::parse((string) $sv->previous_starts_at, 'UTC')->setTimezone('Asia/Kolkata')
                                            : null;
                                        $svIsOverdue = $svIst->addMinutes(\App\Domain\Crm\SiteVisitWorkflow::OVERDUE_GRACE_MINUTES)->isPast();
                                        $svTone = match (true) {
                                            $sv->state === 'complete' => 'green',
                                            $sv->state === 'cancelled' => 'red',
                                            $svIsOverdue => 'red',
                                            default => 'amber',
                                        };
                                        $svLabel = match (true) {
                                            ! empty($sv->visit_status_name) => $sv->visit_status_name,
                                            $sv->state === 'complete' => 'Completed',
                                            $sv->state === 'cancelled' => 'Cancelled',
                                            $svIsOverdue => 'Overdue',
                                            default => 'Scheduled',
                                        };
                                    @endphp
                                    <article class="sv-lead-item">
                                        <div class="sv-lead-item-top">
                                            <div class="ld-identity-line">
                                                <strong>{{ $sv->title ?: 'Site visit #'.($svIndex + 1) }}</strong>
                                                <span class="ld-stage-select-wrap ld-tone-{{ $svTone }} sv-mini-status">
                                                    <span class="ld-stage-dot" aria-hidden="true"></span>
                                                    <span>{{ $svLabel }}</span>
                                                </span>
                                                @if($svRescheds > 0)
                                                    <span class="sv-resched-badge" title="{{ $svPrevIst ? 'Previously '.$svPrevIst->format('d M Y, g:i a').' IST' : 'Rescheduled' }}"><x-icon name="refresh" class="icon-inline" /> Rescheduled {{ $svRescheds }}×</span>
                                                @endif
                                                @if(! empty($sv->lead_owner_name ?? $sv->on_behalf_name))
                                                    <span class="sv-behalf-badge">Lead owner: {{ $sv->lead_owner_name ?? $sv->on_behalf_name }}</span>
                                                @endif
                                            </div>
                                            <small class="sv-lead-item-meta">
                                                <strong>{{ $svIst->format('D, d M Y · g:i a') }} IST</strong>
                                                @if(! empty($sv->assignee)) · {{ $sv->assignee }} @endif
                                                @if(! empty($sv->location)) · {{ $sv->location }} @endif
                                            </small>
                                            @if(! empty($sv->notes))
                                                <p class="ld-remark-snippet">{{ Str::limit($sv->notes, 100) }}</p>
                                            @endif
                                        </div>
                                        <div class="sv-lead-item-actions">
                                            @if($canAccessSiteVisits)
                                                <a class="button ld-view-btn" href="{{ route('workspace.site-visits.show', [$leadRefSlug, $sv->public_id]) }}">View visit</a>
                                            @elseif(empty($sv->assignee))
                                                <span class="sv-gps-badge sv-gps-badge--pending">Pending Site Visitor assignment</span>
                                            @endif
                                        </div>
                                    </article>
                                @endforeach
                            </div>
                        @endif
                    </section>
                    @include('workspace.leads.boq-request-card')
                    @include('workspace.leads.quotations-card')
                    <section class="card lead-detail-card ld-pro-card">
                        <div class="lead-detail-card-heading">
                            <div class="ld-card-title-wrap">
                                <h2><x-icon name="link" />Lead source &amp; attribution <x-info-tip text="Tracks where this lead originated (Meta, Google, Website, WordPress, Widget), paid vs organic traffic, UTMs, and click IDs." /></h2>
                                <p class="ld-card-sub">Channel, traffic type, campaign tracking, and original form submissions.</p>
                            </div>
                            <x-button type="button" data-dialog-open="lead-profile">Edit details</x-button>
                        </div>
                        <div class="lead-source-summary ld-identity-line">
                            <strong>{{ $isMetaDetail ? 'Meta' : ($isGoogleDetail ? 'Google' : $source->label()) }}</strong>
                            @if($isMetaDetail && $metaSubLabel)
                                <span class="ld-source-badge ld-plat-meta">{{ $metaSubLabel }}</span>
                            @elseif($isGoogleDetail && $googleSubLabel)
                                <span class="ld-source-badge ld-plat-google">{{ $googleSubLabel }}</span>
                            @elseif($platformCode !== '')
                                <span class="ld-source-badge ld-plat-{{ strtolower($platformCode) }}">{{ $platformCode === 'WIDGET' ? 'POPUP WIDGET' : $platformCode }}</span>
                            @endif
                            @if($rawTraffic === 'paid')
                                <span class="ld-source-badge ld-traffic-paid">Paid Ad</span>
                            @elseif($rawTraffic === 'organic' && ($isMetaDetail || $isGoogleDetail))
                                <span class="ld-source-badge ld-traffic-organic">Organic / Direct</span>
                            @endif
                            @if($detailSubCount > 1)
                                <span class="ld-count-chip is-repeat">Came in {{ $detailSubCount }} times</span>
                            @endif
                        </div>
                        <dl class="lead-attribution-fields ld-kv-grid">
                            @foreach($attribution as $label => $value)
                                <div class="ld-kv-tile"><dt>{{ $label }}</dt><dd>{{ $value ?: 'Not captured' }}</dd></div>
                            @endforeach
                            <div @class(['ld-kv-tile', 'ld-attr-span2' => ! empty($effectivePageUrl)])>
                                <dt>Submitted on page</dt>
                                <dd>
                                    @if(! empty($effectivePageUrl) && preg_match('#\Ahttps?://#i', (string) $effectivePageUrl) === 1)
                                        <a class="loc-ext-link" href="{{ $effectivePageUrl }}" target="_blank" rel="noopener noreferrer" data-no-soft-nav>{{ $effectivePageUrl }} <x-icon name="external" class="icon-inline" /></a>
                                    @else
                                        {{ $effectivePageUrl ?: 'Not captured' }}
                                    @endif
                                </dd>
                            </div>
                            @if(! empty($effectiveLandingUrl) && $effectiveLandingUrl !== $effectivePageUrl)
                                <div class="ld-kv-tile ld-attr-span2">
                                    <dt>First-touch landing page</dt>
                                    <dd>
                                        @if(preg_match('#\Ahttps?://#i', (string) $effectiveLandingUrl) === 1)
                                            <a class="loc-ext-link" href="{{ $effectiveLandingUrl }}" target="_blank" rel="noopener noreferrer" data-no-soft-nav>{{ $effectiveLandingUrl }} <x-icon name="external" class="icon-inline" /></a>
                                        @else
                                            {{ $effectiveLandingUrl }}
                                        @endif
                                    </dd>
                                </div>
                            @endif
                            @if(! empty($effectiveReferrer))
                                <div class="ld-kv-tile ld-attr-span2">
                                    <dt>Referrer</dt>
                                    <dd>
                                        @if(preg_match('#\Ahttps?://#i', (string) $effectiveReferrer) === 1)
                                            <a class="loc-ext-link" href="{{ $effectiveReferrer }}" target="_blank" rel="noopener noreferrer" data-no-soft-nav>{{ $effectiveReferrer }} <x-icon name="external" class="icon-inline" /></a>
                                        @else
                                            {{ $effectiveReferrer }}
                                        @endif
                                    </dd>
                                </div>
                            @endif
                        </dl>

                        @if($clickIds !== [])
                            <details class="v61-prev-calls">
                                <summary class="v61-prev-calls-summary">
                                    <span>Ad click &amp; lead IDs ({{ count($clickIds) }})</span>
                                </summary>
                                <dl class="lead-attribution-fields v61-prev-calls-list">
                                    @foreach($clickIds as $cLabel => $cValue)
                                        <div><dt>{{ $cLabel }}</dt><dd><code>{{ $cValue }}</code></dd></div>
                                    @endforeach
                                </dl>
                            </details>
                        @endif

                        @if($customUrlParams !== [])
                            <details class="v61-prev-calls">
                                <summary class="v61-prev-calls-summary">
                                    <span>Custom URL parameters ({{ count($customUrlParams) }})</span>
                                </summary>
                                <dl class="lead-attribution-fields v61-prev-calls-list">
                                    @foreach($customUrlParams as $cpKey => $cpVal)
                                        <div><dt>{{ $cpKey }}</dt><dd><code>{{ $cpVal }}</code></dd></div>
                                    @endforeach
                                </dl>
                            </details>
                        @endif

                        @if($responses->isNotEmpty() || ($inboundReceipts ?? collect())->isNotEmpty())
                            <div class="ld-subblock">
                                <small class="ld-subblock-title">Form &amp; integration submissions ({{ $responses->total() + ($inboundReceipts ?? collect())->count() }})</small>
                                @foreach($responses as $wResp)
                                    @php
                                        $wAns = json_decode((string) $wResp->answers, true) ?: [];
                                        $wFields = json_decode((string) $wResp->fields, true) ?: [];
                                    @endphp
                                    <details class="v61-prev-calls" @if($loop->first) open @endif>
                                        <summary class="v61-prev-calls-summary">
                                            <span>Widget: {{ $wResp->title }} · {{ \App\Support\DisplayTime::format($wResp->created_at, 'd M Y, g:i a', true) }}</span>
                                        </summary>
                                        <dl class="lead-attribution-fields v61-prev-calls-list">
                                            @foreach($wFields as $wf)
                                                @if(isset($wAns[$wf['key']]))
                                                    <div @class(['ld-attr-span2' => mb_strlen((string) $wAns[$wf['key']]) > 60])><dt>{{ $wf['label'] }}</dt><dd>{{ FormAnswer::readable($wAns[$wf['key']], $wf['label']) }}</dd></div>
                                                @endif
                                            @endforeach
                                        </dl>
                                    </details>
                                @endforeach
                                @foreach(($inboundReceipts ?? collect()) as $rcpt)
                                    @php
                                        $rFields = json_decode((string) ($rcpt->payload_snapshot ?? '{}'), true) ?: [];
                                        $rAttr = json_decode((string) ($rcpt->attribution ?? '{}'), true) ?: [];
                                    @endphp
                                    <details class="v61-prev-calls" @if($loop->first && $responses->isEmpty()) open @endif>
                                        <summary class="v61-prev-calls-summary">
                                            <span class="ld-rcpt-summary-title">
                                                <span class="ld-source-badge ld-plat-{{ strtolower((string) $rcpt->provider) }}">{{ strtoupper((string) $rcpt->provider) }}</span>
                                                <span>{{ \App\Support\DisplayTime::format($rcpt->received_at, 'd M Y, g:i a', true) }}</span>
                                            </span>
                                            <span class="ld-rcpt-count">{{ count($rFields) }} fields</span>
                                        </summary>
                                        <dl class="lead-attribution-fields v61-prev-calls-list">
                                            @if(! empty($rcpt->page_url))
                                                <div class="ld-attr-span2">
                                                    <dt>Page URL</dt>
                                                    <dd>
                                                        @if(preg_match('#\Ahttps?://#i', (string) $rcpt->page_url) === 1)
                                                            <a class="loc-ext-link" href="{{ $rcpt->page_url }}" target="_blank" rel="noopener noreferrer" data-no-soft-nav>{{ $rcpt->page_url }} <x-icon name="external" class="icon-inline" /></a>
                                                        @else
                                                            {{ $rcpt->page_url }}
                                                        @endif
                                                    </dd>
                                                </div>
                                            @endif
                                            @if(! empty($rAttr['utm_source']) || ! empty($rAttr['utm_campaign']))
                                                <div>
                                                    <dt>UTM</dt>
                                                    <dd>{{ implode(' / ', array_filter([$rAttr['utm_source'] ?? null, $rAttr['utm_medium'] ?? null, $rAttr['utm_campaign'] ?? null])) }}</dd>
                                                </div>
                                            @endif
                                            @foreach($rFields as $rfKey => $rfVal)
                                                @if(! in_array(strtolower((string) $rfKey), ['_wpnonce', 'action'], true) && trim((string) $rfVal) !== '')
                                                    <div @class(['ld-attr-span2' => mb_strlen((string) $rfVal) > 60])><dt>{{ FormAnswer::question((string) $rfKey) }}</dt><dd>{{ FormAnswer::readable($rfVal, (string) $rfKey) }}</dd></div>
                                                @endif
                                            @endforeach
                                        </dl>
                                    </details>
                                @endforeach
                            </div>
                        @endif
                    </section>
                    @if(! empty($adConversions))
                        <section class="card lead-detail-card ld-pro-card ld-adconv-card">
                            <div class="lead-detail-card-heading">
                                <div class="ld-card-title-wrap">
                                    <h2><x-icon name="activity" />Ad conversions <x-info-tip text="Server-side conversion events sent to Meta CAPI or Google Ads when this lead reaches a mapped pipeline stage." /></h2>
                                    <p class="ld-card-sub">Helps ad platforms optimize delivery toward qualified and converted studio clients.</p>
                                </div>
                                <a class="button" href="{{ route('workspace.leads.show', $lead->url_reference ?? $lead->public_id) }}" aria-label="Refresh conversion status"><x-icon name="refresh" />Refresh</a>
                            </div>
                            <div class="ld-adconv-stack">
                                @foreach($adConversions as $ac)
                                    <div class="ld-adconv-box">
                                        <div class="ld-adconv-box-head">
                                            <strong>{{ $ac['label'] }}</strong>
                                            @can(App\Domain\Identity\Permission::ManageCompany->value)
                                                <a class="ld-adconv-link" href="{{ route('workspace.integrations.provider', ['provider' => $ac['provider']]) }}">{{ $ac['connected'] ? 'Manage' : 'Set up' }}</a>
                                            @endcan
                                        </div>
                                        @if($ac['latest_delivery'] && $ac['latest_delivery']->status === 'sent')
                                            <p class="ld-adconv-status is-sent">Current stage <strong>{{ $ac['status_name'] }}</strong> sent as <code>{{ $ac['mapped_event'] }}</code>@if($ac['latest_delivery']->sent_at) · {{ \App\Support\DisplayTime::format($ac['latest_delivery']->sent_at, 'd M Y, g:i A') }}@endif</p>
                                        @elseif($ac['latest_delivery'] && $ac['latest_delivery']->status === 'waiting')
                                            <p class="ld-adconv-status is-waiting">Current stage <strong>{{ $ac['status_name'] }}</strong> queued as <code>{{ $ac['mapped_event'] }}</code></p>
                                        @elseif($ac['latest_delivery'] && $ac['latest_delivery']->status === 'rejected')
                                            <p class="ld-adconv-status is-rejected">Current stage <strong>{{ $ac['status_name'] }}</strong> rejected: {{ $ac['latest_delivery']->diagnostics }}</p>
                                        @elseif($ac['latest_delivery'] && $ac['latest_delivery']->status === 'skipped')
                                            <p class="ld-adconv-status">Current stage <strong>{{ $ac['status_name'] }}</strong> skipped: {{ $ac['latest_delivery']->diagnostics }}</p>
                                        @else
                                            <p class="ld-adconv-status">Current stage <strong>{{ $ac['status_name'] }}</strong> is not reported</p>
                                            @if($ac['reasons'] !== [])
                                                <ul class="ld-adconv-reasons">
                                                    @foreach($ac['reasons'] as $reason)
                                                        <li>{{ $reason }}</li>
                                                    @endforeach
                                                </ul>
                                            @endif
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                            <div class="ld-adconv-history">
                                <div class="ld-adconv-history-label">History</div>
                                @if(($adConversionHistory ?? collect())->isEmpty())
                                    <p class="muted">Nothing reported for this lead yet.</p>
                                @else
                                    <ul class="ld-adconv-history-list">
                                        @foreach($adConversionHistory as $hRow)
                                            <li>
                                                <div>
                                                    <strong>{{ $hRow->provider === 'meta_capi' ? 'Meta' : 'Google' }}</strong> · {{ $hRow->stage_name }} → <code>{{ $hRow->destination_action }}</code>
                                                    <small class="muted ld-adconv-time">{{ \App\Support\DisplayTime::format($hRow->sent_at ?? $hRow->occurred_at, 'd M Y, g:i A') }}</small>
                                                </div>
                                                <span class="intg-pill-badge is-{{ $hRow->status }}">{{ ucfirst($hRow->status) }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>
                        </section>
                    @endif
                </div>
                <div class="lead-detail-column ld-rail">
                    <section class="card lead-detail-card ld-pro-card ld-followup-card" id="lead-follow-ups">
                        <div class="lead-detail-card-heading">
                            <div class="ld-card-title-wrap">
                                <h2><x-icon name="clock" />Follow-up <x-info-tip text="Schedule the next callback or check-in. Overdue follow-ups are highlighted in Today’s Work." /></h2>
                                <p class="ld-card-sub">Next planned touchpoint with this prospect.</p>
                            </div>
                            @if($tasks->isNotEmpty())<a class="button" href="#lead-task-history">History</a>@endif
                        </div>
                        <div class="ld-followup-box {{ $followUp ? 'is-set' : '' }}">
                            <span class="ld-followup-dot" aria-hidden="true"></span>
                            <div>
                                <p class="ld-followup-status {{ $followUp ? 'is-set' : '' }}">{{ $followUp ? \App\Support\DisplayTime::format($followUp, 'D, d M Y · g:i a', true) : 'No follow-up scheduled yet' }}</p>
                                <small class="muted">{{ $followUp ? 'Reminder will surface automatically in Today’s Work.' : 'Set a follow-up so this enquiry never goes cold.' }}</small>
                            </div>
                        </div>
                        @can(\App\Domain\Identity\Permission::EditLeads->value)
                            @include('workspace.leads.follow-up-form')
                        @endcan
                    </section>
                    <section class="card lead-detail-card ld-pro-card ld-pipeline-card">
                        <div class="lead-detail-card-heading">
                            <div class="ld-card-title-wrap">
                                <h2><x-icon name="layers" />Status &amp; assignment <x-info-tip text="Update the lead’s pipeline stage, review ownership/Auto Distribution routing, or set a quick callback reminder." /></h2>
                                <p class="ld-card-sub">Manage pipeline stage, co-worker ownership, and callback timing separately.</p>
                            </div>
                        </div>
                        <form method="post" action="{{ route('workspace.leads.update', $lead->public_id) }}" class="ld-segmented-form" data-submit-once>
                            @csrf @method('PATCH')
                            <input type="hidden" name="revision" value="{{ $lead->revision }}">

                            <div class="ld-form-pane">
                                <div class="ld-form-pane-head">
                                    <span class="ld-form-pane-title">1 · Pipeline status <x-info-tip text="Current funnel stage. Mapped stages automatically trigger Meta/Google conversion events." /></span>
                                    <x-badge>{{ $status->name }}</x-badge>
                                </div>
                                <x-lead-select id="lead-status" name="status" label="Stage / status" required :error="$errors->first('status')">
                                    @foreach($statuses as $option)
                                        <option value="{{ $option->public_id }}" @selected(old('status', $status->public_id) === $option->public_id)>{{ $option->name }}</option>
                                    @endforeach
                                </x-lead-select>
                                <p class="ld-pane-note">The stage moves forward on its own after a connected call, a booked or finished site visit, and a sent quotation. You can still change it here or in the bar at the top.</p>
                            </div>

                            <div class="ld-form-pane">
                                <div class="ld-form-pane-head">
                                    <span class="ld-form-pane-title">2 · Ownership &amp; assignment <x-info-tip text="Only the Owner, a Manager or a Sales co-worker can hold a lead. Owner/Admin and Managers can change the owner at any time, also when Auto Distribution gave the lead." /></span>
                                    @if($isQueuedHero)
                                        <span class="ld-owner-tag is-queued">FIFS Queue</span>
                                    @elseif(! empty($distributionMeta['rule_name']))
                                        <span class="ld-owner-tag">Auto-routed</span>
                                    @else
                                        <span class="ld-owner-tag is-manual">Manual</span>
                                    @endif
                                </div>
                                @if(! $canPickOwner)
                                    <div class="field">
                                        <span>Assigned co-worker</span>
                                        <input type="text" value="{{ $assignedMember?->name ?? ($isQueuedHero ? 'Waiting in FIFS queue' : 'Unassigned') }}" disabled>
                                    </div>
                                @else
                                    <x-lead-select id="lead-assignee" name="assignee" label="Assigned co-worker" :error="$errors->first('assignee')">
                                        <option value="">Unassigned</option>
                                        @if($ownerOutsideChoices)
                                            <option value="{{ $assignedMember->public_id }}" selected disabled>{{ $assignedMember->name }} (cannot hold leads)</option>
                                        @endif
                                        @foreach($ownerChoices as $member)
                                            <option value="{{ $member->public_id }}" @selected(old('assignee', $assignedMember?->public_id ?? '') === $member->public_id)>{{ $member->name }}{{ ($currentMemberPublicId ?? null) === $member->public_id ? ' (Me)' : '' }}</option>
                                        @endforeach
                                    </x-lead-select>
                                @endif
                                @if(! empty($distributionMeta['completed_at']) || ! empty($distributionMeta['rule_name']))
                                    <div class="ld-completion-banner">
                                        <div class="ld-completion-meta">
                                            @if(! empty($distributionMeta['rule_name']))
                                                <span class="dist-method-pill">{{ $distributionMeta['rule_name'] }} ({{ $distributionMeta['method_label'] }})</span>
                                            @endif
                                            @if(! empty($distributionMeta['completed_at']))
                                                <span><strong>Completed in {{ $distributionMeta['handling_label'] }}</strong></span>
                                                @if(! empty($distributionMeta['sla_delayed']))
                                                    <span class="dist-sla-pill is-delayed">Delayed +{{ $distributionMeta['sla_over_label'] }}</span>
                                                @elseif(! empty($distributionMeta['sla_minutes']))
                                                    <span class="dist-sla-pill is-ontime">On time</span>
                                                @endif
                                                @if(! empty($distributionMeta['delay_reason_label']))
                                                    <span class="dist-meta-pill">{{ $distributionMeta['delay_reason_label'] }}</span>
                                                @endif
                                                @if(! empty($distributionMeta['closing_notes']))
                                                    <span class="muted">· {{ $distributionMeta['closing_notes'] }}</span>
                                                @endif
                                            @endif
                                        </div>
                                        <button type="button" class="button" data-dialog-open="complete-lead-drawer">
                                            {{ ! empty($distributionMeta['completed_at']) ? 'Update closing note' : 'Mark complete' }}
                                        </button>
                                    </div>
                                @endif
                            </div>

                            <div class="ld-form-pane">
                                <div class="ld-form-pane-head">
                                    <span class="ld-form-pane-title">3 · Callback reminder <x-info-tip text="Optional quick callback time in your studio time zone. Leave blank if using the Follow-up scheduler above." /></span>
                                </div>
                                <x-input name="callback_at" type="datetime-local" label="Callback date & time" :value="$lead->callback_at === null ? '' : \App\Support\DisplayTime::format($lead->callback_at, 'Y-m-d\TH:i')" />
                            </div>

                            <div class="ld-form-pane-foot">
                                <x-button primary>Save status &amp; assignment</x-button>
                            </div>
                        </form>
                    </section>
                    <section class="card lead-detail-card ld-pro-card ld-timeline-card">
                        <div class="lead-detail-card-heading">
                            <div class="ld-card-title-wrap">
                                <h2><x-icon name="history" />Activity timeline <x-info-tip text="Chronological audit log of every submission, assignment, call, status update, site visit, and conversion." /></h2>
                                <p class="ld-card-sub">Complete history of actions taken on this lead (times shown in IST).</p>
                            </div>
                        </div>
                        <ol class="lead-activity ld-pro-timeline" tabindex="0" aria-label="Activity of this lead">
                            @foreach($history as $entry)
                                @php
                                    $event = json_decode($entry->details ?? '{}', true);
                                @endphp
                                <li class="ld-pro-timeline-item">
                                    <div class="lead-activity-event">
                                        <strong>{{ match ($entry->kind) {
                                            'lead.created' => 'Received', 'lead.resubmitted' => 'Repeat enquiry received', 'lead.returning_client' => 'Returning existing client', 'lead.client_unlinked' => 'Taken off a client (not the same person)',
                                            'widget.submitted' => 'Popup widget form submitted', 'integration.received' => 'External integration lead received',
                                            'lead.pipeline' => ($event['automatic'] ?? false) ? 'Lead status updated automatically' : 'Lead status updated', 'lead.profile' => 'Contact and requirements updated',
                                            'lead.archived' => 'Lead archived', 'lead.restored' => 'Lead restored from archive',
                                            'lead.assigned' => 'Co-worker assigned', 'lead.auto_assigned' => 'Auto-assigned via Distribution', 'lead.distribution_queued' => 'Queued in FIFS distribution', 'lead.completed' => 'Lead work completed', 'visit.folder_created' => 'Site folder created', 'visit.folder_renamed' => 'Site folder renamed', 'visit.folder_deleted' => 'Site folder deleted', 'visit.file_added' => 'Site visit file uploaded', 'visit.file_removed' => 'Site visit file removed',
                                            'lead.conversation' => 'Conversation recorded', 'lead.call' => 'Call outcome recorded', 'lead.boq_call' => 'BOQ team call', 'lead.visit_call' => 'Site visit call', 'lead.no_visit' => 'No visit required',
                                            'lead.boq_requested' => 'BOQ turned on', 'lead.boq_cancelled' => 'BOQ turned off', 'lead.old_work_deleted' => 'Old BOQ, quotations or project deleted', 'lead.boq_transfer' => 'BOQ Builder list updated',
                                            'task.scheduled' => 'Task scheduled', 'task.complete' => 'Task completed', 'task.cancelled' => 'Task cancelled', 'task.handed_over' => 'Tasks moved to the new lead owner',
                                            'task.rescheduled' => 'Task rescheduled', 'questionnaire.shared' => 'Questionnaire link generated',
                                            'questionnaire.received' => 'Questionnaire answered', 'questionnaire.revoked' => 'Questionnaire link revoked',
                                            default => 'Activity recorded',
                                        } }}@if(! empty($event['title'])) · {{ $event['title'] }}@elseif(isset($event['status'])) · {{ $event['status'] }}@endif @if(! empty($event['form_name'])) · {{ $event['form_name'] }}@endif @if(! empty($event['site_domain'])) · {{ $event['site_domain'] }}@endif</strong>
                                        <time>{{ \App\Support\DisplayTime::format($entry->created_at, 'd M Y, g:i a', true) }}</time>
                                    </div>
                                    @if(! empty($event['page_url']))
                                        <p><small class="muted">Page:
                                            @if(preg_match('#\Ahttps?://#i', (string) $event['page_url']) === 1)
                                                <a class="loc-ext-link" href="{{ $event['page_url'] }}" target="_blank" rel="noopener noreferrer" data-no-soft-nav>{{ $event['page_url'] }} <x-icon name="external" class="icon-inline" /></a>
                                            @else
                                                {{ $event['page_url'] }}
                                            @endif
                                        </small></p>
                                    @endif
                                    @php
                                        $offeredContact = array_intersect_key(
                                            array_filter(is_array($event['contact_offered'] ?? null) ? $event['contact_offered'] : [], 'is_string'),
                                            \App\Domain\Crm\LeadDirectory::OFFERED_CONTACT_LABELS,
                                        );
                                        $offeredDetails = [];
                                        foreach ($offeredContact as $field => $value) {
                                            $offeredDetails[\App\Domain\Crm\LeadDirectory::OFFERED_CONTACT_LABELS[$field]] = $value;
                                        }
                                        $offeredDetails += \App\Domain\Crm\LeadIntake::offeredLabels(is_array($event['intake_offered'] ?? null) ? $event['intake_offered'] : []);
                                    @endphp
                                    @if($offeredDetails !== [])
                                        <p><small class="muted">New details given on the form (not applied to this lead):
                                            @foreach($offeredDetails as $label => $value){{ $label }} {{ $value }}@if(! $loop->last), @endif @endforeach
                                        </small></p>
                                    @endif
                                    @if($entry->body)<p>{{ $entry->body }}</p>@endif
                                </li>
                            @endforeach
                        </ol>
                        {{ $history->links() }}
                    </section>
                </div>
            </div>
            @if($tasks->isNotEmpty())
                <section class="card lead-detail-card ld-pro-card lead-task-history" id="lead-task-history">
                    <div class="lead-detail-card-heading">
                        <div class="ld-card-title-wrap">
                            <h2><x-icon name="calendar" />Follow-ups &amp; site visits log <x-info-tip text="Complete schedule of all open, completed, and cancelled follow-ups and site visits for this lead." /></h2>
                            <p class="ld-card-sub">Track every scheduled callback and on-site measurement appointment.</p>
                        </div>
                    </div>
                    @include('workspace.leads.task-table', ['rows' => $tasks, 'empty' => 'No follow-ups or site visits scheduled.', 'enableVisitDrawer' => true, 'leadRefSlug' => $lead->url_reference ?? $lead->public_id])
                </section>
            @endif
        </section>
        @endif

        @if($tab === 'conversation' || request()->has('notes_page'))
        <section class="lead-detail-section" aria-label="Conversations" @if($tab !== 'conversation') hidden @endif>
            <div class="lead-detail-columns is-even">
                <section class="card lead-detail-card ld-pro-card" id="lead-remarks">
                    <div class="lead-detail-card-heading">
                        <div class="ld-card-title-wrap">
                            <h2><x-icon name="message" />Remarks &amp; conversation history <x-info-tip text="Log WhatsApp, email, meeting, or internal team notes so everyone stays aligned on client discussions." /></h2>
                            <p class="ld-card-sub">Internal notes and channel remarks recorded for this enquiry.</p>
                        </div>
                        <span class="ld-count-chip">{{ $remarks->count() }} {{ Str::plural('remark', $remarks->count()) }}</span>
                    </div>
                    <div class="ld-entry-stack">
                        @forelse($remarks as $note)
                            @php
                                $remark = json_decode($note->details ?? '{}', true);
                                $remarkChannel = \App\Domain\Crm\LeadJourney::remarkChannel($remark['channel'] ?? null);
                            @endphp
                            <article class="lead-detail-entry ld-pro-entry">
                                <div class="ld-pro-entry-head">
                                    <span class="ld-channel-pill">{{ $remarkChannel }}</span>
                                    <time>{{ \App\Support\DisplayTime::format($note->created_at, 'd M Y, g:i a', true) }}</time>
                                </div>
                                <p>{{ $note->body }}</p>
                            </article>
                        @empty
                            <div class="ld-empty-box">No remarks recorded yet. Add your first conversation summary or internal note below.</div>
                        @endforelse
                    </div>
                    <div class="ld-card-pane">
                        <div class="ld-form-pane-head">
                            <span class="ld-form-pane-title">Add new remark <x-info-tip text="All remarks are timestamped and added to the Activity timeline automatically." /></span>
                        </div>
                        <form action="{{ route('workspace.leads.conversations.store', $lead->public_id) }}" method="post" class="stack" data-submit-once>
                            @csrf
                            <input type="hidden" name="request_key" value="{{ (string) Str::uuid() }}">
                            <x-lead-select id="conversation-channel" name="channel" label="Channel" required :error="$errors->first('channel')">
                                @foreach(\App\Domain\Crm\LeadJourney::REMARK_CHANNELS as $channel => $channelLabel)
                                    <option value="{{ $channel }}" @selected(old('channel') === $channel)>{{ $channelLabel }}</option>
                                @endforeach
                            </x-lead-select>
                            <div class="field">
                                <label for="conversation-notes">Remark</label>
                                <textarea id="conversation-notes" name="notes" rows="3" maxlength="4000" required placeholder="Conversation outcome, client preference, or next action…">{{ old('channel') ? old('notes') : '' }}</textarea>
                            </div>
                            <div class="row"><x-button primary><x-icon name="add" />Add remark</x-button></div>
                        </form>
                    </div>
                </section>
                <section class="card lead-detail-card ld-pro-card" id="lead-call-history">
                    <div class="lead-detail-card-heading">
                        <div class="ld-card-title-wrap">
                            <h2><x-icon name="phone" />Call history <x-info-tip text="Every logged call attempt, connection result, disposition, and structured feedback form response." /></h2>
                            <p class="ld-card-sub">{{ $heroCallCount }} {{ Str::plural('call', $heroCallCount) }} logged across this lead.</p>
                        </div>
                        <x-button type="button" data-dialog-open="call-outcome"><x-icon name="phone" />Log call</x-button>
                    </div>
                    <div class="ld-entry-stack">
                        @forelse($calls as $note)
                            @php
                                $call = json_decode($note->details ?? '{}', true);
                            @endphp
                            <article class="lead-detail-entry ld-pro-entry">
                                <div class="ld-pro-entry-head">
                                    <div class="row">
                                        <strong>{{ $call['disposition'] ?? ucfirst(str_replace('_', ' ', $call['outcome'] ?? 'Call recorded')) }}</strong>
                                        <x-badge tone="info">Manual</x-badge>
                                        @if(! empty($call['connection']))
                                            <x-badge :tone="$call['connection'] === 'Connected' ? 'success' : 'neutral'">{{ $call['connection'] === 'Connected' ? 'Picked' : 'Not Picked' }}</x-badge>
                                        @endif
                                    </div>
                                    <time>{{ \App\Support\DisplayTime::format($note->created_at, 'd M Y, g:i a', true) }}</time>
                                </div>
                                @if($note->body)<p>{{ $note->body }}</p>@endif
                                @if(! empty($call['internal_feedback']['answers']))
                                    <div class="ld-feedback-box">
                                        <small class="ld-subblock-title">{{ $call['internal_feedback']['title'] ?? 'Internal feedback' }}</small>
                                        <dl class="lead-attribution-fields ld-kv-grid">
                                            @foreach($call['internal_feedback']['answers'] as $fbItem)
                                                <div class="ld-kv-tile"><dt>{{ $fbItem['label'] ?? '' }}</dt><dd>{{ ($fbItem['value'] ?? '') !== '' ? $fbItem['value'] : '—' }}</dd></div>
                                            @endforeach
                                        </dl>
                                    </div>
                                @endif
                            </article>
                        @empty
                            <div class="ld-empty-box">{{ $journey->called_at ? 'No call outcomes on this page.' : 'No recorded call outcomes yet. Click Log call after speaking with the client.' }}</div>
                        @endforelse
                    </div>
                </section>
            </div>
            <section class="card lead-detail-card ld-pro-card lead-synced-calls" id="lead-synced-calls" aria-label="Synced device calls">
                <div class="lead-detail-card-heading">
                    <div class="ld-card-title-wrap">
                        <h2><x-icon name="phone" />Synced device calls <x-info-tip text="Calls automatically synced from connected Android devices. Stored separately from manual call outcomes." /></h2>
                        <p class="ld-card-sub">Automatically synced from Android devices (separate from manual call outcomes, times shown in IST).</p>
                    </div>
                    <span class="ld-count-chip">{{ ($syncedCalls ?? collect())->count() }} {{ Str::plural('call', ($syncedCalls ?? collect())->count()) }}</span>
                </div>
                <div class="ld-entry-stack">
                    @forelse($syncedCalls ?? [] as $syncedCall)
                        <article class="lead-detail-entry ld-pro-entry">
                            <div class="ld-pro-entry-head">
                                <div class="row">
                                    <strong>{{ ucfirst($syncedCall->direction) }}</strong>
                                    <x-badge tone="warning">Synced</x-badge>
                                    <x-badge :tone="in_array($syncedCall->direction, ['incoming', 'outgoing'], true) ? 'success' : 'neutral'">{{ \App\Domain\Crm\CallLogSync::formatDuration((int) $syncedCall->duration_sec) }}</x-badge>
                                </div>
                                <time>{{ \App\Support\DisplayTime::format($syncedCall->started_at, 'd M Y, g:i a', true) }}</time>
                            </div>
                            @php
                                $sSimLabel = $syncedCall->sim_slot === null ? null : match ((int) $syncedCall->sim_slot) { 0 => 'SIM 1', 1 => 'SIM 2', default => null };
                            @endphp
                            <p><small class="muted">{{ $syncedCall->phone_raw }}@if($syncedCall->user_name) · {{ $syncedCall->user_name }}@endif @if($sSimLabel !== null) · {{ $sSimLabel }}@endif</small></p>
                        </article>
                    @empty
                        <div class="ld-empty-box">No synced device calls recorded for this lead yet.</div>
                    @endforelse
                </div>
            </section>
            @if($notes->total() > 0)
                {{ $notes->links() }}
            @endif
            @php
                // Unified chronological timeline for mobile (<768px) — zero stored data changes.
                $unifiedItems = collect();
                foreach ($calls as $cNote) {
                    $cData = json_decode($cNote->details ?? '{}', true) ?: [];
                    $unifiedItems->push([
                        'kind' => 'calls',
                        'badge' => 'Manual',
                        'badge_tone' => 'info',
                        'title' => (string) ($cData['disposition'] ?? ucfirst(str_replace('_', ' ', (string) ($cData['outcome'] ?? 'Call recorded')))),
                        'meta' => trim(($cData['connection'] ?? '') !== '' ? (($cData['connection'] === 'Connected') ? 'Picked' : 'Not picked') : ''),
                        'body' => (string) ($cNote->body ?? ''),
                        'at' => (string) $cNote->created_at,
                    ]);
                }
                foreach ($syncedCalls ?? [] as $sCall) {
                    $uSimLabel = $sCall->sim_slot === null ? null : match ((int) $sCall->sim_slot) { 0 => 'SIM 1', 1 => 'SIM 2', default => null };
                    $unifiedItems->push([
                        'kind' => 'calls',
                        'badge' => 'Synced',
                        'badge_tone' => 'warning',
                        'title' => ucfirst((string) $sCall->direction).' · '.\App\Domain\Crm\CallLogSync::formatDuration((int) $sCall->duration_sec),
                        'meta' => trim($sCall->phone_raw.($sCall->user_name ? ' · '.$sCall->user_name : '').($uSimLabel !== null ? ' · '.$uSimLabel : '')),
                        'body' => '',
                        'at' => (string) $sCall->started_at,
                    ]);
                }
                foreach ($remarks as $rNote) {
                    $rData = json_decode($rNote->details ?? '{}', true) ?: [];
                    $unifiedItems->push([
                        'kind' => 'notes',
                        'badge' => 'Note',
                        'badge_tone' => 'neutral',
                        'title' => \App\Domain\Crm\LeadJourney::remarkChannel($rData['channel'] ?? null),
                        'meta' => '',
                        'body' => (string) ($rNote->body ?? ''),
                        'at' => (string) $rNote->created_at,
                    ]);
                }
                $unifiedItems = $unifiedItems->sortByDesc('at')->values();
            @endphp
            <section class="mobile-unified-timeline mobile-only-block" data-unified-timeline aria-label="Activity timeline">
                <div class="m-timeline-chips" role="group" aria-label="Filter timeline">
                    <button type="button" class="m-chip is-active" data-timeline-filter="all" aria-pressed="true">All ({{ $unifiedItems->count() }})</button>
                    <button type="button" class="m-chip" data-timeline-filter="calls" aria-pressed="false">Calls ({{ $unifiedItems->where('kind', 'calls')->count() }})</button>
                    <button type="button" class="m-chip" data-timeline-filter="notes" aria-pressed="false">Notes ({{ $unifiedItems->where('kind', 'notes')->count() }})</button>
                </div>
                <div class="m-timeline-list">
                    @forelse($unifiedItems as $uItem)
                        <article class="m-timeline-item" data-timeline-kind="{{ $uItem['kind'] }}">
                            <div class="m-timeline-head">
                                <strong>{{ $uItem['title'] }}</strong>
                                <x-badge :tone="$uItem['badge_tone']">{{ $uItem['badge'] }}</x-badge>
                            </div>
                            <div class="m-timeline-meta">
                                <time>{{ \App\Support\DisplayTime::format($uItem['at'], 'd M, g:i a', true) }}</time>
                                @if($uItem['meta'] !== '')<span> · {{ $uItem['meta'] }}</span>@endif
                            </div>
                            @if($uItem['body'] !== '')<p class="m-timeline-body">{{ $uItem['body'] }}</p>@endif
                        </article>
                    @empty
                        <div class="ld-empty-box">No calls or notes recorded yet.</div>
                    @endforelse
                </div>
            </section>
        </section>
        @endif

        {{-- Phone-only sticky 4-column thumb action bar (replaces bottom nav on Lead Detail) --}}
        <nav class="mobile-lead-action-bar" aria-label="Quick lead actions">
            @if($lead->phone)
                <button type="button" class="button m-action-btn is-call-cta" data-dialog-open="call-outcome" data-dial-phone="{{ $lead->phone }}"><x-icon name="phone" /><span>Call</span></button>
            @else
                <button type="button" class="button m-action-btn is-call-cta" data-dialog-open="call-outcome"><x-icon name="phone" /><span>Call</span></button>
            @endif
            @if($waHref)
                <a class="button m-action-btn is-wa-cta" href="{{ $waHref }}" target="_blank" rel="noopener noreferrer"><x-icon name="whatsapp" /><span>WhatsApp</span></a>
            @else
                <button type="button" class="button m-action-btn" disabled><x-icon name="whatsapp" /><span>WhatsApp</span></button>
            @endif
            <button type="button" class="button m-action-btn" data-dialog-open="schedule-follow-up"><x-icon name="clock" /><span>Follow-up</span></button>
            <a class="button m-action-btn" href="{{ $leadTabUrl($lead->url_reference ?? $lead->public_id, 'conversation') }}#lead-remarks"><x-icon name="edit" /><span>Note</span></a>
        </nav>

        @if($tab === 'whatsapp')
        <section class="lead-detail-section" aria-label="WhatsApp chat">
            @include('workspace.leads.whatsapp-tab', $whatsapp)
        </section>
        @endif

        @if($tab === 'requirements')
        <section class="lead-detail-section" aria-label="Requirements">
            @include('workspace.leads.requirements-tab')
        </section>
        @endif

        @if($tab === 'site_visit')
            @include('workspace.leads.site-visit-tab')
        @endif

        @if($tab === 'commercial')
        <section class="lead-detail-section lead-commercial" aria-label="BOQ and quotation">
            @include('workspace.leads.commercial')
        </section>
        @endif

        @if(in_array($tab, ['client', 'project'], true) && ($convertedClient ?? null) && ($convertedProject ?? null))
            @include('workspace.leads.client-project-tabs')
        @endif
    </div>
    <x-drawer id="lead-profile" title="Edit lead & property profile" :description="$lead->name" class="lead-form-drawer"
        :initial-open="old('lead_form') === 'profile' && $errors->any()">
        <form id="lead-profile-form" action="{{ route('workspace.leads.profile', $lead->public_id) }}" method="post" class="stack" data-submit-once>
            @csrf @method('PATCH')
            <input type="hidden" name="lead_form" value="profile">
            <input type="hidden" name="revision" value="{{ $lead->revision }}">
            <x-ai-autofill
                context="lead_profile"
                placeholder="e.g. Update city Noida Sec 150, 4BHK villa 3100 sqft, budget 26 lakh, WhatsApp 9519253748…"
            />
            <div class="form-grid">
                <x-input name="name" label="Full name *" :value="$lead->name" required maxlength="120" />
                <x-input name="phone" label="Mobile number" type="tel" :value="$lead->phone ?? ''" maxlength="24" />
                <x-input id="edit-intake-whatsapp" name="intake[whatsapp]" error-key="intake.whatsapp" :value="old('intake.whatsapp', $intake['whatsapp'] ?? '')" label="WhatsApp number" type="tel" maxlength="24" />
                <x-input name="email" label="Email address" type="email" :value="$lead->email ?? ''" maxlength="254" />
                <x-lead-select id="edit-lead-source" name="source" label="Lead source">
                    @foreach(LeadSource::cases() as $srcOption)
                        <option value="{{ $srcOption->value }}" @selected(old('source', $lead->source) === $srcOption->value)>{{ $srcOption->label() }}</option>
                    @endforeach
                </x-lead-select>
            </div>
            @include('workspace.leads.intake-fields', ['prefix' => 'edit-intake', 'intake' => $intake, 'excludedFields' => ['whatsapp']])
            <x-location-map-picker
                id="edit-intake-property-address"
                name="intake[property_address]"
                label="Property / site address"
                :value="old('intake.property_address', $intake['property_address'] ?? '')"
                :required="false"
            />
            <div class="field">
                <label for="profile-requirements">Project requirements</label>
                <textarea id="profile-requirements" name="requirements" rows="3" maxlength="8000" placeholder="Rooms, finishes, timeline & client preferences…">{{ old('requirements', $lead->requirements) }}</textarea>
            </div>
            @include('workspace.leads.intake-notes', ['prefix' => 'edit-intake', 'intake' => $intake, 'excludeAddress' => true])
            <details class="v61-prev-calls">
                <summary class="v61-prev-calls-summary">
                    <span>Campaign &amp; ad attribution IDs (optional)</span>
                </summary>
                <div class="form-grid v61-prev-calls-list">
                    <x-input name="form_id" label="Form ID" :value="old('form_id', $lead->form_id ?? '')" maxlength="80" />
                    <x-input name="campaign_id" label="Campaign ID" :value="old('campaign_id', $lead->campaign_id ?? '')" maxlength="80" />
                    <x-input name="ad_set_id" label="Ad set ID" :value="old('ad_set_id', $lead->ad_set_id ?? '')" maxlength="80" />
                    <x-input name="ad_group_id" label="Ad group ID" :value="old('ad_group_id', $lead->ad_group_id ?? '')" maxlength="80" />
                    <x-input name="ad_id" label="Ad / creative ID" :value="old('ad_id', $lead->ad_id ?? '')" maxlength="80" />
                </div>
            </details>
        </form>
        <x-slot:footer><x-button type="button" data-dialog-close>Cancel</x-button><x-button form="lead-profile-form" primary>Save profile</x-button></x-slot:footer>
    </x-drawer>
    <x-drawer id="call-outcome" title="Log call" description="Record call status, next follow-up, and remark." class="call-outcome-drawer lead-form-drawer" :initial-open="old('form') === 'call-outcome' && $errors->any()">
        @include('workspace.leads.call-drawer-form', [
            'lead' => $lead,
            'templates' => $templates,
            'fromPage' => $tab === 'conversation' ? 'conversations' : 'detail',
            'formId' => 'call-outcome-form',
            'previousCallAttempts' => $journey->call_attempts ?? [],
            'nextAttemptNumber' => ((int) ($journey->call_attempts_count ?? 0)) + 1,
            'isClosedLead' => ($status->stage ?? null) === 'closed',
        ])
    </x-drawer>
    @include('workspace.leads.schedule', ['kind' => 'follow_up', 'drawer' => 'schedule-follow-up', 'title' => 'Schedule follow-up'])
    @include('workspace.leads.schedule', [
        'kind' => 'site_visit',
        'drawer' => 'schedule-site-visit',
        'title' => 'Schedule site visit',
        'initialOpen' => $openVisit ?? false,
        'defaultLocation' => trim((string) ($intake['property_address'] ?? $intake['city'] ?? '')),
        'defaultStartsAt' => \Carbon\CarbonImmutable::now('Asia/Kolkata')->addDay()->setTime(11, 0)->format('Y-m-d\TH:i'),
    ])
    @include('workspace.leads.schedule', ['kind' => 'follow_up', 'drawer' => 'schedule-quotation', 'title' => 'Schedule quotation', 'defaultNotes' => 'Quotation follow-up'])



    <x-drawer id="complete-lead-drawer" title="Complete / Close lead" description="Record total handling time, delay reason, and lead closing experience. In FIFS mode, completing releases your slot for the next queued lead." class="lead-form-drawer">
        <form method="post" action="{{ route('workspace.leads.complete', $lead->public_id) }}" id="complete-lead-form" class="stack" data-submit-once>
            @csrf
            <div class="ld-completion-meta">
                <span>Assigned: <strong>{{ \App\Support\DisplayTime::format($distributionMeta['assigned_at'] ?? $lead->created_at) }}</strong></span>
                @if(! empty($distributionMeta['completed_at']))
                    <span>· Completed: <strong>{{ \App\Support\DisplayTime::format($distributionMeta['completed_at']) }}</strong> ({{ $distributionMeta['handling_label'] }})</span>
                @endif
            </div>
            @php
                $closedStatuses = $statuses->where('stage', 'closed');
            @endphp
            @if($closedStatuses->isNotEmpty())
                <label class="field">
                    <span>Update status on completion (optional)</span>
                    <select name="close_status">
                        <option value="">Keep current status ({{ $status->name }})</option>
                        @foreach($closedStatuses as $cStat)
                            <option value="{{ $cStat->public_id }}" @selected($status->public_id === $cStat->public_id)>{{ $cStat->name }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <label class="field">
                <span>Closing / delay reason</span>
                <select name="delay_reason">
                    @foreach(($distributionMeta['delay_reasons'] ?? \App\Domain\Crm\LeadDistributor::DELAY_REASONS) as $rKey => $rLabel)
                        <option value="{{ $rKey }}" @selected(($distributionMeta['delay_reason'] ?? 'on_time') === $rKey)>{{ $rLabel }}</option>
                    @endforeach
                </select>
            </label>
            <label class="field">
                <span>Closing notes &amp; lead experience (why it took time / customer feedback)</span>
                <textarea name="closing_notes" rows="4" maxlength="4000" placeholder="Share closing summary, why closing took longer if delayed, and customer experience notes…">{{ $distributionMeta['closing_notes'] ?? '' }}</textarea>
            </label>
        </form>
        <x-slot:footer>
            <x-button type="button" data-dialog-close>Cancel</x-button>
            <x-button form="complete-lead-form" primary><x-icon name="check" />Save completion</x-button>
        </x-slot:footer>
    </x-drawer>


@endcomponent
