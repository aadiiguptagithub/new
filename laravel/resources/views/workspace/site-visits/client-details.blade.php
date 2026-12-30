@use('Carbon\CarbonImmutable')
@use('Illuminate\Support\Str')
@php
    $leadRef = $lead->url_reference ?? $lead->public_id;
    $editor = $task ? 'visit-'.$task->public_id : 'visit';
    $initials = Str::of($lead->name)->replace('[Demo]', '')->trim()->explode(' ')->filter()->take(2)->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))->implode('');
    ['label' => $statusLabel, 'tone' => $statusTone] = \App\Domain\Crm\SiteVisitBadges::progress($task);
    ['label' => $reviewLabel, 'tone' => $reviewTone] = \App\Domain\Crm\SiteVisitBadges::review($task);
    $slotLabel = $task ? CarbonImmutable::parse($task->starts_at, 'UTC')->setTimezone($visitTimezone)->format('d M Y, g:i a') : 'Not scheduled';
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Client details', 'hidePageHeading' => true, 'breadcrumbTitle' => 'Site Visit clients', 'description' => 'Site Visit client profile, appointments, files and reports.'])

    <div class="site-visit-client">
        <div class="sv-client-navigation">
            <a href="{{ route('workspace.site-visits.index') }}"><x-icon name="back" />Site Visits <span>/</span> {{ $lead->name }}</a>
            <nav aria-label="Lead navigation">
                @if($previousLead)<a class="button" rel="prev" href="{{ route('workspace.site-visits.client', $previousLead->url_reference ?? $previousLead->public_id) }}"><x-icon name="back" class="icon-inline" /> Previous lead</a>@else<span class="button" aria-disabled="true"><x-icon name="back" class="icon-inline" /> Previous lead</span>@endif
                <span>{{ $leadPosition }} / {{ $leadTotal }}</span>
                @if($nextLead)<a class="button" rel="next" href="{{ route('workspace.site-visits.client', $nextLead->url_reference ?? $nextLead->public_id) }}">Next lead<x-icon name="forward" class="icon-inline" /></a>@else<span class="button" aria-disabled="true">Next lead<x-icon name="forward" class="icon-inline" /></span>@endif
            </nav>
        </div>
        <section class="card sv-client-hero" aria-label="Client information">
            <div class="sv-client-hero-top">
                <div class="sv-client-identity">
                    <span class="sv-client-avatar" aria-hidden="true">{{ $initials ?: 'SV' }}</span>
                    <div class="sv-client-person">
                        <p class="sv-client-eyebrow">Site Visit client</p>
                        <div class="sv-client-name"><h2>{{ $lead->name }}</h2><span class="sv-client-ref">#{{ substr($lead->public_id, -6) }}</span></div>
                    </div>
                </div>
                <div class="sv-client-hero-actions">
                    <x-site-visit-controls :task="$task" :can-work="$canWorkVisit" :report-form-id="$task ? $editor.'-report-submit' : null" compact id-prefix="detail-" />
                    <div class="sv-client-quick-actions">
                        <span class="sv-client-status sv-client-status--{{ $reviewTone }}" aria-label="Review status: {{ $reviewLabel }}" title="Review status: {{ $reviewLabel }}"><span aria-hidden="true"></span>{{ $reviewLabel }}</span>
                        <span class="sv-client-status sv-client-status--{{ $statusTone }}"><span aria-hidden="true"></span>{{ $statusLabel }}</span>
                        @if($lead->phone)<x-team-call-link class="button sv-contact-action" :phone="$lead->phone" :log="$canLogCall ? route('workspace.team-calls.show', [$leadRef, 'from' => 'visits']) : null" aria-label="Call {{ $lead->name }} at {{ $lead->phone }}" title="Call {{ $lead->phone }}"><x-icon name="phone" /></x-team-call-link>@endif
                        @if($whatsapp)<a class="button sv-contact-action is-whatsapp" href="https://wa.me/{{ $whatsapp }}" target="_blank" rel="noopener noreferrer" aria-label="WhatsApp {{ $lead->name }}" title="WhatsApp +{{ $whatsapp }}"><x-icon name="whatsapp" /></a>@endif
                        @if($whatsapp && $canChat)<a class="button sv-contact-action is-crm-chat" href="{{ route('workspace.whatsapp.chats', ['lead' => $leadRef]) }}" aria-label="WhatsApp chat in CRM with {{ $lead->name }}" title="WhatsApp chat in CRM"><x-icon name="whatsapp" /></a>@endif
                        @if($lead->phone)<button type="button" class="button sv-contact-action" data-copy-text="{{ $lead->phone }}" data-copy-icon="1" aria-label="Copy phone number {{ $lead->phone }}" title="Copy phone number"><x-icon name="copy" /></button>@endif
                        @if($lead->email)<a class="button sv-contact-action" href="mailto:{{ $lead->email }}" aria-label="Email {{ $lead->name }} at {{ $lead->email }}" title="Email {{ $lead->email }}"><x-icon name="mail" /></a>@endif
                        {{-- A lead has one open visit at a time: the next one is booked after this one is closed. --}}
                        @if($canAssignVisit && app(\App\Domain\Crm\LeadWork::class)->visitBookingBlocker($lead) === null)<a class="button button-primary" href="{{ route('workspace.site-visits.index', ['lead' => $leadRef]) }}"><x-icon name="add" />Schedule new visit</a>@endif
                    </div>
                </div>
            </div>
            <dl class="sv-client-facts">
                <div><dt><x-icon name="location" />Site address</dt><dd>{{ $task?->location ?: 'Address not added' }}</dd></div>
                <div>
                    <dt><x-icon name="user" />Assigned visitor</dt>
                    <dd>
                        @if($task && $canAssignVisit && $task->state === 'open' && ! $task->visit_started_at && collect($assignees ?? [])->isNotEmpty())
                            <form method="post" action="{{ route('workspace.site-visits.update', [$task->lead_public_id, $task->public_id]) }}" class="sv-quick-assign-form sv-quick-assign-form--inline" data-submit-once>
                                @csrf
                                @method('PATCH')
                                <input type="hidden" name="quick_assign" value="1">
                                <input type="hidden" name="return_to" value="visit">
                                <select name="assignee" aria-label="Assign Site Visitor" required>
                                    <option value="">-- Select Site Visitor --</option>
                                    @foreach($assignees as $member)
                                        <option value="{{ $member->public_id }}" @selected(($task->assignee_public_id ?? '') === $member->public_id)>{{ $member->name }}</option>
                                    @endforeach
                                </select>
                                <button type="submit" class="button button-primary">{{ $task->assignee ? 'Reassign' : 'Assign' }}</button>
                            </form>
                        @else
                            {{ $task?->assignee ?: 'Not assigned' }}
                        @endif
                    </dd>
                </div>
                @if(! empty($task?->lead_owner_name ?? $task?->on_behalf_name))
                    <div><dt><x-icon name="user" />Lead owner (Sales)</dt><dd>{{ $task?->lead_owner_name ?? $task?->on_behalf_name }}</dd></div>
                @endif
                <div><dt><x-icon name="calendar" />Selected appointment</dt><dd>{{ $slotLabel }}@if($task)<small>IST</small>@endif</dd></div>
            </dl>
        </section>

        <div class="sv-client-layout">
            <aside class="card sv-client-history" aria-label="Client site visits">
                <div class="sv-client-history-heading"><div><p class="sv-client-eyebrow">Appointments</p><h2>Visit history</h2></div><span class="sv-client-count">{{ $leadVisits->total() }}</span></div>
                <div class="sv-client-visit-list" role="region" aria-label="Client appointments" tabindex="0">
                    @forelse($leadVisits as $visit)
                        @php
                            $date = CarbonImmutable::parse($visit->starts_at, 'UTC')->setTimezone($visitTimezone);
                            $isSelected = $task?->public_id === $visit->public_id;
                            ['label' => $visitState, 'tone' => $visitTone] = \App\Domain\Crm\SiteVisitBadges::history($visit);
                        @endphp
                        <a class="sv-client-visit sv-history-entry {{ $isSelected ? 'is-selected' : '' }}" data-visit-status="{{ $visitTone }}" href="{{ route('workspace.site-visits.show', [$leadRef, $visit->public_id]) }}" @if($isSelected) aria-current="page" @endif>
                            <time class="sv-history-date" datetime="{{ $date->toIso8601String() }}">{{ $date->format('d M Y, g:i a') }} IST</time>
                            <strong class="sv-history-purpose">{{ $visit->title ?: 'Site visit' }}</strong>
                            <span class="sv-history-status">{{ $visitState }}</span>
                        </a>
                    @empty
                        <p class="sv-client-no-visits">No site visits available yet.</p>
                    @endforelse
                </div>
                @if($leadVisits->hasPages())<div class="sv-client-pagination">{{ $leadVisits->links() }}</div>@endif
            </aside>

            <div class="sv-client-main">
                @if($task)
                    <section class="card sv-client-content" id="visit-details">
                        <header class="sv-client-content-heading"><div><p class="sv-client-eyebrow">Visit purpose</p><h2>{{ $task->title ?: 'Site visit details' }}</h2></div>
                            @if($canAssignVisit && $task->state === 'open' && ! $task->visit_started_at)<button class="button" type="button" data-dialog-open="{{ $editor }}"><x-icon name="calendar" />Schedule / Assign</button>@endif
                        </header>
                        <div class="sv-client-content-body">
                            <dl class="sv-client-details">
                                <div class="sv-client-detail-wide"><dt>Visit brief</dt><dd class="sv-client-brief">{{ $task->notes ?: 'No visit brief added.' }}</dd></div>
                            </dl>
                        </div>
                    </section>
                    <section class="card sv-client-content" id="visit-report">
                        <div class="sv-client-content-body">@include('workspace.leads.visit-workflow', ['showVisitReviewControls' => $canReviewVisit])</div>
                    </section>
                    @if($canRequestReassign ?? false)
                        <section class="card sv-client-content" id="visit-reassign"><div class="sv-client-content-body">@include('workspace.leads.visit-reassign-request', ['returnTarget' => 'visit', 'memberOptions' => $reassignOptions, 'showRequestState' => true])</div></section>
                    @endif
                    <section class="card sv-client-content" id="visit-gps" aria-label="GPS Location Proof">
                        <div class="sv-client-content-body">@include('workspace.leads.visit-gps-card')</div>
                    </section>
                    @php
                        $crmBadgeCount = ($crmContext['responses']->total() ?? 0) + ($crmContext['questionnaires']->total() ?? 0) + ($crmContext['remarks']->total() ?? 0);
                        $refusedVisitForm = \App\Support\VisitFormErrors::owner($errors);
                        $activePrepTab = match (true) {
                            $refusedVisitForm === 'measurements' => 'measurements',
                            $refusedVisitForm === 'questionnaires' => 'questionnaires',
                            request()->query('tab') === 'crm' || ($section ?? '') === 'crm' || request()->hasAny(['crm_responses', 'crm_questionnaires', 'crm_remarks', 'crm_responses_page', 'crm_questionnaires_page', 'crm_notes_page']) => 'crm',
                            request()->query('tab') === 'measurements' || ($section ?? '') === 'measurements' => 'measurements',
                            default => 'questionnaires',
                        };
                    @endphp
                    <section class="card sv-client-content sv-tabbed-card" data-sv-tabs aria-label="Measurements, questionnaires and CRM brief">
                        <header class="sv-tabs-header">
                            <div class="sv-nav-tabs" role="tablist" aria-label="Visit preparation sections">
                                <div class="sv-nav-tab-wrap">
                                    <button
                                        type="button"
                                        class="sv-nav-tab"
                                        role="tab"
                                        id="sv-tab-measurements"
                                        aria-controls="visit-measurements"
                                        aria-selected="{{ $activePrepTab === 'measurements' ? 'true' : 'false' }}"
                                        data-sv-tab="measurements"
                                    >
                                        <span>Measurements</span>
                                        <span class="sv-client-count">{{ count($visitMeasurements ?? []) }}</span>
                                    </button>
                                    <span class="sv-info-wrap">
                                        <button type="button" class="sv-info-button" aria-label="About room measurements" aria-describedby="sv-tab-measurements-help"><span aria-hidden="true">i</span></button>
                                        <span class="sv-info-tooltip" id="sv-tab-measurements-help" role="tooltip">Record room-wise measurements using BOQ formulas (L×W, L×H, 4 Walls, Running Length, Volume, Count) with live calculation, timestamps and photos.</span>
                                    </span>
                                </div>
                                <div class="sv-nav-tab-wrap">
                                    <button
                                        type="button"
                                        class="sv-nav-tab"
                                        role="tab"
                                        id="sv-tab-questionnaires"
                                        aria-controls="visit-questionnaires"
                                        aria-selected="{{ $activePrepTab === 'questionnaires' ? 'true' : 'false' }}"
                                        data-sv-tab="questionnaires"
                                    >
                                        <span>Visitor questionnaires</span>
                                        <span class="sv-client-count">{{ count($visitorQuestionnaires) }}</span>
                                    </button>
                                    <span class="sv-info-wrap">
                                        <button type="button" class="sv-info-button" aria-label="About Site Visit questionnaires" aria-describedby="sv-tab-questionnaires-help"><span aria-hidden="true">i</span></button>
                                        <span class="sv-info-tooltip" id="sv-tab-questionnaires-help" role="tooltip">Site Visit questionnaires: Pick a predefined BOQ template or create custom visit questions, then fill and save answers before Final Submit.</span>
                                    </span>
                                </div>
                                <div class="sv-nav-tab-wrap">
                                    <button
                                        type="button"
                                        class="sv-nav-tab"
                                        role="tab"
                                        id="sv-tab-crm"
                                        aria-controls="visit-crm"
                                        aria-selected="{{ $activePrepTab === 'crm' ? 'true' : 'false' }}"
                                        data-sv-tab="crm"
                                    >
                                        <span>CRM brief</span>
                                        <span class="sv-client-count">{{ $crmBadgeCount }}</span>
                                    </button>
                                    <span class="sv-info-wrap">
                                        <button type="button" class="sv-info-button" aria-label="About CRM brief" aria-describedby="sv-tab-crm-help"><span aria-hidden="true">i</span></button>
                                        <span class="sv-info-tooltip" id="sv-tab-crm-help" role="tooltip">CRM · Read-only: Client requirements, questionnaires and team remarks for visit preparation.</span>
                                    </span>
                                </div>
                            </div>
                        </header>
                        <div
                            class="sv-client-content-body sv-tab-panel"
                            id="visit-measurements"
                            role="tabpanel"
                            aria-labelledby="sv-tab-measurements"
                            data-sv-tabpanel="measurements"
                            @if($activePrepTab !== 'measurements') hidden @endif
                        >
                            @include('workspace.site-visits.visit-measurements')
                        </div>
                        <div
                            class="sv-client-content-body sv-tab-panel"
                            id="visit-questionnaires"
                            role="tabpanel"
                            aria-labelledby="sv-tab-questionnaires"
                            data-sv-tabpanel="questionnaires"
                            @if($activePrepTab !== 'questionnaires') hidden @endif
                        >
                            @include('workspace.site-visits.visitor-questionnaires')
                        </div>
                        <div
                            class="sv-client-content-body sv-tab-panel"
                            id="visit-crm"
                            role="tabpanel"
                            aria-labelledby="sv-tab-crm"
                            data-sv-tabpanel="crm"
                            @if($activePrepTab !== 'crm') hidden @endif
                        >
                            @include('workspace.site-visits.crm-brief')
                        </div>
                    </section>
                    @if($canAssignVisit && $task->state === 'open' && ! $task->visit_started_at)@include('workspace.leads.visit-editor', ['returnTo' => 'visit'])@endif
                @else
                    <x-empty-state title="No visit selected">Schedule a visit to start recording site details, files and reports.</x-empty-state>
                @endif
            </div>
            @if($task)
                <aside class="sv-client-support" aria-label="Visit supporting information">
                    <section class="card sv-client-content" id="visit-remarks">
                        <header class="sv-client-content-heading"><h2>Visit remarks</h2><span class="sv-info-wrap"><button type="button" class="sv-info-button" aria-label="About visit remarks" aria-describedby="visit-remarks-help"><span aria-hidden="true">i</span></button><span class="sv-info-tooltip" id="visit-remarks-help" role="tooltip">Site Visit remarks: Site observations and visit updates, with author and time.</span></span></header>
                        <div class="sv-client-content-body">@include('workspace.site-visits.visitor-remarks')</div>
                    </section>
                    <section class="card sv-client-content" id="visit-files"><div class="sv-client-content-body">@include('workspace.leads.visit-files', ['inlineDrive' => false])</div></section>
                    @if($editableVisitNotes)
                        <section class="card sv-client-content" id="visit-audio-remark" aria-label="Aura Voice Control for remarks and questionnaires">
                            <header class="sv-client-content-heading sv-audio-card-head">
                                <div class="sv-audio-card-title">
                                    <h2>Voice &amp; AI control</h2>
                                    <span class="sv-vq-aura-tag">Aura AI</span>
                                </div>
                                <span class="sv-info-wrap">
                                    <button type="button" class="sv-info-button" aria-label="About Aura voice control" aria-describedby="visit-audio-help"><span aria-hidden="true">i</span></button>
                                    <span class="sv-info-tooltip" id="visit-audio-help" role="tooltip">Strictly scoped to this visit only: Speak or upload audio to add remarks, pick a BOQ template, create custom questions, fill answers, or delete unwanted questions.</span>
                                </span>
                            </header>
                            <div class="sv-client-content-body">
                                <form method="post" action="{{ route('workspace.site-visits.notes.store', [$task->lead_public_id, $task->public_id, 'remark']) }}" class="sv-audio-remark-form" data-vq-audio-box data-aura-transcribe-url="{{ route('workspace.ai.transcribe') }}" data-aura-command-url="{{ route('workspace.site-visits.ai-command', [$task->lead_public_id, $task->public_id]) }}" data-submit-once>
                                    @csrf
                                    <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                    <div class="sv-audio-controls-grid">
                                        <button type="button" class="button sv-vq-audio-btn" data-vq-audio-record>
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 2a3 3 0 0 0-3 3v7a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3Z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2"/><line x1="12" x2="12" y1="19" y2="22"/></svg>
                                            <span data-vq-record-label>Record voice</span>
                                        </button>
                                        <label class="button sv-vq-audio-btn" title="Upload audio (MP3, WAV, M4A, OGG, WebM · max 10 MB)">
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16V3m-5 5 5-5 5 5M4 16v4h16v-4"/></svg>
                                            <span>Upload audio</span>
                                            <input type="file" accept="audio/*,.mp3,.wav,.m4a,.ogg,.webm,.aac" data-vq-audio-file hidden>
                                        </label>
                                    </div>
                                    <label class="sv-audio-auto-toggle">
                                        <input type="checkbox" data-vq-auto-execute>
                                        <span>Auto-execute remarks &amp; questionnaire actions from audio</span>
                                    </label>
                                    <textarea name="body" rows="3" maxlength="4000" required placeholder="e.g. 'Modular Kitchen template select karo, Area 180 aur Price 3.5 lakh bhar do, Appliance delete kar do, aur ek textarea Special Notes add karo' — or dictate a remark..." data-vq-remark-input></textarea>
                                    <p class="sv-vq-audio-status" data-vq-audio-status hidden></p>
                                    <div class="sv-audio-result-box" data-vq-command-result hidden></div>
                                    @include('workspace.site-visits.command-undo')
                                    <div class="sv-audio-form-footer">
                                        <button type="submit" class="button">Save plain remark</button>
                                        <x-button type="button" primary data-vq-run-command>Run Aura command</x-button>
                                    </div>
                                </form>
                            </div>
                        </section>
                    @endif
                </aside>
            @endif
        </div>
    </div>
    @include('workspace.leads.call-drawer')
@endcomponent
