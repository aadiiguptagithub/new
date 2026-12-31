@use('App\Domain\Crm\LeadFormCard')
@use('App\Domain\Crm\LeadJourney')
@use('App\Domain\Crm\LeadSource')
@use('App\Domain\WhatsApp\WhatsAppModule')
@use('App\Support\DisplayTime')
@use('Illuminate\Support\Str')
{{-- Who the lead is and how to reach them: the first cell of a line in Leads, Archive and Worked Leads. Takes the lead with its
     intake and journey, and "from": the list a call is logged from. --}}
@php
    $waNumber = WhatsAppModule::ofLead($entry->phone, $intake['whatsapp'] ?? null);
    $subCount = max(1, (int) ($entry->submission_count ?? 1));
    $altEmails = array_values(array_filter(json_decode((string) ($entry->alternate_emails ?? '[]'), true) ?: []));
    $altPhones = array_values(array_filter(json_decode((string) ($entry->alternate_phones ?? '[]'), true) ?: []));
    $sourceEnum = LeadSource::tryFrom((string) $entry->source) ?? LeadSource::Unknown;
    $sourceChipText = match ($sourceEnum) {
        LeadSource::Meta, LeadSource::Facebook, LeadSource::Instagram => 'META',
        LeadSource::GoogleAds => 'GOOGLE',
        LeadSource::OrganicWebsite => 'WEBSITE',
        LeadSource::WhatsApp => 'WHATSAPP',
        LeadSource::Referral => 'REFERRAL',
        LeadSource::Manual => 'MANUAL',
        LeadSource::Unknown => 'DIRECT',
    };
    $platformCode = strtoupper((string) ($intake['source_platform'] ?? ''));
    $platformChipLabel = match ($platformCode) {
        'WIDGET' => 'POPUP WIDGET',
        'WORDPRESS' => 'WORDPRESS',
        default => null,
    };
    $rawWebsitePage = is_string($intake['website_page'] ?? null) ? trim($intake['website_page']) : '';
    $pageIsLink = preg_match('#\Ahttps?://[^/]#i', $rawWebsitePage) === 1;
    $formCard = LeadFormCard::of($entry, $intake);
    $sourceName = $sourceEnum === LeadSource::Instagram ? 'Meta' : $sourceEnum->label();
    $sourceClass = 'ld-source-badge ld-src-'.str_replace('_', '-', $sourceEnum->value);
    $callAttemptsList = $journey->call_attempts ?? [];
    $callAttemptsCount = (int) ($journey->call_attempts_count ?? count($callAttemptsList));
    $latestCallAttempt = $journey->latest_call_attempt ?? ($callAttemptsList[count($callAttemptsList) - 1] ?? null);
    // The hover cards show the newest five; "View more" opens the full history on the lead page.
    $recentCallAttempts = array_slice(array_reverse($callAttemptsList), 0, LeadJourney::CARD_LIMIT);
@endphp
<th scope="row" class="ld-lead-cell" data-lead-col="lead">
    <div class="client-person ld-person-wrap">
        <div class="ld-person-body">
            <div class="ld-identity-line">
                <a class="ld-name-link" href="{{ $leadUrl }}"><strong>{{ $entry->name }}</strong></a>
                <span
                    class="ld-count-chip {{ $subCount > 1 ? 'is-repeat' : '' }}"
                    title="Submitted {{ $subCount }} {{ Str::plural('time', $subCount) }}"
                >{{ $subCount }}</span>
                {{-- Pointing at the source, or pressing it, opens everything the form brought. --}}
                @if(LeadFormCard::hasOrigin($formCard))
                    <div class="ld-form-tip-wrap">
                        <button type="button" class="{{ $sourceClass }}" aria-label="Lead source · {{ $sourceName }}, form details">{{ $sourceChipText }}</button>
                        <div class="ld-visit-tooltip ld-history-card ld-form-card" role="group" aria-label="Form details of {{ $entry->name }}">
                            <div class="ld-vtip-head">
                                <strong>Form details</strong>
                                <span class="ld-vtip-badge is-pending">{{ $sourceChipText }}</span>
                            </div>
                            <div class="ld-vtip-list">
                                @foreach($formCard as $heading => $lines)
                                    <section>
                                        <h4>{{ $heading }}</h4>
                                        <dl @class(['is-answers' => $heading === LeadFormCard::ANSWERS])>
                                            @foreach($lines as $line)
                                                @if($line['question'] !== null)<dt>{{ $line['question'] }}</dt>@endif<dd>@if($pageIsLink && $line['question'] === LeadFormCard::PAGE)<a href="{{ $rawWebsitePage }}" target="_blank" rel="noopener noreferrer" data-no-soft-nav>{{ $line['answer'] }} {!! $icons['external'] !!}</a>@else{{ $line['answer'] }}@endif</dd>
                                            @endforeach
                                        </dl>
                                    </section>
                                @endforeach
                            </div>
                            <a class="ld-vtip-more" href="{{ $leadUrl }}">Open lead details</a>
                        </div>
                    </div>
                @else
                    <span title="Lead source · {{ $sourceName }}" class="{{ $sourceClass }}">{{ $sourceChipText }}</span>
                @endif
                @if($sourceEnum === LeadSource::Facebook)
                    <span class="ld-network">{{ $sourceEnum->label() }}</span>
                @endif
                @if($platformChipLabel)
                    <span class="ld-source-badge ld-plat-{{ strtolower($platformCode) }}">{{ $platformChipLabel }}</span>
                @endif
                @if(! empty($entry->archived_at))
                    <span class="ld-source-badge ld-src-manual" title="Archived {{ DisplayTime::format($entry->archived_at, 'd M Y, g:i a') }}">ARCHIVED</span>
                @endif
                @if($callAttemptsCount > 0 && $latestCallAttempt)
                    @php
                        $attemptToneClass = 'is-'.str_replace('_', '-', (string) $latestCallAttempt->status);
                        $latestBadgeTone = match ($latestCallAttempt->status) {
                            'picked' => 'is-complete',
                            'follow_up' => 'is-pending',
                            'rejected' => 'is-overdue',
                            default => 'is-not-picked',
                        };
                    @endphp
                    <div class="ld-visit-tip-wrap ld-attempt-tip-wrap">
                        <button
                            type="button"
                            class="ld-attempt-chip {{ $attemptToneClass }}"
                            data-dialog-open="log-call-drawer"
                            data-drawer-url="{{ route('workspace.leads.call.drawer', ['lead' => $leadRef, 'from' => $from]) }}"
                            data-drawer-title="Log call"
                            @if($entry->phone) data-dial-phone="{{ $entry->phone }}" @endif
                        >{{ $callAttemptsCount }} {{ Str::plural('call', $callAttemptsCount) }} · {{ $latestCallAttempt->chip_label }}</button>
                        <div class="ld-visit-tooltip ld-history-card" role="group" aria-label="Call attempts for {{ $entry->name }}">
                            <div class="ld-vtip-head">
                                <strong>Call Attempts ({{ $callAttemptsCount }})</strong>
                                <span class="ld-vtip-badge {{ $latestBadgeTone }}">{{ $latestCallAttempt->chip_label }}</span>
                            </div>
                            <div class="ld-vtip-list">
                                @foreach($recentCallAttempts as $att)
                                    @php
                                        $attBadgeClass = match ($att->status) {
                                            'picked' => 'is-complete',
                                            'follow_up' => 'is-pending',
                                            'rejected' => 'is-overdue',
                                            default => 'is-not-picked',
                                        };
                                    @endphp
                                    <div class="ld-vtip-item">
                                        <div class="ld-vtip-copy">
                                            <strong>{{ $att->ordinal }} · {{ $att->detail_label }}</strong>
                                            <small>{{ $att->at_ist }}</small>
                                            @if(! empty($att->remark))
                                                <small class="ld-vtip-remark">“{{ Str::limit($att->remark, 85) }}”</small>
                                            @endif
                                        </div>
                                        <span class="ld-vtip-badge {{ $attBadgeClass }}">{{ $att->chip_label }}</span>
                                    </div>
                                @endforeach
                            </div>
                            <a class="ld-vtip-more" href="{{ $conversationUrl }}#lead-call-history">View more{{ $callAttemptsCount > count($recentCallAttempts) ? ' (+'.($callAttemptsCount - count($recentCallAttempts)).')' : '' }}</a>
                        </div>
                    </div>
                    {{-- The chip says how the call ended; this names the outcome the caller chose, when it says more. --}}
                    @if($latestCallAttempt->outcome !== $latestCallAttempt->chip_label)
                        <span class="ld-outcome-chip is-{{ $latestCallAttempt->outcome_tone }}" data-last-call-outcome title="Outcome of the last call · {{ $latestCallAttempt->at_ist }}">{{ $latestCallAttempt->outcome }}</span>
                    @endif
                @else
                    <button
                        type="button"
                        class="ld-attempt-chip is-zero"
                        data-dialog-open="log-call-drawer"
                        data-drawer-url="{{ route('workspace.leads.call.drawer', ['lead' => $leadRef, 'from' => $from]) }}"
                        data-drawer-title="Log call"
                        @if($entry->phone) data-dial-phone="{{ $entry->phone }}" @endif
                        title="No calls yet — click to log 1st call"
                    >0 calls</button>
                @endif
            </div>

            <div class="ld-contact-line">
                @if($entry->phone)
                    {!! $icons['line-phone'] !!}<span class="ld-phone-text">{{ $entry->phone }}</span>
                    @if(count($altPhones) > 0)
                        <span class="ld-alt-pill" title="Alternate phone(s): {{ implode(', ', $altPhones) }}">+{{ count($altPhones) }} alt no.</span>
                    @endif
                @endif
                @if($entry->phone && $entry->email)
                    <span class="ld-dot-sep" aria-hidden="true">·</span>
                @endif
                @if($entry->email)
                    <span class="ld-email-text" title="{{ $entry->email }}">{{ $entry->email }}</span>
                    @if(count($altEmails) > 0)
                        <span class="ld-alt-pill" title="Alternate email(s): {{ implode(', ', $altEmails) }}">+{{ count($altEmails) }} alt email</span>
                    @endif
                @endif
                @if(! $entry->phone && ! $entry->email)
                    <span class="muted">No contact saved</span>
                @endif
            </div>

            <div class="ld-meta-line">
                @if($journey)
                    <x-lead-journey :journey="$journey" compact />
                    <span class="ld-dot-sep" aria-hidden="true">·</span>
                @endif
                {!! $icons['line-calendar'] !!}
                <span class="ld-submit-line">
                    {{ DisplayTime::format($entry->created_at, 'd M Y, g:i a') }}@if($subCount > 1 && ! empty($entry->last_submitted_at)) · Latest {{ DisplayTime::format($entry->last_submitted_at, 'd M, g:i a') }}@endif
                </span>
            </div>

            @if(isset($mobileStatusName) || ! empty($mobileFollowLabel) || ! empty($mobileOwnerName))
                <div class="m-lead-summary" aria-label="Lead summary">
                    @if(! empty($mobileStatusName))
                        <span class="m-lead-status {{ isset($dotTone) ? 'is-'.$dotTone : '' }}">{{ $mobileStatusName }}</span>
                    @endif
                    @if(! empty($mobileFollowLabel))
                        <span class="m-lead-follow {{ $mobileFollowTone ?? '' }}">{{ $mobileFollowLabel }}</span>
                    @endif
                    @if(! empty($mobileOwnerName))
                        <span class="m-lead-owner">· {{ $mobileOwnerName }}</span>
                    @endif
                </div>
            @endif
        </div>

        <x-lead-quick-actions class="ld-hover-actions" :name="$entry->name" :phone="$entry->phone" :whatsapp="$waNumber" :lead="$leadRef" :from="$from" />
    </div>
</th>
