@use('App\Domain\Boq\BoqDesk')
@use('App\Domain\Crm\BoqRequests')
@use('App\Support\DisplayTime')
@use('App\Support\LeadRowIcons')
@use('Illuminate\Support\Str')
@php
    $icons = LeadRowIcons::draw();
    // A maker whose role no longer lets them build BOQs is not among the choices any more.
    $ableMakers = $makers->count() < 200 ? $makers->keyBy('id') : null;
    $makerPicks = $runsDesk ? [['value' => '', 'label' => 'Not assigned', 'tone' => 'rose'],
        ...$makers->map(fn (object $maker): array => ['value' => $maker->public_id, 'label' => $maker->name, 'tone' => 'green', 'group' => $maker->role_label])->sortBy('group')->values()] : [];
    $card = fn (string $view, string $label, string $note, string $icon): array => ['label' => $label, 'value' => number_format($counts[$view]), 'note' => $note, 'icon' => $icon, 'href' => $list->url([$list->viewName => $view])];
@endphp
@component('layouts.panel', [
    'panel' => $panel, 'account' => $account, 'title' => 'BOQ Builder',
    'description' => $runsDesk
        ? 'Every lead handed over for a BOQ. Give each one to a BOQ Maker and follow it to the final quotation.'
        : 'The leads given to you for a BOQ.',
])
    @slot('pageActions')
        @can('leads.edit')
            <a class="button" href="{{ route('workspace.leads.index') }}"><x-icon name="group" />View leads</a>
        @endcan
        @can(\App\Domain\Identity\Permission::ViewBoq->value)
            <a class="button" href="{{ route('workspace.boq-templates.index') }}"><x-icon name="template" />BOQ templates</a>
        @endcan
    @endslot

    <x-kpi-cards aria-label="BOQ summary" :items="[
        $runsDesk ? $card('waiting', 'Waiting for a BOQ Maker', 'Give each one to a BOQ Maker', 'user')
            : ['label' => 'BOQ leads', 'value' => number_format($all), 'note' => 'Every lead on this list', 'icon' => 'group'],
        $card('building', 'To build', 'BOQ not finished yet', 'layers'),
        $card('review', 'In review', 'Quotations waiting for approval', 'clock'),
        $card('approved', 'Ready to send', 'Approved, not with the client yet', 'send'),
    ]" />

    <x-card :title="$runsDesk ? 'BOQ requests' : 'My BOQ leads'" :description="'Search, open a saved view or filter by '.($runsDesk ? 'BOQ Maker, ' : '').'lead owner and date.'" class="client-directory client-lead-directory boq-desk">
        <x-list-toolbar :list="$list" id="boq-filters" label="BOQ requests" placeholder="Search name, phone or email ( / )" />
        {{-- Why an assignment was refused (the lead left the list, or the member can no longer build BOQs). --}}
        @error('maker')<p class="field-error boq-desk-assign-error" role="alert" data-boq-assign-error>{{ $message }}</p>@enderror
        @if($leads->count())
            <div class="table-scroll" role="region" aria-label="BOQ requests" tabindex="0" data-drag-scroll @if($runsDesk) data-maker-picks="{{ json_encode($makerPicks) }}" @endif>
                <table class="client-table ld-pro-table">
                    <thead><tr>
                        <th scope="col">Lead &amp; contact</th>
                        <th scope="col">Lead owner</th>
                        <th scope="col">BOQ Maker</th>
                        <th scope="col">Stage</th>
                        <th scope="col">Quotation</th>
                        <th scope="col">Requested</th>
                        <th scope="col">Actions</th>
                    </tr></thead>
                    <tbody>
                        @foreach($leads as $lead)
                            @php
                                $leadBoqUrl = route('workspace.boq.lead', $lead->ref);
                                $stage = BoqDesk::stage($lead);
                                $opensLead = $leadAccess->opens($lead->assignee_id);
                                $makerGone = $lead->maker_id !== null && ! $lead->maker_active;
                                $makerUnable = ! $makerGone && $lead->maker_id !== null && $ableMakers !== null && ! $ableMakers->has((int) $lead->maker_id);
                            @endphp
                            <tr class="ld-row" data-boq-lead="{{ $lead->public_id }}" data-boq-stage="{{ $stage['key'] }}">
                                @include('workspace.boq.lead-cell', ['url' => $leadBoqUrl, 'chip' => $lead->boq_count ? $lead->boq_count.($lead->boq_count > 1 ? ' BOQs' : ' BOQ') : 'No BOQ yet', 'chipped' => $lead->boq_count > 0, 'from' => 'boq'])
                                <td>{{ $lead->holder_name ?? 'Unassigned' }}</td>
                                <td data-boq-maker="{{ $lead->maker_ref ?? '' }}">
                                    @if($runsDesk)
                                        <form method="post" action="{{ route('workspace.boq.lead.maker', $lead->ref) }}" class="boq-desk-assign" data-submit-once data-panel-mutation>
                                            @csrf
                                            <input type="hidden" name="maker" value="{{ $lead->maker_ref ?? '' }}">
                                            <div class="ld-cselect" data-ld-cselect="maker" data-current-value="{{ $lead->maker_ref ?? '' }}">
                                                <button type="button" class="ld-owner-trigger {{ $lead->maker_id === null || $makerGone || $makerUnable ? 'is-unassigned' : 'is-assigned' }}"
                                                    aria-haspopup="listbox" aria-expanded="false" aria-label="BOQ Maker for {{ $lead->name }}" data-ld-cselect-btn>
                                                    <span class="ld-cselect-dot" aria-hidden="true"></span>
                                                    <span class="ld-cselect-text" data-ld-cselect-label>{{ $lead->maker_name ?? 'Not assigned' }}</span>
                                                    <span class="ld-cselect-caret" aria-hidden="true">{!! $icons['chevron'] !!}</span>
                                                </button>
                                            </div>
                                        </form>
                                        @if($makerGone)
                                            <small class="boq-desk-warning" data-boq-maker-inactive>{{ $lead->maker_name }} is no longer active. Give this BOQ to someone else.</small>
                                        @elseif($makerUnable)
                                            <small class="boq-desk-warning" data-boq-maker-unable>{{ $lead->maker_name }} has this BOQ but can no longer build BOQs. Give it to someone else.</small>
                                        @endif
                                    @else
                                        {{ $lead->maker_name ?? 'Not assigned' }}
                                    @endif
                                </td>
                                <td>@include('workspace.boq.stage-pill')</td>
                                <td>@include('workspace.boq.quote-cell')</td>
                                <td>
                                    <div class="ld-worked-cell">
                                        <strong class="ld-worked-ago">{{ DisplayTime::format($lead->requested_at ?? $lead->boq_transferred_at, 'd M Y') }}</strong>
                                        <small class="boq-desk-note">
                                            @if($lead->requested_at !== null)
                                                By {{ $lead->requested_by_name ?? 'a former team member' }} · client confirmed: {{ Str::lower(BoqRequests::VIA_LABELS[$lead->confirmed_via] ?? (string) $lead->confirmed_via) }}
                                            @else
                                                Added to the list directly
                                            @endif
                                        </small>
                                    </div>
                                </td>
                                <td>
                                    <div class="ld-actions-cell">
                                        <a class="button ld-view-btn" href="{{ $leadBoqUrl }}">{!! $icons[$lead->boq_count ? 'layers' : 'eye'] !!}<span>{{ $lead->boq_count ? 'View BOQ' : 'Open enquiry' }}</span></a>
                                        <details class="ld-more-menu">
                                            <summary class="button button-icon ld-more-trigger" title="More actions" aria-label="More actions for {{ $lead->name }}">{!! $icons['more'] !!}</summary>
                                            <div class="ld-more-popover">
                                                <a class="ld-more-item" href="{{ route('workspace.quotations.index', ['lead' => $lead->ref]) }}">{!! $icons['edit'] !!}Quotations</a>
                                                <a class="ld-more-item" href="{{ route('workspace.boq.lead', [$lead->ref, 'requirements']) }}">{!! $icons['layers'] !!}Requirements</a>
                                                <a class="ld-more-item" href="{{ route('workspace.boq.lead', [$lead->ref, 'site-report']) }}">{!! $icons['pin'] !!}Site report</a>
                                                @if($opensLead)<a class="ld-more-item" href="{{ route('workspace.leads.show', $lead->ref) }}">{!! $icons['eye'] !!}Open lead</a>@endif
                                            </div>
                                        </details>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @elseif($list->value('search') !== '')
            <x-empty-state title="No matching enquiries">Try a different name or phone number.</x-empty-state>
        @elseif($list->chips() !== [])
            <x-empty-state title="No BOQ request matches these filters">Remove a filter above to see more.</x-empty-state>
        @elseif($show === 'waiting')
            <x-empty-state title="Nothing is waiting">Every BOQ request has a BOQ Maker.</x-empty-state>
        @elseif($show)
            <x-empty-state title="Nothing here">No BOQ is at this stage now: {{ Str::lower(BoqDesk::VIEWS[$show]) }}.</x-empty-state>
        @elseif($runsDesk)
            <x-empty-state title="No BOQ requests yet">A lead appears here when its handler turns BOQ on from the lead page.</x-empty-state>
        @else
            <x-empty-state title="No BOQ given to you yet">A lead appears here when the BOQ Lead gives its BOQ to you.</x-empty-state>
        @endif
        @if($leads->total() > 0)
            <footer class="table-footer">{{ $leads->links('components.directory-pagination') }}</footer>
        @endif
    </x-card>
    <x-list-filters :list="$list" id="boq-filters" placeholder="Search name, phone or email" />
    @include('workspace.leads.call-drawer')
@endcomponent
