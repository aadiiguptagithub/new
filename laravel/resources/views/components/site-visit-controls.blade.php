@props(['task', 'canWork' => false, 'compact' => false, 'reportFormId' => null, 'idPrefix' => '', 'modalUrl' => null, 'iconOnly' => false])
@php
    // Start, Reached and Submit are for whoever goes on site: the assigned visitor, or the Owner.
    $canExecuteFieldStep = $task && app(\App\Domain\Crm\SiteVisitWorkflow::class)->canRunVisit(request()->attributes->get('membership'), $task);
    $report = $task ? (json_decode($task->visit_report ?? '{}', true) ?: []) : [];
    $confirmation = is_array($report['confirmation'] ?? null) ? $report['confirmation'] : null;
    $confirmStatus = $confirmation['status'] ?? null;
    $isConfirmed = $confirmStatus === 'confirmed';
    $started = $task && ! empty($task->visit_started_at);
    $reached = is_array($report['reached_location'] ?? null);
    $confirmLabel = $confirmStatus === 'reconfirm' ? 'Re-confirm visit' : 'Confirmation';
    $confirmDialogId = $task ? ($idPrefix !== '' ? $idPrefix : '').'sv-confirm-'.$task->public_id : null;
    $defaultRescheduleIst = $task && ! empty($task->starts_at)
        ? \Carbon\CarbonImmutable::parse((string) $task->starts_at, 'UTC')->setTimezone('Asia/Kolkata')->addDay()->format('Y-m-d\TH:i')
        : \Carbon\CarbonImmutable::now('Asia/Kolkata')->addDay()->setTime(11, 0)->format('Y-m-d\TH:i');
@endphp
@if($canWork && $task && $task->state === 'open' && empty($task->visit_submitted_at))
    <div class="sv-control-group {{ $compact ? 'sv-control-group--compact' : '' }}">
        @if(! $started)
            @if($isConfirmed)
                @if($canExecuteFieldStep)
                    <form method="post" action="{{ route('workspace.site-visits.workflow', [$task->lead_public_id, $task->public_id, 'start']) }}" class="sv-visit-control-form {{ $compact ? 'sv-visit-control-form--compact' : '' }}" data-submit-once data-sv-gps-attach data-sv-gps-required="1" @if($modalUrl) data-sv-open-in-modal="{{ $modalUrl }}" @endif>
                        @csrf
                        <input type="hidden" name="gps_lat" value="">
                        <input type="hidden" name="gps_lng" value="">
                        <input type="hidden" name="gps_accuracy" value="">
                        <button type="submit" class="button button-primary sv-visit-control" data-visit-start><x-icon name="pin" />Start visit</button>
                    </form>
                @endif
                <button type="button" @class(['button sv-confirm-trigger is-confirmed', 'button-icon' => $iconOnly]) data-dialog-open="{{ $confirmDialogId }}" title="{{ $iconOnly ? 'Confirmed. ' : '' }}Update confirmation (last-minute reschedule or cancel)" @if($iconOnly) aria-label="Confirmed. Update confirmation" @endif>
                    <x-icon name="check" />@unless($iconOnly)Confirmed <x-icon name="edit" class="icon-inline" />@endunless
                </button>
            @else
                <button type="button" @class(['button button-primary sv-confirm-trigger', 'button-icon' => $iconOnly]) data-dialog-open="{{ $confirmDialogId }}" data-visit-confirm @if($iconOnly) title="{{ $confirmLabel }}" aria-label="{{ $confirmLabel }}" @endif>
                    <x-icon name="phone" />@unless($iconOnly){{ $confirmLabel }}@endunless
                </button>
            @endif
        @elseif(! $reached)
            @if($canExecuteFieldStep)
                <form method="post" action="{{ route('workspace.site-visits.workflow', [$task->lead_public_id, $task->public_id, 'reach']) }}" class="sv-visit-control-form {{ $compact ? 'sv-visit-control-form--compact' : '' }}" data-submit-once data-sv-gps-attach data-sv-gps-required="1" @if($modalUrl) data-sv-open-in-modal="{{ $modalUrl }}" @endif>
                    @csrf
                    <input type="hidden" name="gps_lat" value="">
                    <input type="hidden" name="gps_lng" value="">
                    <input type="hidden" name="gps_accuracy" value="">
                    @include('workspace.leads.visit-reach-reason')
                    <button type="submit" class="button button-primary sv-visit-control sv-reach-btn" data-visit-reach><x-icon name="location" />Reached site</button>
                </form>
            @else
                <span class="sv-gps-badge sv-gps-badge--pending">In transit (awaiting Reached)</span>
            @endif
        @else
            @if(! $canExecuteFieldStep)
                <span class="sv-gps-badge sv-gps-badge--pending">On site (awaiting Final Submit)</span>
            @elseif($reportFormId)
                <button type="submit" form="{{ $reportFormId }}" class="button button-primary sv-visit-control" data-visit-stop><x-icon name="check" />Stop &amp; Submit</button>
            @else
                <form method="post" action="{{ route('workspace.site-visits.workflow', [$task->lead_public_id, $task->public_id, 'submit']) }}" class="sv-visit-control-form {{ $compact ? 'sv-visit-control-form--compact' : '' }}" data-submit-once data-sv-gps-attach data-sv-gps-required="1" @if($modalUrl) data-sv-open-in-modal="{{ $modalUrl }}" @endif data-confirm="Stop this visit and submit saved data for review? The report and files will become read-only.">
                    @csrf
                    <input type="hidden" name="gps_lat" value="">
                    <input type="hidden" name="gps_lng" value="">
                    <input type="hidden" name="gps_accuracy" value="">
                    <button type="submit" class="button button-primary sv-visit-control" data-visit-stop><x-icon name="check" />Stop &amp; Submit</button>
                </form>
            @endif
        @endif
    </div>

    @if(! $started && $confirmDialogId)
        <dialog id="{{ $confirmDialogId }}" class="sv-confirm-dialog" aria-labelledby="{{ $confirmDialogId }}-title">
            <form method="post" action="{{ route('workspace.site-visits.workflow', [$task->lead_public_id, $task->public_id, 'confirm']) }}" class="sv-confirm-form" data-sv-confirm-form data-submit-once @if($modalUrl) data-sv-open-in-modal="{{ $modalUrl }}" @endif>
                @csrf
                <header class="sv-confirm-head">
                    <div>
                        <span class="sv-sm-eyebrow">Pre-visit check</span>
                        <h3 id="{{ $confirmDialogId }}-title">Visit Confirmation</h3>
                    </div>
                    <button type="button" class="button sv-confirm-close" data-dialog-close aria-label="Close"><x-icon name="close" class="icon-inline" /></button>
                </header>

                <div class="sv-confirm-body">
                    <div class="sv-confirm-field">
                        <span class="sv-confirm-label">1. Confirmation status *</span>
                        <div class="sv-confirm-pills">
                            @foreach(\App\Domain\Crm\SiteVisitWorkflow::CONFIRMATION_STATUSES as $sKey => $sLabel)
                                <label class="sv-confirm-pill sv-confirm-pill--{{ $sKey }}">
                                    <input type="radio" name="confirm_status" value="{{ $sKey }}" @checked(($confirmStatus ?? 'confirmed') === $sKey) data-sv-confirm-status required>
                                    <span>{{ $sLabel }}</span>
                                </label>
                            @endforeach
                        </div>
                    </div>

                    <div class="sv-confirm-field">
                        <span class="sv-confirm-label">2. Contact method *</span>
                        <div class="sv-confirm-methods">
                            @foreach(\App\Domain\Crm\SiteVisitWorkflow::CONFIRMATION_METHODS as $mKey => $mLabel)
                                <label class="sv-confirm-pill">
                                    <input type="radio" name="confirm_method" value="{{ $mKey }}" @checked(($confirmation['method'] ?? 'call') === $mKey) required>
                                    <span>{{ $mLabel }}</span>
                                </label>
                            @endforeach
                        </div>
                    </div>

                    <div class="sv-confirm-grid">
                        <label class="field">Reason
                            <select name="confirm_reason" data-sv-confirm-reason>
                                @foreach(\App\Domain\Crm\SiteVisitWorkflow::CONFIRMATION_REASONS as $reasonOpt)
                                    <option value="{{ $reasonOpt }}">{{ $reasonOpt }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="field">Manual reason (optional)
                            <input type="text" name="custom_reason" maxlength="255" placeholder="Type custom reason if needed…" data-sv-confirm-custom>
                        </label>
                    </div>

                    <div class="sv-confirm-reschedule" data-sv-confirm-reschedule hidden>
                        <strong>Reschedule appointment</strong>
                        <div class="sv-confirm-grid">
                            <label class="field">New date &amp; time (IST) *
                                <input type="datetime-local" name="starts_at" value="{{ $defaultRescheduleIst }}" data-sv-reschedule-dt data-dtp-earliest="today" disabled>
                            </label>
                            <label class="field">Property location *
                                <input type="text" name="location" maxlength="255" value="{{ $task->location ?? '' }}" data-sv-reschedule-loc disabled>
                            </label>
                        </div>
                    </div>

                    <label class="field">Remarks / notes (optional)
                        <textarea name="confirm_notes" rows="2" maxlength="2000" placeholder="Client response, alternate time, or gate instructions…"></textarea>
                    </label>
                </div>

                <footer class="sv-confirm-foot">
                    <button type="button" class="button" data-dialog-close>Close</button>
                    <button type="submit" class="button button-primary" data-sv-confirm-submit>Save confirmation</button>
                </footer>
            </form>
        </dialog>
    @endif
@endif
