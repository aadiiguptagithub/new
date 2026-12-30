@php
    $workflowKeys = [$task->lead_public_id, $task->public_id];
    $workflow = app(\App\Domain\Crm\SiteVisitWorkflow::class);
    $report = json_decode($task->visit_report ?? '{}', true) ?: [];
    $membership = request()->attributes->get('membership');
    // On the lead page the report is only read: no Reached, Final Submit, review or scheduling there.
    $readOnly = $readOnly ?? false;
    $canRunVisit = ! $readOnly && $workflow->canRunVisit($membership, $task);
    $submitted = ! empty($task->visit_submitted_at);
    $confirmation = is_array($report['confirmation'] ?? null) ? $report['confirmation'] : null;
    $confirmStatusLabel = match ($confirmation['status'] ?? null) {
        'confirmed' => 'Confirmed',
        'reconfirm' => 'Re-confirm',
        'reschedule' => 'Rescheduled',
        'cancelled' => 'Cancelled',
        default => 'Pending',
    };
    // The coordinates are removed after 30 days, the step itself stays.
    $reached = is_array($report['reached_location'] ?? null) ? $report['reached_location'] : null;
    $boqDecision = \App\Domain\Crm\SiteVisitWorkflow::boqDecision($task);
    $reachCheck = \App\Domain\Crm\SiteVisitWorkflow::reachCheck($task);
    $istTime = fn (?string $moment): string => \Carbon\CarbonImmutable::parse($moment, 'UTC')->setTimezone('Asia/Kolkata')->format('d M Y, g:i a').' IST';
@endphp
<section class="stack v61-clean-card sv-wf-section" aria-label="Visit progress and report">
    <div class="sv-sm-box-head">
        <div>
            <span class="sv-sm-eyebrow">Timeline &amp; tracking</span>
            <h3>Visit progress &amp; report</h3>
        </div>
    </div>
    {{-- A refusal of the remarks, measurements, questionnaire, files or reassignment form is printed next to that form. --}}
    @if($workflowError = \App\Support\VisitFormErrors::for(\App\Support\VisitFormErrors::GENERAL, $errors))<p class="field-error" role="alert" data-visit-form-error="general">{{ $workflowError }}</p>@endif
    <div class="sv-wf-stats">
        <div class="sv-wf-stat-tile">
            <span>Confirmation</span>
            <strong>{{ $confirmStatusLabel }}@if(! empty($confirmation['method'])) ({{ ucfirst($confirmation['method']) }})@endif</strong>
            @if(! empty($confirmation['reason']))<small class="muted">{{ $confirmation['reason'] }}</small>@endif
        </div>
        <div class="sv-wf-stat-tile">
            <span>Started</span>
            <strong>{{ ! empty($task->visit_started_at) ? \Carbon\CarbonImmutable::parse($task->visit_started_at, 'UTC')->setTimezone('Asia/Kolkata')->format('d M Y, g:i a').' IST' : 'Not started' }}</strong>
        </div>
        <div class="sv-wf-stat-tile">
            <span>Reached site</span>
            <strong>{{ ! empty($reached['captured_at']) ? \Carbon\CarbonImmutable::parse($reached['captured_at'], 'UTC')->setTimezone('Asia/Kolkata')->format('d M Y, g:i a').' IST' : 'Not reached' }}</strong>
            @if($reachCheck)<small class="{{ $reachCheck['far'] ? 'sv-reach-far-text' : 'muted' }}">{{ $reachCheck['label'] !== null ? $reachCheck['label'].' from the site address' : 'Distance not checked: no site pin' }}</small>@endif
        </div>
        <div class="sv-wf-stat-tile">
            <span>Final submitted</span>
            <strong>{{ $submitted ? \Carbon\CarbonImmutable::parse($task->visit_submitted_at, 'UTC')->setTimezone('Asia/Kolkata')->format('d M Y, g:i a').' IST' : 'Not submitted' }}</strong>
        </div>
        <div class="sv-wf-stat-tile">
            <span>Total duration</span>
            <strong>{{ isset($task->visit_duration_seconds) ? intdiv($task->visit_duration_seconds, 3600).'h '.intdiv($task->visit_duration_seconds % 3600, 60).'m '.($task->visit_duration_seconds % 60).'s' : (! empty($task->visit_started_at) && $task->state === 'open' ? 'In progress' : '—') }}</strong>
        </div>
    </div>

    @if($task->state === 'open' && ! empty($task->visit_started_at) && ! $submitted && $canRunVisit)
        @if(! $reached)
            <div class="sv-wf-submit-box">
                <p class="muted"><strong>Next step:</strong> Site par pahunch kar <strong>Reached site</strong> click karein (live GPS capture hoga), uske baad <strong>Final Submit</strong> unlock ho jayega.</p>
                <form method="post" action="{{ route('workspace.site-visits.workflow', [...$workflowKeys, 'reach']) }}" data-submit-once data-sv-gps-attach data-sv-gps-required="1">
                    @csrf
                    <input type="hidden" name="gps_lat" value="">
                    <input type="hidden" name="gps_lng" value="">
                    <input type="hidden" name="gps_accuracy" value="">
                    @include('workspace.leads.visit-reach-reason')
                    <x-button type="submit" primary><x-icon name="location" />Reached site (capture GPS)</x-button>
                </form>
            </div>
        @endif
        <form id="{{ $editor }}-report-submit" method="post" action="{{ route('workspace.site-visits.workflow', [...$workflowKeys, 'submit']) }}" class="stack sv-wf-submit-box" data-submit-once data-sv-gps-attach data-sv-gps-required="1" data-confirm="Stop this visit and submit the report for review? The report and files will become read-only." @if(! $reached) hidden @endif>
            @csrf
            <input type="hidden" name="gps_lat" value="">
            <input type="hidden" name="gps_lng" value="">
            <input type="hidden" name="gps_accuracy" value="">
            <p class="muted">All fields are optional. Upload photos &amp; documents in the <a href="{{ route('workspace.site-visits.show', [...$workflowKeys, 'section' => 'files']) }}" data-sv-jump="files">Documents tab</a>, then click Final Submit.</p>
            @foreach($report['questions'] ?? [] as $index => $question)
                <div class="field"><label for="{{ $editor }}-answer-{{ $index }}">{{ $question }}</label><textarea id="{{ $editor }}-answer-{{ $index }}" name="answers[{{ $index }}]" rows="2" maxlength="4000">{{ old('answers.'.$index) }}</textarea></div>
            @endforeach
            <div class="field"><label for="{{ $editor }}-final-remarks">Final summary remarks (optional)</label><textarea id="{{ $editor }}-final-remarks" name="remarks" rows="2" maxlength="4000" placeholder="Key visit outcome or summary notes for team review…">{{ old('remarks') }}</textarea></div>
            @php
                $boqFollowUpDefault = \Carbon\CarbonImmutable::now('Asia/Kolkata')->addDays(2)
                    ->setTimeFromTimeString(app(\App\Domain\Crm\WorkspaceSettings::class)->officeHours()->opens)->format('Y-m-d\TH:i');
            @endphp
            {{-- The visitor asks the client before leaving the site; Final Submit is refused without the answer. --}}
            <fieldset class="sv-boq-answer" data-sv-boq-answer>
                <legend class="sv-boq-answer-title">Does the client want the BOQ? *</legend>
                <p class="muted">Ask the client before you leave the site and record their answer.</p>
                <div class="sv-boq-answer-options">
                    @foreach(\App\Domain\Crm\SiteVisitWorkflow::BOQ_ANSWERS as $answerKey => $answerLabel)
                        <label class="v61-visit-choice">
                            <input type="radio" name="boq_answer" value="{{ $answerKey }}" required @checked(old('boq_answer') === $answerKey)>
                            <span>{{ $answerLabel }}</span>
                        </label>
                    @endforeach
                </div>
                <div class="field" data-sv-boq-detail="later" hidden>
                    <label for="{{ $editor }}-boq-when">When will the client tell? (IST) *</label>
                    <x-date-time-input :id="$editor.'-boq-when'" name="boq_follow_up_at" earliest="now" :value="old('boq_follow_up_at', $boqFollowUpDefault)" disabled />
                    <small class="muted">A follow-up is created on that date for whoever handles this lead, with your visit remark.</small>
                </div>
                <div class="field" data-sv-boq-detail="no" hidden>
                    <label for="{{ $editor }}-boq-why">Why does the client not want the BOQ? *</label>
                    <textarea id="{{ $editor }}-boq-why" name="boq_reason" rows="2" maxlength="500" placeholder="e.g. Budget not ready, only wanted measurements…" disabled>{{ old('boq_reason') }}</textarea>
                </div>
            </fieldset>
            <x-lead-select :id="$editor.'-final-status'" name="state" label="Completion status">
                <option value="complete">Completed</option>
                @foreach(collect($customVisitStatuses ?? [])->where('counts_as', 'complete') as $status)
                    <option value="{{ $status->public_id }}">{{ $status->name }}</option>
                @endforeach
            </x-lead-select>
            <div class="sv-wf-actions">
                <x-button type="submit" primary><x-icon name="check" />Final Submit</x-button>
            </div>
        </form>
    @endif

    @if($reachCheck !== null && ($reachCheck['far'] || $reachCheck['rough'] !== null))
        {{-- The red mark for whoever reviews the visit: Reached Site was marked away from the site address. --}}
        <div class="sv-reach-flag" role="note" data-visit-reach-flag>
            <span class="sv-reach-flag-icon" aria-hidden="true"><x-icon name="location" /></span>
            <div>
                <strong>{{ $reachCheck['far'] ? 'Reached Site was marked '.$reachCheck['label'].' away from the site address' : 'Reached Site was marked with a rough GPS, correct only to within '.$reachCheck['rough'] }}</strong>
                <p class="sv-reach-flag-reason">Visitor's reason: {{ $reachCheck['reason'] ?: 'not given' }}</p>
            </div>
        </div>
    @endif

    @if($submitted)
        <div class="sv-wf-submitted-box">
            <h4>Submitted report</h4>
            @foreach($report['questions'] ?? [] as $index => $question)
                <div class="sv-crm-qa-item"><dt>{{ $question }}</dt><dd>{{ $report['answers'][$index] ?? '—' }}</dd></div>
            @endforeach
            <div class="sv-crm-qa-item"><dt>Visit remarks</dt><dd>{{ $report['remarks'] ?? '—' }}</dd></div>
            <div class="sv-crm-qa-item" data-visit-boq-answer="{{ $boqDecision['answer'] ?? 'none' }}">
                <dt>Does the client want the BOQ?</dt>
                <dd>
                    @if($boqDecision === null)
                        Not recorded
                    @else
                        {{ \App\Domain\Crm\SiteVisitWorkflow::BOQ_ANSWERS[$boqDecision['answer']] }}
                        @if($boqDecision['answer'] === 'later' && ! empty($boqDecision['follow_up_at']))
                            · answer expected {{ $istTime($boqDecision['follow_up_at']) }}@if(! empty($boqDecision['follow_up_for'])) · follow-up with {{ $boqDecision['follow_up_for'] }}@endif
                        @elseif($boqDecision['answer'] === 'no' && ! empty($boqDecision['reason']))
                            · {{ $boqDecision['reason'] }}
                        @endif
                    @endif
                </dd>
            </div>
            <div class="sv-crm-qa-item"><dt>Review status</dt><dd>{{ match ($task->visit_review_state) { 'approved' => 'Approved', 'needs_follow_up' => 'Needs follow-up', default => 'Pending review' } }}</dd></div>
            @if(! empty($task->visit_reviewed_at))
                <p class="muted">Reviewed {{ \Carbon\CarbonImmutable::parse($task->visit_reviewed_at, 'UTC')->setTimezone('Asia/Kolkata')->format('d M Y, g:i a') }} IST{{ ! empty($task->visit_review_remarks) ? ' · '.$task->visit_review_remarks : '' }}</p>
            @endif
            @if(! $readOnly && ($showVisitReviewControls ?? true) && $task->visit_review_state === 'pending' && $workflow->canReviewVisit($membership, $task))
                <form method="post" action="{{ route('workspace.site-visits.workflow', [...$workflowKeys, 'review']) }}" class="stack" data-submit-once>
                    @csrf
                    <div class="field"><label for="{{ $editor }}-review">Review remarks (optional)</label><textarea id="{{ $editor }}-review" name="remarks" maxlength="4000" rows="2"></textarea></div>
                    <div class="row"><button type="submit" class="button button-primary" name="decision" value="approved">Approve visit</button><button type="submit" class="button" name="decision" value="needs_follow_up">Needs follow-up</button></div>
                </form>
            @endif
        </div>
    @endif

    {{-- A lead has one open visit at a time, so the next visit is booked only after this one is closed. --}}
    @if(! $readOnly && ($canAssignVisit ?? false) && $task->state !== 'open')
        <details class="sv-crm-acc">
            <summary class="sv-crm-acc-head">
                <span class="sv-crm-acc-left">
                    <span class="sv-crm-acc-icon sv-crm-acc-icon--brief" aria-hidden="true">
                        <x-icon name="calendar" />
                    </span>
                    <span class="sv-crm-acc-title">
                        <strong>Schedule a future site visit</strong>
                        <small>Book a follow-up visit at the same site address</small>
                    </span>
                </span>
                <span class="sv-crm-acc-right">
                    <svg class="sv-crm-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                </span>
            </summary>
            <div class="sv-crm-acc-body">
                <form method="post" action="{{ route('workspace.site-visits.workflow', [...$workflowKeys, 'schedule']) }}" class="stack" data-submit-once>
                    @csrf
                    <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <div class="form-grid">
                        <div class="field"><label for="{{ $editor }}-next-time">Future visit date &amp; time (IST)</label><input id="{{ $editor }}-next-time" type="datetime-local" name="starts_at" data-dtp-earliest="now" required></div>
                        <div class="field"><label for="{{ $editor }}-next-note">Schedule notes (optional)</label><input id="{{ $editor }}-next-note" type="text" name="remarks" maxlength="4000" placeholder="e.g. Final measurement &amp; sample sign-off"></div>
                    </div>
                    <div class="sv-wf-actions">
                        <x-button type="submit" primary><x-icon name="calendar" />Schedule future visit</x-button>
                    </div>
                </form>
            </div>
        </details>
    @endif
</section>
