{{-- Lead page · the one BOQ card. On one side whoever handles the lead marks that the client said yes (after an
     approved site visit, or by call or WhatsApp); on the other side BOQ is turned on, which sends the lead to the
     BOQ team. Turned off again with a reason until a BOQ exists. On the BOQ tab the card also carries the BOQ
     links and quotations. Needs $boqRequest (App\Domain\Crm\BoqRequestState); $boqTab is the tab the forms return to. --}}
@use('App\Domain\Boq\Models\BoqCategory')
@use('App\Domain\Crm\BoqRequests')
@use('App\Domain\Crm\SiteVisitWorkflow')
@use('App\Support\DisplayTime')
@use('App\Support\FriendlyUrl')
@php
    $leadRef = $lead->url_reference ?? $lead->public_id;
    $boqTab = $boqTab ?? 'overview';
    $open = $boqRequest->open;
    $cancelled = $boqRequest->lastCancelled;
    $answer = $boqRequest->visitAnswer;
    $sending = old('form') === 'boq-request';
    $cancelling = old('form') === 'boq-request-cancel';
    $boqOn = $open !== null || $boqRequest->listed;
    [$badgeLabel, $badgeTone] = match (true) {
        $boqOn => ['BOQ on', 'success'],
        $boqRequest->canSend() => ['Ready to turn on', 'warning'],
        default => ['BOQ off', 'neutral'],
    };
    $sendFormId = 'lead-boq-on-form';
@endphp
<section class="card lead-detail-card ld-pro-card lead-boq-request" id="lead-boq-request" aria-labelledby="lead-boq-request-heading"
    data-boq-request="{{ $open !== null ? 'open' : ($boqRequest->canSend() ? 'ready' : 'waiting') }}" data-boq-on="{{ $boqOn ? 'true' : 'false' }}">
    <div class="lead-detail-card-heading">
        <div class="ld-card-title-wrap">
            <h2 id="lead-boq-request-heading"><x-icon name="layers" />BOQ <x-info-tip text="First mark that the client said yes, then turn BOQ on. The BOQ Lead gets the lead and gives it to a BOQ Maker." /></h2>
            <p class="ld-card-sub">{{ $boqOn ? 'BOQ is on. The BOQ team has this lead.' : 'Mark that the client said yes, then turn BOQ on.' }}</p>
        </div>
        <x-badge :tone="$badgeTone">{{ $badgeLabel }}</x-badge>
    </div>
    <div class="stack lead-boq-request-body">
        @if($answer !== null)
            <p class="lead-boq-request-answer" data-boq-visit-answer="{{ $answer['answer'] }}">
                <strong>On the site visit the client said:</strong> {{ SiteVisitWorkflow::BOQ_ANSWERS[$answer['answer']] }}@if($answer['answer'] === 'later' && ! empty($answer['follow_up_at'])) · answer expected {{ DisplayTime::format($answer['follow_up_at'], 'd M Y, g:i a', true) }}@elseif($answer['answer'] === 'no' && ! empty($answer['reason'])) · {{ $answer['reason'] }}@endif
                <small class="muted">Recorded by {{ $answer['recorded_by'] ?? 'the visitor' }}</small>
            </p>
        @endif

        <div class="lead-boq-sides">
            {{-- Side 1: the client said yes. --}}
            <div class="lead-boq-side" data-boq-side="client">
                <h3 class="lead-boq-side-title"><span class="lead-boq-step" aria-hidden="true">1</span>Client said yes</h3>
                @if($open !== null)
                    <dl class="lead-boq-request-facts">
                        <div><dt class="lead-boq-request-term">Marked by</dt><dd class="lead-boq-request-value">{{ $open->requested_by_name ?? 'A former team member' }}</dd></div>
                        <div><dt class="lead-boq-request-term">Marked on</dt><dd class="lead-boq-request-value">{{ DisplayTime::format($open->created_at, 'd M Y, g:i a', true) }}</dd></div>
                        <div><dt class="lead-boq-request-term">Client confirmed</dt><dd class="lead-boq-request-value">{{ BoqRequests::VIA_LABELS[$open->confirmed_via] ?? $open->confirmed_via }}@if($open->source === 'call') · saved with a call log @endif</dd></div>
                        <div class="lead-boq-request-wide"><dt class="lead-boq-request-term">Remark</dt><dd class="lead-boq-request-value">{{ $open->remark ?: 'No remark added.' }}</dd></div>
                    </dl>
                @elseif($boqRequest->listed)
                    <p class="muted">This lead was put in the BOQ Builder list earlier, without a note of how the client confirmed.</p>
                @elseif($boqRequest->blocker !== null)
                    <div class="ld-pro-note" data-boq-request-blocker><x-icon name="shield" /><span>{{ $boqRequest->blocker }}</span></div>
                @elseif($boqRequest->needsConfirmation)
                    <fieldset class="lead-boq-request-via">
                        <legend class="lead-boq-request-term">How did the client confirm? *</legend>
                        <div class="lead-boq-request-via-options">
                            @foreach(BoqRequests::CONFIRMED_BY as $viaKey => $viaLabel)
                                <label class="v61-visit-choice">
                                    <input type="radio" name="confirmed_via" value="{{ $viaKey }}" form="{{ $sendFormId }}" required @checked($sending && old('confirmed_via') === $viaKey)>
                                    <span>{{ $viaLabel }}</span>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                    <div class="field">
                        <label for="boq-request-remark">What did the client say? *</label>
                        <textarea id="boq-request-remark" name="remark" rows="2" maxlength="2000" form="{{ $sendFormId }}" required placeholder="e.g. Confirmed on call: make the BOQ and quotation for the 3BHK">{{ $sending ? old('remark') : '' }}</textarea>
                    </div>
                @else
                    <p class="muted">The visit is approved and the client said yes on site. Add a note for the BOQ team if it helps.</p>
                    <div class="field">
                        <label for="boq-request-remark">Note for the BOQ team <span class="muted">(optional)</span></label>
                        <textarea id="boq-request-remark" name="remark" rows="2" maxlength="2000" form="{{ $sendFormId }}">{{ $sending ? old('remark') : '' }}</textarea>
                    </div>
                @endif
            </div>

            {{-- Side 2: BOQ on or off. --}}
            <div class="lead-boq-side" data-boq-side="switch">
                <h3 class="lead-boq-side-title"><span class="lead-boq-step" aria-hidden="true">2</span>BOQ</h3>
                @if($open !== null)
                    <p class="lead-boq-state is-on" data-boq-state="on"><span class="lead-boq-switch-track" aria-hidden="true"></span>BOQ is on</p>
                    @if($boqRequest->canCancel())
                        <details class="lead-boq-request-cancel" @if($cancelling) open @endif>
                            <summary class="lead-boq-request-cancel-toggle">Turn BOQ off</summary>
                            <form method="post" action="{{ route('workspace.leads.boq-request.cancel', $leadRef) }}" class="stack" data-submit-once>
                                @csrf
                                <input type="hidden" name="form" value="boq-request-cancel">
                                <input type="hidden" name="tab" value="{{ $boqTab }}">
                                <div class="field">
                                    <label for="boq-request-cancel-reason">Why is BOQ turned off? *</label>
                                    <textarea id="boq-request-cancel-reason" name="reason" rows="2" maxlength="500" required placeholder="e.g. Client put the project on hold">{{ $cancelling ? old('reason') : '' }}</textarea>
                                </div>
                                @if($cancelling && $errors->any())<p class="field-error" role="alert">{{ $errors->first() }}</p>@endif
                                <div class="row"><x-button type="submit">Turn BOQ off</x-button></div>
                            </form>
                        </details>
                    @else
                        <p class="muted" data-boq-stays-on>{{ BoqRequests::HAS_BOQ_NOTICE }}</p>
                    @endif
                @elseif($boqRequest->listed)
                    <p class="lead-boq-state is-on" data-boq-state="on"><span class="lead-boq-switch-track" aria-hidden="true"></span>BOQ is on</p>
                    @if($boqRequest->hasBoq)
                        <p class="muted" data-boq-stays-on>{{ BoqRequests::HAS_BOQ_NOTICE }}</p>
                    @elseif($lead->archived_at === null)
                        @can('create', BoqCategory::class)
                            <form method="post" action="{{ route('workspace.leads.boq.transfer', $leadRef) }}" class="row" data-panel-mutation>
                                @csrf
                                <input type="hidden" name="transferred" value="0">
                                <x-button type="submit">Turn BOQ off</x-button>
                            </form>
                        @endcan
                    @endif
                @elseif($boqRequest->blocker !== null)
                    <p class="lead-boq-state" data-boq-state="off"><span class="lead-boq-switch-track" aria-hidden="true"></span>BOQ is off</p>
                    <p class="muted">BOQ can be turned on once the step on the left is clear.</p>
                @else
                    <p class="lead-boq-state" data-boq-state="off"><span class="lead-boq-switch-track" aria-hidden="true"></span>BOQ is off</p>
                    <form id="{{ $sendFormId }}" method="post" action="{{ route('workspace.leads.boq-request.store', $leadRef) }}" class="stack" data-submit-once>
                        @csrf
                        <input type="hidden" name="form" value="boq-request">
                        <input type="hidden" name="tab" value="{{ $boqTab }}">
                        @if($sending && $errors->any())<p class="field-error" role="alert">{{ $errors->first() }}</p>@endif
                        <div class="row"><x-button primary type="submit"><x-icon name="layers" />Turn BOQ on</x-button></div>
                        <small class="muted">The BOQ Lead gets this lead and gives it to a BOQ Maker.</small>
                    </form>
                @endif
            </div>
        </div>

        @if($cancelled !== null)
            <p class="muted lead-boq-request-history">BOQ was last turned off by {{ $cancelled->cancelled_by_name ?? 'a former team member' }} on {{ DisplayTime::format($cancelled->cancelled_at, 'd M Y, g:i a', true) }}: {{ $cancelled->cancel_reason }}</p>
        @endif

        @if($boqTab === 'commercial')
            {{-- BOQ work on this lead, for members who can read BOQs. --}}
            <div class="row" data-boq-links>
                @can('viewAny', BoqCategory::class)
                    @if($lead->boq_transferred_at !== null || $scopes->isNotEmpty())
                        <a class="button button-primary" href="{{ route('workspace.boq.lead', $leadRef) }}"><x-icon name="layers" />BOQs &amp; versions</a>
                    @endif
                @endcan
                @if($currentScope)
                    <a class="button" href="{{ route('workspace.boq.show', FriendlyUrl::ref($currentScope->url_reference ?? null, $currentScope->public_id, $lead->name, $currentScope->name)) }}">Open working BOQ</a>
                @endif
                @unless($conversion)
                    <x-button type="button" data-dialog-open="schedule-quotation"><x-icon name="clock" />Schedule quotation</x-button>
                @endunless
            </div>
            @if($scopes->where('public_id', '!=', $currentScope?->public_id)->isNotEmpty() || $quotations->isNotEmpty())
                <div class="ld-card-pane ld-entry-stack">
                    @foreach($scopes->where('public_id', '!=', $currentScope?->public_id) as $scope)
                        <div class="lead-detail-entry ld-pro-entry row">
                            <a href="{{ route('workspace.boq.show', FriendlyUrl::ref($scope->url_reference ?? null, $scope->public_id, $lead->name, $scope->name)) }}"><strong>{{ $scope->name }}</strong></a>
                            <x-badge>{{ ucfirst($scope->status) }}</x-badge>
                        </div>
                    @endforeach
                    @foreach($quotations as $quote)
                        <div class="lead-detail-entry ld-pro-entry lead-quotation-entry">
                            <div class="row">
                                <strong>{{ $quote->number }}</strong>
                                <x-badge :tone="$quote->status === 'accepted' ? 'success' : 'neutral'">{{ ucfirst(str_replace('_', ' ', $quote->status)) }}</x-badge>
                            </div>
                            <a class="button" href="{{ route('workspace.quotations.show', FriendlyUrl::quote($quote->public_id, $quote->number)) }}"><x-icon name="file" />View quotation</a>
                        </div>
                    @endforeach
                </div>
            @endif
            <p class="lead-conversion-notice">
                @if($conversion) Client and project created.
                @elseif($convertibleQuotation) Final quotation approved. Open the conversion form above to continue.
                @else Note: Convert to Client unlocks after a sent quotation is marked final.
                @endif
            </p>
        @endif
    </div>
</section>
