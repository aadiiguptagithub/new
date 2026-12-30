{{-- "Log call" of the BOQ team and the site visit team: picked or not, how it went, a remark. The full panel with lead
     status and follow-ups belongs to Sales, Manager and Owner: workspace.leads.call-drawer-form. --}}
@use('App\Domain\Crm\TeamCalls')
@use('App\Support\DisplayTime')
@use('Illuminate\Support\Str')
@php
    $groups = ['picked' => ['Picked', TeamCalls::PICKED[$kind]], 'not_picked' => ['Not Picked', TeamCalls::NOT_PICKED]];
    $answer = old('answer', 'picked');
    $initials = Str::of((string) $lead->name)->explode(' ')->filter()->take(2)->map(fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1)))->implode('') ?: 'CL';
    $id = 'team-call-'.$lead->public_id;
@endphp
<form action="{{ route('workspace.team-calls.store', $lead->public_id) }}" method="post" class="stack team-call-form" data-submit-once data-panel-mutation>
    @csrf
    <input type="hidden" name="from" value="{{ $from }}">
    <input type="hidden" name="request_key" value="{{ old('request_key', (string) Str::uuid()) }}">
    <div class="v61-call-lead-banner">
        <div class="v61-call-lead-meta">
            <span class="v61-call-avatar" aria-hidden="true">{{ $initials }}</span>
            <div>
                <div class="v61-call-lead-title"><strong>{{ $lead->name }}</strong><span class="v61-attempt-pill">{{ TeamCalls::TITLES[$kind] }}</span></div>
                <span class="v61-call-phone">{{ $lead->phone ?: 'No phone saved' }}</span>
            </div>
        </div>
        @if($lead->phone)
            <a class="button button-primary v61-dial-btn" href="tel:{{ preg_replace('/[^0-9+]/', '', $lead->phone) }}"><x-icon name="phone" />Dial now</a>
        @endif
    </div>

    @if($calls->isNotEmpty())
        <details class="v61-prev-calls">
            <summary class="v61-prev-calls-summary">
                <span>Previous calls ({{ $calls->count() }})</span>
                <span class="ld-vtip-badge {{ $calls->first()->picked ? 'is-complete' : 'is-not-picked' }}">Last: {{ $calls->first()->status }}</span>
            </summary>
            <div class="ld-vtip-list v61-prev-calls-list">
                @foreach($calls as $call)
                    <div class="ld-vtip-item">
                        <div class="ld-vtip-copy">
                            <strong>{{ $call->status }}</strong>
                            <small>{{ DisplayTime::format($call->created_at, 'd M Y, g:i a', true) }} · {{ $call->author_name ?? 'A former team member' }}</small>
                            @if($call->body)<small class="ld-vtip-remark">“{{ Str::limit($call->body, 160) }}”</small>@endif
                        </div>
                        <span class="ld-vtip-badge {{ $call->picked ? 'is-complete' : 'is-not-picked' }}">{{ $call->picked ? 'Picked' : 'Not picked' }}</span>
                    </div>
                @endforeach
            </div>
        </details>
    @endif

    <section class="lead-call-section stack v61-clean-card">
        <span class="v61-step-label" id="{{ $id }}-label">1. Call status</span>
        <div class="v61-conn-tabs v61-conn-tabs-full" role="radiogroup" aria-labelledby="{{ $id }}-label">
            @foreach($groups as $value => [$label])
                <label class="v61-conn-tab"><input class="chip-input" type="radio" name="answer" value="{{ $value }}" @checked($answer === $value) required>
                    <span class="v61-conn-dot" data-tone="{{ $value === 'picked' ? 'green' : 'red' }}" aria-hidden="true"></span>{{ $label }}</label>
            @endforeach
        </div>
        @foreach($groups as $value => [$label, $statuses])
            <div class="chip-options v61-outcome-chips" data-team-call="{{ $value }}" role="radiogroup" aria-label="{{ $label }}: how the call went">
                @foreach($statuses as $index => $status)
                    <label class="chip v61-outcome-chip"><input class="chip-input" type="radio" name="{{ $value }}_status" value="{{ $status }}" @checked(old($value.'_status', $statuses[0]) === $status)>{{ $status }}</label>
                @endforeach
            </div>
        @endforeach
        @error('picked_status')<p class="field-error">{{ $message }}</p>@enderror
        @error('not_picked_status')<p class="field-error">{{ $message }}</p>@enderror
    </section>

    <section class="lead-call-section stack v61-clean-card">
        <label class="field"><span class="v61-step-label">2. Remark</span>
            <textarea name="remark" rows="3" maxlength="2000" placeholder="{{ $kind === TeamCalls::VISIT ? 'What the client said about the visit' : 'What the client said about the BOQ' }}">{{ old('remark') }}</textarea>
        </label>
        @error('remark')<p class="field-error">{{ $message }}</p>@enderror
        <p class="muted">{{ $kind === TeamCalls::VISIT ? 'This saves the call only. Confirm or move the visit with its own buttons.' : 'This saves the call only. The status of the lead stays with Sales.' }}</p>
    </section>

    <div class="row v61-call-footer">
        <x-button type="button" data-dialog-close>Cancel</x-button>
        <x-button primary type="submit">Save call</x-button>
    </div>
</form>
