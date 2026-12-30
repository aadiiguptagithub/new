@use('App\Domain\Crm\LeadJourney')
@use('Carbon\CarbonImmutable')
@props(['journey', 'compact' => false, 'statusName' => null])
@php
    $current = LeadJourney::current($journey);
    $visitStatus = LeadJourney::siteVisitStatus($journey);
    $callCount = (int) ($journey->call_attempts_count ?? 0);
    $callAttempts = is_array($journey->call_attempts ?? null) ? $journey->call_attempts : [];
    $latestCall = $journey->latest_call_attempt ?? null;
    $visitList = collect($journey->site_visits ?? []);
    $totalVisits = (int) ($journey->total_site_visits ?? $visitList->count());
    $completedVisits = (int) ($journey->completed_site_visits ?? 0);
    $overdueVisits = 0;
    $pendingVisits = 0;
    $cancelledVisits = 0;
    $visitDue = ! empty($journey->next_site_visit) ? CarbonImmutable::parse($journey->next_site_visit, 'UTC')->getTimestampMs() : null;
    foreach ($visitList as $vRow) {
        $vState = (string) ($vRow->state ?? 'open');
        if ($vState === 'complete') {
            continue;
        }
        if ($vState === 'cancelled') {
            $cancelledVisits++;
            continue;
        }
        $vStartIst = CarbonImmutable::parse((string) $vRow->starts_at, 'UTC')->setTimezone('Asia/Kolkata');
        if ($vStartIst->addMinutes(\App\Domain\Crm\SiteVisitWorkflow::OVERDUE_GRACE_MINUTES)->isPast()) {
            $overdueVisits++;
        } else {
            $pendingVisits++;
        }
    }
    $boqsCount = (int) ($journey->boqs ?? 0);
    $quotesCount = (int) ($journey->quotations_count ?? 0);
    $latestQuoteStatus = (string) ($journey->latest_quotation_status ?? '');
    $latestQuoteNumber = (string) ($journey->latest_quotation_number ?? '');
    $isConverted = (int) ($journey->converted ?? 0) > 0;

    $steps = LeadJourney::indicators($journey);
    $details = array_map(fn ($step) => $step['label'], $steps);
    if ($callCount > 0) {
        $details[1] = 'Call recorded · '.$details[1];
    }
    if ($steps[2]['state'] === 'overdue') {
        $details[2] = 'Visit scheduled · Overdue';
    }
    $complete = [
        1 => $steps[1]['state'] === 'picked',
        2 => in_array($steps[2]['state'], ['completed', 'skipped'], true),
        3 => $steps[3]['state'] === 'final',
        4 => $isConverted,
    ];
@endphp
@if($compact)
    <div class="lead-progress-dots" role="img" tabindex="0" aria-label="{{ implode(' · ', $details) }}" title="{{ implode(' · ', $details) }}">
        @foreach(LeadJourney::STAGES as $stage => $name)
            <span class="lead-progress-dot journey-{{ $steps[$stage]['tone'] }}" data-step="{{ $steps[$stage]['state'] }}" @if($stage === 2 && $visitDue) data-visit-deadline="{{ $visitDue }}" @endif title="{{ $name }} · {{ $details[$stage] }}" aria-hidden="true"></span>
        @endforeach
    </div>
@else
    <div class="lead-detail-journey">
        <div class="row lead-detail-journey-heading"><strong>Lead journey</strong><div class="row"><small class="ld-journey-hint">Hover stage for summary</small><span class="ld-journey-pill">Stage {{ $current }} of 4</span></div></div>
        <ol>
            @foreach(LeadJourney::STAGES as $stage => $name)
                <li @if($stage === $current) aria-current="step" @endif @class(['lead-stage-done' => $complete[$stage], 'ld-jstep-item', 'is-edge-right' => $stage === 4, 'is-edge-left' => $stage === 1]) tabindex="0">
                    <span class="lead-journey-marker journey-{{ $steps[$stage]['tone'] }}" data-step="{{ $steps[$stage]['state'] }}" @if($stage === 2 && $visitDue) data-visit-deadline="{{ $visitDue }}" @endif aria-hidden="true">@if($complete[$stage])<x-icon name="check" />@else{{ $stage }}@endif</span>
                    <span class="lead-journey-name">{{ $name }}</span>
                    @isset($details[$stage])<small class="lead-journey-sub">{{ $details[$stage] }}</small>@endisset

                    <div class="ld-journey-tooltip" role="tooltip">
                        @if($stage === 1)
                            <div class="ld-vtip-head">
                                <strong>Call attempts ({{ $callCount }})</strong>
                                <div class="ld-vtip-stats">
                                    @if($latestCall)
                                        <span class="ld-vtip-badge {{ match ($latestCall->status) { 'not_picked' => 'is-not-picked', 'rejected' => 'is-overdue', 'follow_up' => 'is-pending', default => 'is-complete' } }}">{{ $latestCall->chip_label }}</span>
                                    @else
                                        <span class="ld-vtip-badge is-not-picked">No call yet</span>
                                    @endif
                                </div>
                            </div>
                            @if($callCount > 0)
                                @php
                                    $pickedCalls = collect($callAttempts)->where('status', 'picked')->count();
                                    $followUpCalls = collect($callAttempts)->where('status', 'follow_up')->count();
                                    $missedCalls = collect($callAttempts)->where('status', 'not_picked')->count();
                                @endphp
                                <div class="ld-jtip-pills">
                                    @if($pickedCalls > 0)<span class="ld-vtip-badge is-complete">{{ $pickedCalls }} Picked</span>@endif
                                    @if($followUpCalls > 0)<span class="ld-vtip-badge is-pending">{{ $followUpCalls }} Follow-up</span>@endif
                                    @if($missedCalls > 0)<span class="ld-vtip-badge is-not-picked">{{ $missedCalls }} Not picked</span>@endif
                                </div>
                                <div class="ld-vtip-list">
                                    @foreach(array_slice(array_reverse($callAttempts), 0, 3) as $cAtt)
                                        <div class="ld-vtip-item">
                                            <div class="ld-vtip-copy">
                                                <strong>{{ $cAtt->ordinal }} · {{ $cAtt->detail_label }}</strong>
                                                <small>{{ $cAtt->at_ist }}</small>
                                                @if(! empty($cAtt->remark))
                                                    <small class="ld-vtip-remark">“{{ \Illuminate\Support\Str::limit($cAtt->remark, 68) }}”</small>
                                                @endif
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            @else
                                <p class="ld-jtip-empty">No calls recorded yet. Click <strong>Call</strong> above to log the first attempt.</p>
                            @endif
                            @if(! empty($journey->next_follow_up))
                                <div class="ld-jtip-foot">Next follow-up: <strong>{{ CarbonImmutable::parse((string) $journey->next_follow_up, 'UTC')->setTimezone('Asia/Kolkata')->format('d M Y, g:i a') }} IST</strong></div>
                            @endif
                        @elseif($stage === 2)
                            <div class="ld-vtip-head">
                                <strong>Site visits ({{ $totalVisits }})</strong>
                                <div class="ld-vtip-stats">
                                    <span class="ld-vtip-badge {{ $overdueVisits > 0 ? 'is-overdue' : ($pendingVisits > 0 ? 'is-pending' : ($completedVisits > 0 ? 'is-complete' : 'is-not-picked')) }}">{{ $steps[2]['label'] }}</span>
                                </div>
                            </div>
                            @if($totalVisits > 0)
                                <div class="ld-jtip-pills">
                                    @if($pendingVisits > 0)<span class="ld-vtip-badge is-pending">{{ $pendingVisits }} Scheduled</span>@endif
                                    @if($overdueVisits > 0)<span class="ld-vtip-badge is-overdue">{{ $overdueVisits }} Overdue</span>@endif
                                    @if($completedVisits > 0)<span class="ld-vtip-badge is-complete">{{ $completedVisits }} Completed</span>@endif
                                    @if($cancelledVisits > 0)<span class="ld-vtip-badge is-not-picked">{{ $cancelledVisits }} Cancelled</span>@endif
                                </div>
                                <div class="ld-vtip-list">
                                    @foreach($visitList->take(3) as $vIdx => $vRow)
                                        @php
                                            $vIst = CarbonImmutable::parse((string) $vRow->starts_at, 'UTC')->setTimezone('Asia/Kolkata');
                                            $vBadge = match (true) {
                                                ($vRow->state ?? '') === 'complete' => ['Completed', 'is-complete'],
                                                ($vRow->state ?? '') === 'cancelled' => ['Cancelled', 'is-not-picked'],
                                                $vIst->isPast() => ['Overdue', 'is-overdue'],
                                                default => ['Scheduled', 'is-pending'],
                                            };
                                        @endphp
                                        <div class="ld-vtip-item">
                                            <div class="ld-vtip-copy">
                                                <strong>{{ $vRow->title ?: 'Site visit #'.($vIdx + 1) }}</strong>
                                                <small>{{ $vIst->format('d M Y, g:i a') }} IST</small>
                                                @if(! empty($vRow->assignee_name) || ! empty($vRow->location))
                                                    <small class="ld-vtip-loc">{{ implode(' · ', array_filter([$vRow->assignee_name ?? null, ! empty($vRow->location) ? \Illuminate\Support\Str::limit((string) $vRow->location, 36) : null])) }}</small>
                                                @endif
                                            </div>
                                            <span class="ld-vtip-badge {{ $vBadge[1] }}">{{ $vBadge[0] }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            @elseif($visitStatus === 'No visit required')
                                <p class="ld-jtip-empty">Marked as <strong>No visit required</strong>. Proceed directly to BOQ &amp; Quotation.</p>
                            @else
                                <p class="ld-jtip-empty">No site visit scheduled yet. Schedule a visit or mark <strong>No visit required</strong>.</p>
                            @endif
                        @elseif($stage === 3)
                            <div class="ld-vtip-head">
                                <strong>BOQ &amp; Quotation</strong>
                                <div class="ld-vtip-stats">
                                    <span class="ld-vtip-badge {{ $latestQuoteStatus === 'accepted' ? 'is-complete' : ($latestQuoteStatus === 'sent' ? 'is-pending' : ($boqsCount > 0 ? 'is-not-picked' : 'is-not-picked')) }}">{{ $steps[3]['label'] }}</span>
                                </div>
                            </div>
                            <div class="ld-jtip-pills">
                                <span class="ld-vtip-badge is-pending">{{ $boqsCount }} {{ $boqsCount === 1 ? 'BOQ' : 'BOQs' }}</span>
                                <span class="ld-vtip-badge {{ $quotesCount > 0 ? 'is-complete' : 'is-not-picked' }}">{{ $quotesCount }} {{ $quotesCount === 1 ? 'Quotation' : 'Quotations' }}</span>
                                @if(! empty($journey->latest_quotation_is_final))
                                    <span class="ld-vtip-badge is-complete">Finalised</span>
                                @endif
                            </div>
                            <p class="ld-jtip-empty">
                                @if($latestQuoteNumber !== '')
                                    Latest quote: <strong>{{ $latestQuoteNumber }}</strong> ({{ ucfirst(str_replace('_', ' ', $latestQuoteStatus)) }}).
                                @elseif($boqsCount > 0)
                                    Scope BOQ created. Generate &amp; send a quotation from the <strong>BOQ &amp; quotation</strong> tab.
                                @elseif($steps[3]['state'] === 'requested')
                                    BOQ is on. The BOQ team has this lead in the BOQ Builder list.
                                @else
                                    No BOQ scope or quotation created yet.
                                @endif
                            </p>
                        @else
                            <div class="ld-vtip-head">
                                <strong>Final &amp; Conversion</strong>
                                <div class="ld-vtip-stats">
                                    <span class="ld-vtip-badge {{ $isConverted ? 'is-complete' : 'is-pending' }}">{{ $isConverted ? 'Converted' : ($statusName ?: 'Active lead') }}</span>
                                </div>
                            </div>
                            <div class="ld-jtip-pills">
                                @if($statusName)<span class="ld-vtip-badge is-pending">Status: {{ $statusName }}</span>@endif
                                <span class="ld-vtip-badge {{ $isConverted ? 'is-complete' : 'is-not-picked' }}">{{ $isConverted ? 'Client & Project active' : 'Not converted' }}</span>
                            </div>
                            <p class="ld-jtip-empty">
                                @if($isConverted)
                                    Lead converted to Client &amp; Project workspace.
                                @else
                                    Use <strong>Convert to Client</strong> after final quotation acceptance to create client &amp; project records.
                                @endif
                            </p>
                            @if(! empty($journey->last_worked_at))
                                <div class="ld-jtip-foot">Last worked: <strong>{{ CarbonImmutable::parse((string) $journey->last_worked_at, 'UTC')->setTimezone('Asia/Kolkata')->format('d M Y, g:i a') }} IST</strong></div>
                            @endif
                        @endif
                    </div>
                </li>
            @endforeach
        </ol>
    </div>
@endif