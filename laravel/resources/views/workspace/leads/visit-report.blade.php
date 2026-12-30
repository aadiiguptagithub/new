{{-- A lead's site visit, as far as the BOQ needs it, for reading only: who visited, who approved, the visitor's
     answers, measurements, questionnaires, remarks and files. A visit shows only after its report is approved;
     before that the reader sees where it stands. GPS proof and tracking stay in the Site Visit module.
     Shown on the lead page (Site visit tab) and to the BOQ team on the lead's BOQ page.
     Needs $lead, $visitReport (App\Domain\Crm\LeadVisitReport), $canAccessSiteVisits and
     $visitUrl: the address that shows another visit of the same lead. --}}
@use('App\Domain\Crm\LeadVisitReport')
@use('App\Domain\Crm\SiteVisitBadges')
@use('App\Domain\Crm\SiteVisitWorkflow')
@use('App\Support\DisplayTime')
@php
    $visit = $visitReport['visit'];
    $waiting = $visitReport['waiting'];
    $visits = $visitReport['visits'];
    $approval = $visitReport['approval'];
    $boqDecision = $visitReport['boqDecision'];
    $leadRef = $lead->url_reference ?? $lead->public_id;
    $when = fn (?string $moment): string => DisplayTime::format($moment, 'd M Y, g:i a', true);
    // The partials below belong to the visit page; these switches keep them read-only here, and the
    // empty error bag stops errors of the page's own forms from being printed inside them.
    $readOnlyVisit = [
        'task' => $visit, 'editor' => 'lead-visit', 'readOnly' => true, 'visitTimezone' => 'Asia/Kolkata',
        'canWorkVisit' => false, 'canAssignVisit' => false, 'editableVisitNotes' => false,
        'errors' => new \Illuminate\Support\ViewErrorBag,
    ];
@endphp
<div class="site-visit-client lead-visit-report" data-visit-report="{{ $visit === null ? 'waiting' : 'approved' }}">
    @if($visit !== null)
        <section class="card sv-client-hero" aria-label="Visit summary">
            <div class="sv-client-hero-top">
                <div class="sv-client-identity">
                    <span class="sv-client-avatar" aria-hidden="true"><x-icon name="location" /></span>
                    <div class="sv-client-person">
                        <p class="sv-client-eyebrow">Site visit report &middot; read only</p>
                        <div class="sv-client-name"><h2>{{ $visit->title ?: 'Site visit' }}</h2></div>
                    </div>
                </div>
                <div class="sv-client-hero-actions">
                    <div class="sv-client-quick-actions">
                        <span class="sv-client-status sv-client-status--complete"><span aria-hidden="true"></span>Approved</span>
                        @if($canAccessSiteVisits)
                            <a class="button" href="{{ route('workspace.site-visits.show', [$leadRef, $visit->public_id]) }}"><x-icon name="location" />Open in Site Visits</a>
                        @endif
                    </div>
                </div>
            </div>
            <dl class="sv-client-facts">
                <div><dt><x-icon name="location" />Site address</dt><dd>{{ $visit->location ?: 'Address not added' }}</dd></div>
                <div data-visit-visitor><dt><x-icon name="user" />Visited by</dt><dd>{{ $visit->assignee ?: 'Not recorded' }}<small>{{ $when($visit->starts_at) }}</small></dd></div>
                <div data-visit-approval><dt><x-icon name="check" />Approved by</dt><dd>{{ $approval->by ?: 'Not recorded' }}@if($approval->at)<small>{{ $when($approval->at) }}</small>@endif</dd></div>
            </dl>
        </section>
        @if($waiting !== null)
            <p class="notice" role="status" data-visit-newer-waiting>A newer visit ({{ $when($waiting->starts_at) }}) is not approved yet. {{ LeadVisitReport::standing($waiting) }}</p>
        @endif
    @endif

    <div class="sv-client-layout">
        <aside class="card sv-client-history" aria-label="Site visits of this lead">
            <div class="sv-client-history-heading"><div><p class="sv-client-eyebrow">Appointments</p><h2>Visit history</h2></div><span class="sv-client-count">{{ $visits->count() }}</span></div>
            <div class="sv-client-visit-list" role="region" aria-label="Site visits of this lead" tabindex="0">
                @foreach($visits as $entry)
                    @php
                        $entryBadge = LeadVisitReport::isApproved($entry) ? ['label' => 'Approved', 'tone' => 'completed'] : SiteVisitBadges::history($entry);
                        $entrySelected = $entry->public_id === ($visit ?? $waiting)?->public_id;
                    @endphp
                    <a class="sv-client-visit sv-history-entry {{ $entrySelected ? 'is-selected' : '' }}" data-visit-status="{{ $entryBadge['tone'] }}" href="{{ $visitUrl($entry->public_id) }}" @if($entrySelected) aria-current="true" @endif>
                        <time class="sv-history-date" datetime="{{ \Carbon\CarbonImmutable::parse($entry->starts_at, 'UTC')->toIso8601String() }}">{{ $when($entry->starts_at) }}</time>
                        <strong class="sv-history-purpose">{{ $entry->title ?: 'Site visit' }}</strong>
                        <span class="sv-history-status">{{ $entryBadge['label'] }}</span>
                    </a>
                @endforeach
            </div>
        </aside>

        @if($visit === null)
            <div class="sv-client-main">
                <div class="card lead-visit-notice" role="status" data-visit-waiting>
                    <span class="lead-visit-notice-icon" aria-hidden="true"><x-icon name="location" class="lead-visit-notice-glyph" /></span>
                    <h2 class="lead-visit-notice-title">Site visit report not ready</h2>
                    <p class="lead-visit-notice-text">{{ LeadVisitReport::standing($waiting) }} {{ LeadVisitReport::outlook($waiting) }}</p>
                    <p class="lead-visit-notice-text muted">Visit on {{ $when($waiting->starts_at) }} &middot; Visitor: {{ $waiting->assignee ?: 'not assigned yet' }}</p>
                    @if($canAccessSiteVisits)
                        <a class="button" href="{{ route('workspace.site-visits.show', [$leadRef, $waiting->public_id]) }}"><x-icon name="location" />Open in Site Visits</a>
                    @endif
                </div>
            </div>
        @else
            <div class="sv-client-main">
                <section class="card sv-client-content" aria-label="Visitor's report">
                    <header class="sv-client-content-heading"><div><p class="sv-client-eyebrow">Submitted by {{ $visit->assignee ?: 'the visitor' }}</p><h2>Visitor&rsquo;s report</h2></div></header>
                    <div class="sv-client-content-body">
                        <dl class="sv-client-details">
                            @foreach($visitReport['answers'] as $entry)
                                <div class="sv-client-detail-wide"><dt>{{ $entry->question }}</dt><dd>{{ $entry->answer ?? '—' }}</dd></div>
                            @endforeach
                            <div class="sv-client-detail-wide"><dt>Visitor&rsquo;s closing remark</dt><dd class="sv-client-brief">{{ $visitReport['summary'] ?? 'No closing remark.' }}</dd></div>
                            <div class="sv-client-detail-wide" data-visit-boq-answer="{{ $boqDecision['answer'] ?? 'none' }}">
                                <dt>Does the client want the BOQ?</dt>
                                <dd>
                                    @if($boqDecision === null)
                                        Not recorded
                                    @else
                                        {{ SiteVisitWorkflow::BOQ_ANSWERS[$boqDecision['answer']] }}
                                        @if($boqDecision['answer'] === 'later' && ! empty($boqDecision['follow_up_at']))
                                            &middot; answer expected {{ $when($boqDecision['follow_up_at']) }}@if(! empty($boqDecision['follow_up_for'])) &middot; follow-up with {{ $boqDecision['follow_up_for'] }}@endif
                                        @elseif($boqDecision['answer'] === 'no' && ! empty($boqDecision['reason']))
                                            &middot; {{ $boqDecision['reason'] }}
                                        @endif
                                    @endif
                                </dd>
                            </div>
                            <div class="sv-client-detail-wide"><dt>Brief given to the visitor</dt><dd class="sv-client-brief">{{ $visit->notes ?: 'No visit brief added.' }}</dd></div>
                            @if($approval->remarks)
                                <div class="sv-client-detail-wide"><dt>Reviewer&rsquo;s remark</dt><dd class="sv-client-brief">{{ $approval->remarks }}</dd></div>
                            @endif
                        </dl>
                    </div>
                </section>
                <section class="card sv-client-content" aria-label="Measurements">
                    <header class="sv-client-content-heading"><h2>Measurements</h2><span class="sv-client-count">{{ count($visitReport['measurements']) }}</span></header>
                    <div class="sv-client-content-body">@include('workspace.site-visits.visit-measurements', $readOnlyVisit + ['visitMeasurements' => $visitReport['measurements']])</div>
                </section>
                <section class="card sv-client-content" aria-label="Visitor questionnaires">
                    <div class="sv-client-content-body">@include('workspace.site-visits.visitor-questionnaires', $readOnlyVisit + ['visitorQuestionnaires' => $visitReport['questionnaires'], 'siteVisitTemplates' => null])</div>
                </section>
            </div>

            <aside class="sv-client-support" aria-label="Visit remarks and files">
                <section class="card sv-client-content" aria-label="Visit remarks">
                    <header class="sv-client-content-heading"><h2>Visit remarks</h2><span class="sv-client-count">{{ count($visitReport['remarks']) }}</span></header>
                    <div class="sv-client-content-body">@include('workspace.site-visits.visitor-remarks', $readOnlyVisit + ['visitorRemarks' => $visitReport['remarks']])</div>
                </section>
                <section class="card sv-client-content" aria-label="Site files">
                    <div class="sv-client-content-body">@include('workspace.leads.visit-files', $readOnlyVisit + ['taskFiles' => $visitReport['files'], 'taskFolders' => $visitReport['folders'], 'inlineDrive' => false])</div>
                </section>
            </aside>
        @endif
    </div>
</div>
