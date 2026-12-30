@use('App\Domain\Crm\LeadJourney')
@use('App\Domain\Crm\SiteVisitBadges')
@use('App\Support\DisplayTime')
@php
    $lead = fn (object $row): string => $row->lead_reference ?? $row->lead_public_id;
@endphp
<div class="wd-popup-body">
    <p class="wd-popup-banner">Showing the activity of <strong>{{ $member->name }}</strong> · {{ $member->role }} · {{ $period->label() }}</p>
    @if($rows->isEmpty())
        <x-empty-state title="No activity in this period">Choose another period on the dashboard to look further back.</x-empty-state>
    @else
        <ul class="wd-row-list">
            @foreach($rows as $row)
                @php($leadUrl = $access->leads ? route('workspace.leads.show', $lead($row)) : null)
                @if($row->kind === 'call')
                    @php([$call] = LeadJourney::formatCallAttempts([$row]))
                    <x-dashboard.row icon="phone" :name="$row->lead" label="Call" :href="$leadUrl" :note="DisplayTime::moment($row->moment)" :remark="$call->remark" :badge="$call->outcome" :tone="$call->outcome_tone" />
                @elseif($row->kind === 'follow_up')
                    @php($late = $row->state === 'open' && DisplayTime::parse($row->starts_at)->isPast())
                    <x-dashboard.row icon="calendar" :name="$row->lead" label="Follow-up" :href="$leadUrl" :note="DisplayTime::moment($row->moment).($row->title ? ' · '.Str::limit($row->title, 70) : '')"
                        :badge="$row->state === 'complete' ? 'Done' : ($late ? 'Overdue' : 'Planned')" :tone="$row->state === 'complete' ? 'success' : ($late ? 'danger' : 'neutral')" />
                @elseif($row->kind === 'visit')
                    @php($step = SiteVisitBadges::step($row))
                    <x-dashboard.row icon="pin" :name="$row->lead" label="Site visit" :href="$access->visits ? route('workspace.site-visits.show', [$lead($row), $row->public_id]) : $leadUrl"
                        :note="DisplayTime::moment($row->starts_at).($row->location ? ' · '.Str::limit($row->location, 70) : '').((int) $row->assignee_id === $member->id ? '' : ' · Visitor: '.($row->visitor ?? 'not assigned'))"
                        :badge="$step['label']" :tone="$step['tone']" />
                @else
                    <x-dashboard.row icon="calculator" :name="$row->lead" label="BOQ" :href="route('workspace.boq.lead', $lead($row))" :note="DisplayTime::moment($row->moment).' · '.Str::limit($row->boq, 70)"
                        :badge="match ($row->quotation) { null => 'Being built', 'draft' => 'Quotation draft', 'accepted' => 'Final', 'rejected' => 'Rejected', default => 'Quotation sent' }"
                        :tone="match ($row->quotation) { null, 'draft' => 'neutral', 'rejected' => 'danger', default => 'success' }" />
                @endif
            @endforeach
        </ul>
    @endif
</div>
<x-dashboard.popup-foot :shown="$rows->count()" :total="$total" of="activity">
    @if($access->visits && in_array($member->kind, ['survey', 'both'], true))
        <a class="button {{ $access->team ? '' : 'button-primary' }}" href="{{ route('workspace.site-visits.index', ['visitor' => $member->public_id]) }}">Open site visits</a>
    @elseif($access->team && $member->kind === 'calling')
        <a class="button" href="{{ route('workspace.worked-leads.index', ['rep' => $member->public_id]) }}">Open worked leads</a>
    @elseif($access->boq && ! $access->team)
        <a class="button button-primary" href="{{ route('workspace.boq.index') }}">Open BOQs</a>
    @endif
    @if($access->team)<a class="button button-primary" href="{{ route('workspace.activity.index', ['user' => $member->public_id]) }}">See full activity</a>@endif
</x-dashboard.popup-foot>
