@use('App\Domain\Boq\BoqDesk')
@use('App\Domain\Identity\Permission')
@use('App\Support\DisplayTime')
@use('App\Support\LeadRowIcons')
@use('Illuminate\Support\Str')
{{-- Every lead with a BOQ or a quotation, one line each. The quotations of one lead are in workspace.quotations.index. --}}
@php
    $icons = LeadRowIcons::draw();
    $view = $list->view();
    $card = fn (string $key, string $label, string $note, string $icon): array => ['label' => $label, 'value' => number_format($list->views[$key][1]), 'note' => $note, 'icon' => $icon, 'href' => $list->url([$list->viewName => $key])];
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Quotations',
    'description' => 'Follow every quotation from the first draft to the final one. Open a lead to see its saved BOQ versions and quotations.'])
    @slot('pageActions')
        <x-button type="button" data-dialog-open="switch-project"><x-icon name="layers" />Switch lead &amp; BOQ</x-button>
        <a class="button button-primary" href="{{ route('workspace.boq.index') }}"><x-icon name="layers" />BOQ Builder</a>
    @endslot

    <x-kpi-cards aria-label="Quotation summary" :items="[
        $card('review', 'In review', 'Waiting for approval', 'clock'),
        $card('approved', 'Ready to send', 'Approved, not with the client yet', 'file'),
        $card('sent', 'With the client', 'Sent, no final answer yet', 'send'),
        $card('final', 'Final', 'Agreed, no project yet', 'check'),
    ]" />

    <x-card title="Quotations by lead" :description="'Search all studio leads, open a saved view or filter by '.($makerOnly ? '' : 'BOQ Maker, ').'lead owner and date.'" class="client-directory client-lead-directory boq-desk">
        <x-list-toolbar :list="$list" id="quotation-filters" label="Quotations" placeholder="Search name, phone or email ( / )" :maxlength="80" />
        @if($leads->count())
            <div class="table-scroll" role="region" aria-label="Quotations by lead" tabindex="0" data-drag-scroll>
                <table class="client-table ld-pro-table">
                    <thead><tr>
                        <th scope="col">Lead &amp; contact</th>
                        <th scope="col">Lead owner</th>
                        @unless($makerOnly)<th scope="col">BOQ Maker</th>@endunless
                        <th scope="col">Stage</th>
                        <th scope="col">Quotation</th>
                        <th scope="col">Sent to client</th>
                        <th scope="col">Client opened</th>
                        <th scope="col">Actions</th>
                    </tr></thead>
                    <tbody>
                        @foreach($leads as $lead)
                            @php
                                $stage = BoqDesk::stage($lead);
                                $url = route('workspace.quotations.index', ['lead' => $lead->ref]);
                                $opensLead = $leadAccess->opens($lead->assignee_id);
                            @endphp
                            <tr class="ld-row" data-boq-lead="{{ $lead->public_id }}" data-boq-stage="{{ $stage['key'] }}">
                                @include('workspace.boq.lead-cell', ['chip' => $lead->quotes ? $lead->quotes.' '.Str::plural('quotation', $lead->quotes) : 'No quotation yet', 'chipped' => $lead->quotes > 0, 'from' => 'boq'])
                                <td>{{ $lead->holder_name ?? 'Unassigned' }}</td>
                                @unless($makerOnly)<td>{{ $lead->maker_name ?? 'Not assigned' }}</td>@endunless
                                <td>@if($lead->boq_count || $lead->quotes || $lead->boq_transferred_at)@include('workspace.boq.stage-pill')@else<span class="muted">BOQ not started</span>@endif</td>
                                <td>@include('workspace.boq.quote-cell')</td>
                                <td>
                                    @if($lead->quote?->sent_at)
                                        <div class="ld-worked-cell"><strong class="ld-worked-ago">{{ DisplayTime::format($lead->quote->sent_at, 'd M Y') }}</strong><small>{{ DisplayTime::format($lead->quote->sent_at, 'h:i a') }}</small></div>
                                    @elseif($lead->quote)
                                        <div class="ld-worked-cell"><span>Not sent</span><small>Prepared {{ DisplayTime::format($lead->quote->created_at, 'd M Y') }}</small></div>
                                    @else
                                        <span class="muted">—</span>
                                    @endif
                                </td>
                                <td>
                                    @if($lead->quote?->opens)
                                        <div class="ld-worked-cell"><strong class="ld-worked-ago">{{ $lead->quote->opens }} {{ Str::plural('open', $lead->quote->opens) }}</strong><small>Last {{ DisplayTime::format($lead->quote->opened_at, 'd M, h:i a') }}</small></div>
                                    @elseif($lead->quote?->sent_at)
                                        <span>Not opened yet</span>
                                    @else
                                        <span class="muted">—</span>
                                    @endif
                                </td>
                                <td>
                                    <div class="ld-actions-cell">
                                        <a class="button ld-view-btn" href="{{ $url }}" aria-label="View quotations of {{ $lead->name }}">{!! $icons['eye'] !!}<span>View</span></a>
                                        @if($lead->quote || $lead->boq || $opensLead)
                                            <details class="ld-more-menu">
                                                <summary class="button button-icon ld-more-trigger" title="More actions" aria-label="More actions for {{ $lead->name }}">{!! $icons['more'] !!}</summary>
                                                <div class="ld-more-popover">
                                                    @if($lead->quote)<a class="ld-more-item" href="{{ route('workspace.quotations.show', $lead->quote->ref) }}">{!! $icons['external'] !!}Open {{ $lead->quote->number }}</a>@endif
                                                    @if($lead->boq)<a class="ld-more-item" href="{{ route('workspace.boq.show', $lead->boq->ref) }}">{!! $icons['layers'] !!}Open BOQ</a>@endif
                                                    @if($opensLead)<a class="ld-more-item" href="{{ route('workspace.leads.show', $lead->ref) }}">{!! $icons['eye'] !!}Open lead</a>@endif
                                                </div>
                                            </details>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @elseif($list->value('q') !== '')
            <x-empty-state title="No leads match your search">Try a different client name, phone number, or clear the search filter.</x-empty-state>
        @elseif($list->chips() !== [])
            <x-empty-state title="No quotation matches these filters">Remove a filter above to see more.</x-empty-state>
        @elseif($view['key'] !== '')
            <x-empty-state title="Nothing here">No lead is in this view now: {{ Str::lower($view['label']) }}.</x-empty-state>
        @elseif($list->views['unstarted'][1] > 0)
            <x-empty-state title="No BOQ or quotation yet">{{ number_format($list->views['unstarted'][1]) }} {{ Str::plural('lead', $list->views['unstarted'][1]) }} can still get one.</x-empty-state>
            <div><a class="button" href="{{ $list->url(['view' => 'unstarted']) }}"><x-icon name="group" />Show leads without a BOQ</a></div>
        @else
            {{-- Only a member who works on leads can add one; the BOQ team gets its leads from the BOQ desk and has no Leads page. --}}
            @can(Permission::EditLeads->value)
                <x-empty-state title="No leads available yet">Create a lead and publish a BOQ version before preparing quotations.</x-empty-state>
                <div><a class="button button-primary" href="{{ route('workspace.leads.index', ['create' => 1]) }}"><x-icon name="add" />Add new lead</a></div>
            @else
                <x-empty-state title="No leads available yet">A lead and its quotations appear here once its BOQ work reaches you from the BOQ desk.</x-empty-state>
            @endcan
        @endif
        @if($leads->total() > 0)
            <footer class="table-footer">{{ $leads->links('components.directory-pagination') }}</footer>
        @endif
    </x-card>
    <x-list-filters :list="$list" id="quotation-filters" placeholder="Search name, phone or email" :maxlength="80" />
    @include('workspace.leads.call-drawer')
@endcomponent
