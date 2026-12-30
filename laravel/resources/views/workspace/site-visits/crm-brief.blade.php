@use('App\Domain\Crm\SiteVisitClientNotes')
@php
    $responsesCount = $crmContext['responses']->total();
    $pendingCount = $crmContext['questionnaires']->total();
    $remarksCount = $crmContext['remarks']->total();
    $hasBrief = ! empty($lead->requirements);
    $openResponses = request()->hasAny(['crm_responses', 'responses_page']) || (! $hasBrief && $responsesCount > 0);
    $openPending = request()->hasAny(['crm_questionnaires', 'questionnaires_page']);
    $openRemarks = request()->hasAny(['crm_remarks', 'remarks_page']);
@endphp
<div class="sv-crm-wrap">
    <div class="sv-crm-accordions">
        @if($hasBrief)
            <details class="sv-crm-acc" open>
                <summary class="sv-crm-acc-head">
                    <span class="sv-crm-acc-left">
                        <span class="sv-crm-acc-icon sv-crm-acc-icon--brief" aria-hidden="true">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M16 13H8"/><path d="M16 17H8"/><path d="M10 9H8"/></svg>
                        </span>
                        <span class="sv-crm-acc-title">
                            <strong>Client brief</strong>
                            <small>Requirements &amp; site notes</small>
                        </span>
                    </span>
                    <span class="sv-crm-acc-right">
                        <span class="sv-crm-badge sv-crm-badge--brand">Summary</span>
                        <svg class="sv-crm-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                    </span>
                </summary>
                <div class="sv-crm-acc-body">
                    <div class="sv-crm-brief-box">{{ $lead->requirements }}</div>
                </div>
            </details>
        @endif

        <details class="sv-crm-acc" @if($openResponses) open @endif>
            <summary class="sv-crm-acc-head">
                <span class="sv-crm-acc-left">
                    <span class="sv-crm-acc-icon sv-crm-acc-icon--responses" aria-hidden="true">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                    </span>
                    <span class="sv-crm-acc-title">
                        <strong>Client questionnaire responses</strong>
                        <small>Submitted design briefs &amp; answers</small>
                    </span>
                </span>
                <span class="sv-crm-acc-right">
                    <span class="sv-crm-badge {{ $responsesCount > 0 ? 'sv-crm-badge--success' : '' }}">{{ $responsesCount }}</span>
                    <svg class="sv-crm-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                </span>
            </summary>
            <div class="sv-crm-acc-body">
                @forelse($crmContext['responses'] as $response)
                    @php $answers = json_decode($response->answers, true) ?: []; @endphp
                    <details class="sv-crm-sub-acc" @if($loop->first) open @endif>
                        <summary class="sv-crm-sub-head">
                            <span class="sv-crm-sub-title">
                                <strong>{{ $response->title }}</strong>
                                <small>{{ \App\Support\DisplayTime::format($response->created_at, 'd M Y, g:i a', true) }}</small>
                            </span>
                            <span class="sv-crm-acc-right">
                                <span class="sv-crm-chip sv-crm-chip--success">Client response</span>
                                <svg class="sv-crm-chevron" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                            </span>
                        </summary>
                        <div class="sv-crm-sub-body">
                            <dl class="sv-crm-qa-grid">
                                @foreach(json_decode($response->fields, true) ?: [] as $field)
                                    @php $answer = SiteVisitClientNotes::answerText($answers[$field['key']] ?? null); @endphp
                                    <div class="sv-crm-qa-item">
                                        <dt>{{ $field['label'] }}</dt>
                                        <dd>{{ $answer !== '' ? $answer : 'Not answered' }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                        </div>
                    </details>
                @empty
                    <p class="sv-crm-empty">No client questionnaire responses received yet.</p>
                @endforelse
                @if($crmContext['responses']->hasPages())<div class="sv-crm-pager">{{ $crmContext['responses']->links() }}</div>@endif
            </div>
        </details>

        <details class="sv-crm-acc" @if($openPending) open @endif>
            <summary class="sv-crm-acc-head">
                <span class="sv-crm-acc-left">
                    <span class="sv-crm-acc-icon sv-crm-acc-icon--pending" aria-hidden="true">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg>
                    </span>
                    <span class="sv-crm-acc-title">
                        <strong>Pending client questionnaires</strong>
                        <small>Sent forms awaiting client submission</small>
                    </span>
                </span>
                <span class="sv-crm-acc-right">
                    <span class="sv-crm-badge {{ $pendingCount > 0 ? 'sv-crm-badge--warn' : '' }}">{{ $pendingCount }}</span>
                    <svg class="sv-crm-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                </span>
            </summary>
            <div class="sv-crm-acc-body">
                @forelse($crmContext['questionnaires'] as $questionnaire)
                    <details class="sv-crm-sub-acc">
                        <summary class="sv-crm-sub-head">
                            <span class="sv-crm-sub-title">
                                <strong>{{ $questionnaire->title }}</strong>
                            </span>
                            <span class="sv-crm-acc-right">
                                <span class="sv-crm-chip sv-crm-chip--warn">Awaiting client answers</span>
                                <svg class="sv-crm-chevron" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                            </span>
                        </summary>
                        <div class="sv-crm-sub-body">
                            <ol class="sv-crm-q-list">
                                @foreach(json_decode($questionnaire->fields, true) ?: [] as $field)
                                    <li>{{ $field['label'] }}</li>
                                @endforeach
                            </ol>
                        </div>
                    </details>
                @empty
                    <p class="sv-crm-empty">No pending client questionnaires.</p>
                @endforelse
                @if($crmContext['questionnaires']->hasPages())<div class="sv-crm-pager">{{ $crmContext['questionnaires']->links() }}</div>@endif
            </div>
        </details>

        <details class="sv-crm-acc" @if($openRemarks) open @endif>
            <summary class="sv-crm-acc-head">
                <span class="sv-crm-acc-left">
                    <span class="sv-crm-acc-icon sv-crm-acc-icon--remarks" aria-hidden="true">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                    </span>
                    <span class="sv-crm-acc-title">
                        <strong>CRM remarks</strong>
                        <small>Sales call notes &amp; internal team remarks</small>
                    </span>
                </span>
                <span class="sv-crm-acc-right">
                    <span class="sv-crm-badge {{ $remarksCount > 0 ? 'sv-crm-badge--brand' : '' }}">{{ $remarksCount }}</span>
                    <svg class="sv-crm-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                </span>
            </summary>
            <div class="sv-crm-acc-body">
                <div class="sv-crm-remarks-list">
                    @forelse($crmContext['remarks'] as $remark)
                        @php $details = json_decode($remark->details ?? '{}', true) ?: []; @endphp
                        <article class="sv-crm-remark-item">
                            <div class="sv-crm-remark-top">
                                <span class="sv-crm-chip {{ $remark->kind === 'lead.call' ? 'sv-crm-chip--brand' : 'sv-crm-chip--neutral' }}">
                                    {{ $remark->kind === 'lead.call' ? 'CRM call remark' : 'CRM remark' }}
                                </span>
                                <span class="sv-crm-remark-meta">{{ $remark->author_name ?: 'CRM team' }} · {{ \App\Support\DisplayTime::format($remark->created_at, 'd M Y, g:i a', true) }}</span>
                            </div>
                            @if($remark->body)<p class="sv-crm-remark-body">{{ $remark->body }}</p>@endif
                            @if(! empty($details['internal_feedback']))
                                <div class="sv-crm-feedback-note">
                                    <strong>Internal feedback</strong>
                                    <p>{{ SiteVisitClientNotes::answerText($details['internal_feedback']) }}</p>
                                </div>
                            @endif
                        </article>
                    @empty
                        <p class="sv-crm-empty">No CRM remarks available.</p>
                    @endforelse
                </div>
                @if($crmContext['remarks']->hasPages())<div class="sv-crm-pager">{{ $crmContext['remarks']->links() }}</div>@endif
            </div>
        </details>
    </div>
</div>
