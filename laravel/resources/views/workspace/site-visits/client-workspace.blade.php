@use('Carbon\CarbonImmutable')
@use('Illuminate\Support\Str')
@php
    $isModalView = (bool) ($isModal ?? false);
    $leadRef = $lead->url_reference ?? $lead->public_id;
    $editor = $task ? 'visit-'.$task->public_id : 'visit';
    $initials = Str::of($lead->name)->replace('[Demo]', '')->trim()->explode(' ')->filter()->take(2)->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))->implode('');
    $visitorInitials = $task && ! empty($task->assignee)
        ? Str::of($task->assignee)->trim()->explode(' ')->filter()->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->implode('')
        : 'UN';
    ['label' => $statusLabel, 'tone' => $statusTone] = \App\Domain\Crm\SiteVisitBadges::progress($task);
    $reviewLabel = match ($task?->visit_review_state) { 'pending' => 'Pending review', 'approved' => 'Approved', 'needs_follow_up' => 'Needs follow-up', default => 'Not submitted' };
    $reviewTone = match ($task?->visit_review_state) { 'pending' => 'scheduled', 'approved' => 'complete', 'needs_follow_up' => 'follow-up', default => 'neutral' };
    $slotLabel = $task ? CarbonImmutable::parse($task->starts_at, 'UTC')->setTimezone($visitTimezone)->format('d M Y, g:i a') : 'Not scheduled';
    $directVisitUrl = $task
        ? route('workspace.site-visits.show', [$leadRef, $task->public_id])
        : route('workspace.site-visits.client', $leadRef);
    $crmBadgeCount = $crmContext
        ? (($crmContext['responses']->total() ?? 0) + ($crmContext['questionnaires']->total() ?? 0) + ($crmContext['remarks']->total() ?? 0))
        : 0;
    $hasCrmPagination = request()->hasAny(['crm_responses_page', 'crm_questionnaires_page', 'crm_notes_page']);
    $hasTemplatePagination = request()->has('site_visit_templates_page');
    $refusedVisitForm = \App\Support\VisitFormErrors::owner($errors);
    $activeWorkspaceTab = match (true) {
        in_array($refusedVisitForm, ['measurements', 'questionnaires', 'remarks', 'files'], true) => $refusedVisitForm,
        $refusedVisitForm !== null => 'overview',
        $hasCrmPagination || ($section ?? '') === 'crm' => 'crm',
        ($section ?? '') === 'measurements' => 'measurements',
        $hasTemplatePagination || ($section ?? '') === 'questionnaires' => 'questionnaires',
        ($section ?? '') === 'remarks' => 'remarks',
        ($section ?? '') === 'files' || request()->filled('visit_folder') => 'files',
        default => 'overview',
    };
@endphp

<div class="sv-sm-workspace site-visit-client {{ $isModalView ? 'is-modal' : 'is-page' }}" data-sv-workspace-root data-sv-tabs data-sv-current-url="{{ $directVisitUrl }}">
    {{-- LEFT SIDEBAR: Client Profile, Contact, Facts & Visit History --}}
    <aside class="sv-sm-sidebar" aria-label="Site Visit client profile">
        <div class="sv-sm-profile-card">
            <div class="sv-sm-banner">
                <span class="sv-sm-avatar" aria-hidden="true">{{ $initials ?: 'SV' }}</span>
                <div class="sv-sm-banner-copy">
                    <h2 title="{{ $lead->name }}">{{ $lead->name }}</h2>
                    <div class="sv-sm-banner-badges">
                        <span class="sv-sm-status-pill">{{ $statusLabel }}</span>
                        <span class="sv-sm-ref-pill">#{{ substr($lead->public_id, -6) }}</span>
                    </div>
                </div>
            </div>

            <div class="sv-sm-owner-box">
                <div class="sv-sm-owner-row">
                    <span class="sv-sm-owner-avatar" aria-hidden="true">{{ $visitorInitials ?: 'UN' }}</span>
                    <div class="sv-sm-owner-meta">
                        <small>Assigned visitor</small>
                        <strong>{{ $task?->assignee ?: 'Not assigned' }}</strong>
                    </div>
                    @if($task && $canAssignVisit && $task->state === 'open' && ! $task->visit_started_at)
                        <button type="button" class="button sv-sm-reassign-btn" data-dialog-open="{{ $editor }}">Edit</button>
                    @endif
                </div>

                @if($task && $canAssignVisit && $task->state === 'open' && ! $task->visit_started_at)
                    @if(collect($assignees ?? [])->isNotEmpty())
                        <form method="post" action="{{ route('workspace.site-visits.update', [$task->lead_public_id, $task->public_id]) }}" class="sv-quick-assign-form" data-submit-once>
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
                        <p class="sv-quick-assign-empty">No active Site Visitor members found. Add one in Team &amp; Roles.</p>
                    @endif
                @endif

                <div class="sv-sm-cta-pair">
                    @if($lead->phone)
                        <x-team-call-link class="button button-primary sv-sm-call-btn" :phone="$lead->phone" :log="$canLogCall ? route('workspace.team-calls.show', [$lead->url_reference ?? $lead->public_id, 'from' => 'visits']) : null">
                            <x-icon name="phone" />Call
                        </x-team-call-link>
                    @else
                        <span class="button sv-sm-call-btn" aria-disabled="true"><x-icon name="phone" />No phone</span>
                    @endif
                    @if($whatsapp)
                        <a class="button sv-sm-wa-btn" href="https://wa.me/{{ $whatsapp }}" target="_blank" rel="noopener noreferrer">
                            <x-icon name="whatsapp" />WhatsApp
                        </a>
                    @elseif($lead->email)
                        <a class="button sv-sm-wa-btn" href="mailto:{{ $lead->email }}">
                            <x-icon name="mail" />Email
                        </a>
                    @else
                        <span class="button sv-sm-wa-btn" aria-disabled="true"><x-icon name="whatsapp" />WhatsApp</span>
                    @endif
                    @if($whatsapp && $canChat)
                        <a class="button sv-sm-chat-btn" href="{{ route('workspace.whatsapp.chats', ['lead' => $leadRef]) }}" title="WhatsApp chat in CRM"><x-icon name="whatsapp" />CRM chat</a>
                    @endif
                    @if($lead->phone)
                        <button type="button" class="button sv-sm-copy-btn" data-copy-text="{{ $lead->phone }}" title="Copy {{ $lead->phone }}"><x-icon name="copy" />Copy number</button>
                    @endif
                </div>
            </div>
        </div>

        <div class="sv-sm-facts-card">
            <dl class="sv-sm-facts-list">
                <div>
                    <dt>Appointment</dt>
                    <dd>{{ $slotLabel }}@if($task) <small>IST</small>@endif</dd>
                </div>
                <div>
                    <dt>Review status</dt>
                    <dd><span class="sv-client-status sv-client-status--{{ $reviewTone }}"><span></span>{{ $reviewLabel }}</span></dd>
                </div>
                @php $leadSalesOwner = $task?->lead_owner_name ?? $task?->on_behalf_name ?? null; @endphp
                @if(! empty($leadSalesOwner))
                    <div>
                        <dt>Lead owner (Sales)</dt>
                        <dd title="Contact {{ $leadSalesOwner }} if CRM details need correction">{{ $leadSalesOwner }}</dd>
                    </div>
                @endif
                <div>
                    <dt>Site address</dt>
                    <dd>{{ $task?->location ?: 'Address not added' }}</dd>
                </div>
                @if($lead->phone || $lead->email)
                    <div>
                        <dt>Contact details</dt>
                        <dd class="sv-sm-contact-lines">
                            @if($lead->phone)<span>{{ $lead->phone }}</span>@endif
                            @if($lead->email)<span>{{ $lead->email }}</span>@endif
                        </dd>
                    </div>
                @endif
            </dl>
        </div>

        <div class="sv-sm-history-card">
            <div class="sv-sm-history-head">
                <h3>Visit history</h3>
                <span class="sv-client-count">{{ $leadVisits->total() }}</span>
            </div>
            <div class="sv-sm-history-list">
                @forelse($leadVisits as $visit)
                    @php
                        $date = CarbonImmutable::parse($visit->starts_at, 'UTC')->setTimezone($visitTimezone);
                        $isSelected = $task?->public_id === $visit->public_id;
                        ['label' => $visitState, 'tone' => $visitTone] = \App\Domain\Crm\SiteVisitBadges::history($visit);
                    @endphp
                    <a
                        class="sv-client-visit sv-history-entry {{ $isSelected ? 'is-selected' : '' }}"
                        data-visit-status="{{ $visitTone }}"
                        href="{{ route('workspace.site-visits.show', [$leadRef, $visit->public_id]) }}"
                        data-sv-modal-nav
                        @if($isSelected) aria-current="page" @endif
                    >
                        <time class="sv-history-date" datetime="{{ $date->toIso8601String() }}">{{ $date->format('d M Y, g:i a') }} IST</time>
                        <strong class="sv-history-purpose">{{ $visit->title ?: 'Site visit' }}</strong>
                        <span class="sv-history-status">{{ $visitState }}</span>
                    </a>
                @empty
                    <p class="sv-client-no-visits">No site visits available yet.</p>
                @endforelse
            </div>
            <nav class="sv-sm-lead-pager" aria-label="Client navigation">
                @if($previousLead)
                    <a class="button" href="{{ route('workspace.site-visits.client', $previousLead->url_reference ?? $previousLead->public_id) }}" data-sv-modal-nav><x-icon name="back" class="icon-inline" /> Prev</a>
                @else
                    <span class="button" aria-disabled="true"><x-icon name="back" class="icon-inline" /> Prev</span>
                @endif
                <span>{{ $leadPosition }} / {{ $leadTotal }}</span>
                @if($nextLead)
                    <a class="button" href="{{ route('workspace.site-visits.client', $nextLead->url_reference ?? $nextLead->public_id) }}" data-sv-modal-nav>Next<x-icon name="forward" class="icon-inline" /></a>
                @else
                    <span class="button" aria-disabled="true">Next<x-icon name="forward" class="icon-inline" /></span>
                @endif
            </nav>
        </div>
    </aside>

    {{-- RIGHT WORKSPACE: Top Nav Tabs + Utility Toolbar + Scrollable Tab Panels --}}
    <div class="sv-sm-main">
        <header class="sv-sm-topbar">
            <div class="sv-nav-tabs sv-sm-tabs" role="tablist" aria-label="Site Visit workspace tabs">
                <div class="sv-nav-tab-wrap">
                    <button type="button" class="sv-nav-tab" role="tab" id="sv-tab-overview" aria-controls="sv-panel-overview" aria-selected="{{ $activeWorkspaceTab === 'overview' ? 'true' : 'false' }}" data-sv-tab="overview">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
                        <span>Overview</span>
                    </button>
                </div>

                @if($task)
                    <div class="sv-nav-tab-wrap">
                        <button type="button" class="sv-nav-tab" role="tab" id="sv-tab-measurements" aria-controls="visit-measurements" aria-selected="{{ $activeWorkspaceTab === 'measurements' ? 'true' : 'false' }}" data-sv-tab="measurements">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21.3 15.3a2.4 2.4 0 0 1 0 3.4l-2.6 2.6a2.4 2.4 0 0 1-3.4 0L2.7 8.7a2.4 2.4 0 0 1 0-3.4l2.6-2.6a2.4 2.4 0 0 1 3.4 0Z"/><path d="m14.5 12.5 2-2"/><path d="m11.5 9.5 2-2"/><path d="m8.5 6.5 2-2"/><path d="m17.5 15.5 2-2"/></svg>
                            <span>Measurements</span>
                            <span class="sv-client-count">{{ count($visitMeasurements ?? []) }}</span>
                        </button>
                    </div>

                    <div class="sv-nav-tab-wrap">
                        <button type="button" class="sv-nav-tab" role="tab" id="sv-tab-questionnaires" aria-controls="visit-questionnaires" aria-selected="{{ $activeWorkspaceTab === 'questionnaires' ? 'true' : 'false' }}" data-sv-tab="questionnaires">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                            <span>Questionnaires</span>
                            <span class="sv-client-count">{{ count($visitorQuestionnaires) }}</span>
                        </button>
                        <span class="sv-info-wrap">
                            <button type="button" class="sv-info-button" aria-label="About questionnaires"><span aria-hidden="true">i</span></button>
                            <span class="sv-info-tooltip" role="tooltip">Pick a BOQ template or create custom visit questions, edit/delete individual questions, and save answers.</span>
                        </span>
                    </div>

                    <div class="sv-nav-tab-wrap">
                        <button type="button" class="sv-nav-tab" role="tab" id="sv-tab-remarks" aria-controls="visit-remarks" aria-selected="{{ $activeWorkspaceTab === 'remarks' ? 'true' : 'false' }}" data-sv-tab="remarks">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                            <span>Remarks</span>
                            <span class="sv-client-count">{{ count($visitorRemarks) }}</span>
                        </button>
                    </div>

                    <div class="sv-nav-tab-wrap">
                        <button type="button" class="sv-nav-tab" role="tab" id="sv-tab-files" aria-controls="visit-files" aria-selected="{{ $activeWorkspaceTab === 'files' ? 'true' : 'false' }}" data-sv-tab="files">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/></svg>
                            <span>Documents</span>
                            <span class="sv-client-count">{{ $taskFiles->count() }}/20</span>
                        </button>
                    </div>

                    <div class="sv-nav-tab-wrap">
                        <button type="button" class="sv-nav-tab" role="tab" id="sv-tab-crm" aria-controls="visit-crm" aria-selected="{{ $activeWorkspaceTab === 'crm' ? 'true' : 'false' }}" data-sv-tab="crm">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/></svg>
                            <span>CRM Brief</span>
                            <span class="sv-client-count">{{ $crmBadgeCount }}</span>
                        </button>
                        <span class="sv-info-wrap">
                            <button type="button" class="sv-info-button" aria-label="About CRM brief"><span aria-hidden="true">i</span></button>
                            <span class="sv-info-tooltip" role="tooltip">CRM · Read-only: Client requirements, questionnaires and team remarks for visit preparation.</span>
                        </span>
                    </div>
                @endif
            </div>

            <div class="sv-sm-toolbar">
                <button type="button" class="button button-icon sv-sm-util-btn" data-copy-text="{{ $directVisitUrl }}" data-copy-icon="1" title="Copy link" aria-label="Copy link">
                    <x-icon name="copy" />
                </button>
                @if($isModalView)
                    <a class="button button-icon sv-sm-util-btn" href="{{ $directVisitUrl }}" target="_blank" rel="noopener noreferrer" title="Full view in a new tab" aria-label="Full view in a new tab" data-no-soft-nav>
                        <x-icon name="external" />
                    </a>
                @else
                    <a class="button button-icon sv-sm-util-btn" href="{{ route('workspace.site-visits.index') }}" title="All visits" aria-label="All visits"><x-icon name="back" /></a>
                @endif
                <x-site-visit-controls :task="$task" :can-work="$canWorkVisit" :report-form-id="$task ? $editor.'-report-submit' : null" compact icon-only id-prefix="modal-" />
                @if($isModalView)
                    <button type="button" class="button sv-sm-close-btn" data-dialog-close aria-label="Close site visit modal" title="Close">
                        <x-icon name="close" />
                    </button>
                @endif
            </div>
        </header>

        <div class="sv-sm-body">
            @if($task)
                {{-- TAB 1: OVERVIEW (Brief, Progress/Workflow & Aura Voice Control) --}}
                <div class="sv-tab-panel sv-sm-panel" id="sv-panel-overview" role="tabpanel" aria-labelledby="sv-tab-overview" data-sv-tabpanel="overview" @if($activeWorkspaceTab !== 'overview') hidden @endif>
                    <div class="sv-sm-overview-grid">
                        <div class="sv-sm-overview-main">
                            <section class="sv-sm-box">
                                <div class="sv-sm-box-head">
                                    <div>
                                        <span class="sv-sm-eyebrow">Visit purpose &amp; brief</span>
                                        <h3>{{ $task->title ?: 'Site visit details' }}</h3>
                                    </div>
                                    @if($canAssignVisit && $task->state === 'open' && ! $task->visit_started_at)
                                        <button class="button" type="button" data-dialog-open="{{ $editor }}"><x-icon name="calendar" />Schedule / Assign</button>
                                    @endif
                                </div>
                                <p class="sv-sm-brief-text">{{ $task->notes ?: 'No visit brief added.' }}</p>
                            </section>

                            <section class="sv-sm-box">
                                @include('workspace.leads.visit-workflow', ['showVisitReviewControls' => $canReviewVisit])
                            </section>

                            @if($canRequestReassign ?? false)
                                <section class="sv-sm-box" id="visit-reassign">
                                    @include('workspace.leads.visit-reassign-request', ['returnTarget' => 'visit', 'memberOptions' => $reassignOptions, 'showRequestState' => true])
                                </section>
                            @endif

                            <section class="sv-sm-box" id="visit-gps" aria-label="GPS Location Proof">
                                @include('workspace.leads.visit-gps-card')
                            </section>
                        </div>

                        @if($editableVisitNotes)
                            <div class="sv-sm-overview-side">
                                <section class="sv-sm-box" id="visit-audio-remark" aria-label="Aura Voice Control for remarks and questionnaires">
                                    <div class="sv-sm-box-head">
                                        <div class="sv-audio-card-title">
                                            <h3>Voice &amp; AI control</h3>
                                            <span class="sv-vq-aura-tag">Aura AI</span>
                                        </div>
                                        <span class="sv-info-wrap">
                                            <button type="button" class="sv-info-button" aria-label="About Aura voice control"><span aria-hidden="true">i</span></button>
                                            <span class="sv-info-tooltip" role="tooltip">Strictly scoped to this visit: Speak or upload audio to add remarks, select BOQ templates, edit/delete questions, and fill answers.</span>
                                        </span>
                                    </div>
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
                                        <textarea name="body" rows="4" maxlength="4000" required placeholder="Speak, upload audio, or type command — e.g. 'Modular Kitchen template select karo, Area 180 aur Price 3.5 lakh bhar do, aur remark add karo...'" data-vq-remark-input></textarea>
                                        <p class="sv-vq-audio-status" data-vq-audio-status hidden></p>
                                        <div class="sv-audio-result-box" data-vq-command-result hidden></div>
                                        @include('workspace.site-visits.command-undo')
                                        <div class="sv-audio-form-footer">
                                            <button type="submit" class="button">Save plain remark</button>
                                            <x-button type="button" primary data-vq-run-command>Run Aura command</x-button>
                                        </div>
                                    </form>
                                </section>
                            </div>
                        @endif
                    </div>
                </div>

                {{-- TAB 2: MEASUREMENTS --}}
                <div class="sv-tab-panel sv-sm-panel" id="visit-measurements" role="tabpanel" aria-labelledby="sv-tab-measurements" data-sv-tabpanel="measurements" @if($activeWorkspaceTab !== 'measurements') hidden @endif>
                    @include('workspace.site-visits.visit-measurements')
                </div>

                {{-- TAB 3: QUESTIONNAIRES --}}
                <div class="sv-tab-panel sv-sm-panel" id="visit-questionnaires" role="tabpanel" aria-labelledby="sv-tab-questionnaires" data-sv-tabpanel="questionnaires" @if($activeWorkspaceTab !== 'questionnaires') hidden @endif>
                    @include('workspace.site-visits.visitor-questionnaires')
                </div>

                {{-- TAB 3: REMARKS --}}
                <div class="sv-tab-panel sv-sm-panel" id="visit-remarks" role="tabpanel" aria-labelledby="sv-tab-remarks" data-sv-tabpanel="remarks" @if($activeWorkspaceTab !== 'remarks') hidden @endif>
                    @include('workspace.site-visits.visitor-remarks')
                </div>

                {{-- TAB 4: DOCUMENTS (Full 2-Pane Google Drive File Manager Inline!) --}}
                <div class="sv-tab-panel sv-sm-panel sv-sm-panel--drive" id="visit-files" role="tabpanel" aria-labelledby="sv-tab-files" data-sv-tabpanel="files" @if($activeWorkspaceTab !== 'files') hidden @endif>
                    @include('workspace.leads.visit-files', ['inlineDrive' => true])
                </div>

                {{-- TAB 5: CRM BRIEF --}}
                <div class="sv-tab-panel sv-sm-panel" id="visit-crm" role="tabpanel" aria-labelledby="sv-tab-crm" data-sv-tabpanel="crm" @if($activeWorkspaceTab !== 'crm') hidden @endif>
                    @include('workspace.site-visits.crm-brief')
                </div>

                @if($canAssignVisit && $task->state === 'open' && ! $task->visit_started_at)
                    @include('workspace.leads.visit-editor', ['returnTo' => 'visit'])
                @endif
            @else
                <div class="sv-sm-panel">
                    <x-empty-state title="No visit selected">Schedule a visit to start recording site details, files and reports.</x-empty-state>
                </div>
            @endif
        </div>
    </div>
</div>
