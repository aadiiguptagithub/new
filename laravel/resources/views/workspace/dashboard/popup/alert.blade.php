@use('App\Domain\Boq\BoqDesk')
@use('App\Domain\Crm\LeadSource')
@use('App\Domain\Crm\SiteVisitBadges')
@use('App\Support\DisplayTime')
<div class="wd-popup-body">
    @if($rows->isEmpty())
        <x-empty-state title="Nothing waits here">You are up to date.</x-empty-state>
    @else
        <ul class="wd-row-list">
            @foreach($rows as $row)
                @if($alert->rows === 'leads')
                    @php($lead = $row->url_reference ?? $row->public_id)
                    @php($url = route('workspace.leads.show', $lead))
                    <x-dashboard.row icon="user" :name="$row->name" :href="$url"
                        :label="$row->source === 'manual' ? 'Direct Studio' : (LeadSource::tryFrom($row->source)?->label() ?? ucfirst($row->source))"
                        :note="$alert->moment.' '.DisplayTime::moment($row->moment).' · '.($row->assignee_name ?? 'Not assigned')" :badge="$row->status">
                        <x-lead-quick-actions class="wd-row-actions" :name="$row->name" :phone="$row->phone" :whatsapp="$row->whatsapp" :lead="$access->opensLead($row->assignee_id) ? $lead : null" from="dashboard" />
                    </x-dashboard.row>
                @elseif($alert->rows === 'visits')
                    @php($step = SiteVisitBadges::step($row))
                    @php($lead = $row->lead_reference ?? $row->lead_public_id)
                    @php($url = $access->visits ? route('workspace.site-visits.show', [$lead, $row->public_id]) : route('workspace.leads.show', $lead))
                    <x-dashboard.row icon="pin" :name="$row->lead" :label="$row->visitor ?? 'Not assigned'"
                        :href="$url"
                        :note="DisplayTime::moment($row->starts_at).($row->location ? ' · '.Str::limit($row->location, 70) : '')" :badge="$step['label']" :tone="$step['tone']">
                        <x-lead-quick-actions class="wd-row-actions" :name="$row->lead" :phone="$row->phone" :whatsapp="$row->whatsapp" :lead="$access->opensLead($row->lead_assignee_id) ? $lead : null" from="dashboard"
                            :log="in_array((int) $row->lead_id, $callLeads, true) ? route('workspace.team-calls.show', [$lead, 'from' => 'visits']) : null" />
                    </x-dashboard.row>
                @else
                    @php($stage = BoqDesk::stage($row))
                    <x-dashboard.row icon="calculator" :name="$row->name" :href="route('workspace.boq.lead', $row->url_reference ?? $row->public_id)" :label="$access->maker ? null : ($row->maker_name ?? 'No BOQ Maker')"
                        :note="'Handed over '.DisplayTime::moment($row->boq_transferred_at)" :badge="$stage['label']" :tone="$stage['tone']" />
                @endif
            @endforeach
        </ul>
    @endif
</div>
<x-dashboard.popup-foot :shown="$rows->count()" :total="$total" :of="$alert->rows === 'visits' ? 'site visit' : 'lead'">
    @if($link)<a class="button button-primary" href="{{ $link }}">See all{{ $total > $rows->count() ? ' '.number_format($total) : '' }}</a>@endif
</x-dashboard.popup-foot>
