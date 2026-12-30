@use('App\Domain\Identity\Permission')
@use('App\Domain\WhatsApp\WhatsAppModule')
@use('App\Support\DisplayTime')
@use('App\Support\FriendlyUrl')
@use('App\Support\LeadRowIcons')
@use('Illuminate\Support\Str')
@php
    $isClient = $kind === 'clients';
    $icons = $isClient ? LeadRowIcons::draw() : [];
@endphp
@component('layouts.panel', [
    'panel' => $panel, 'account' => $account, 'title' => ucfirst($kind),
    'description' => $isClient ? 'Confirmed clients converted from accepted quotations, with linked interior projects and documents.' : 'Clients with all of their confirmed projects. A project appears here after lead conversion.',
])
    @if($isClient)
        <x-kpi-cards :items="[
            ['label' => 'Client records', 'value' => $stats['clients'], 'note' => 'Managed separately from projects', 'icon' => 'user'],
            ['label' => 'New this month', 'value' => $stats['views']['new'], 'note' => 'Converted since the 1st', 'icon' => 'calendar'],
            ['label' => 'With a project', 'value' => $stats['linked_clients'], 'note' => 'Clients whose work has started', 'icon' => 'group'],
            ['label' => 'Linked projects', 'value' => $stats['projects'], 'note' => 'BOQs assigned to a client', 'icon' => 'folder'],
        ]" />
    @endif
    @unless($isClient)
        <section class="card client-directory" aria-label="Find a project">
            <x-list-toolbar :list="$list" id="sales-record-filters" label="Projects" placeholder="Search project, client or phone ( / )" :maxlength="80" />
        </section>
        <div class="project-client-groups sales-project-cards">
        @forelse($rows as $clientRow)
            @php
                $firstProject = $clientRow->projects->first();
                $clientCanOpenLead = $firstProject && ! empty($firstProject->lead_ref) && Gate::allows(Permission::EditLeads->value);
                $clientUrl = $clientCanOpenLead ? route('workspace.leads.client', $firstProject->lead_ref) : route('workspace.clients.show', FriendlyUrl::ref($clientRow->url_reference ?? null, $clientRow->public_id, $clientRow->name));
            @endphp
            <section class="card project-client-group" aria-label="{{ $clientRow->name }}">
                <header class="project-client-head">
                    <x-sales-identity :name="$clientRow->name" :url="$clientUrl">{{ implode(' · ', array_filter([$clientRow->phone, $clientRow->email, $clientRow->city])) ?: 'No contact details' }}</x-sales-identity>
                    <div class="project-client-meta">
                        <span class="pill">{{ $clientRow->project_count }} {{ Str::plural('project', (int) $clientRow->project_count) }}</span>
                        <a class="button" href="{{ $clientUrl }}"><x-icon name="user" />View client</a>
                    </div>
                </header>
                <div class="sales-cards">
            @foreach($clientRow->projects as $row)
                @php
                    $canOpenLead = ! empty($row->lead_ref) && Gate::allows(Permission::EditLeads->value);
                    $projectDetailUrl = $canOpenLead ? route('workspace.leads.project', $row->lead_ref) : route('workspace.projects.show', FriendlyUrl::ref($row->url_reference ?? null, $row->public_id, $row->client_name, $row->name));
                    $clientDetailUrl = $canOpenLead ? route('workspace.leads.client', $row->lead_ref) : route('workspace.clients.show', FriendlyUrl::ref($row->client_url_reference ?? null, $row->client, $row->client_name));
                @endphp
                <article class="card sales-item-card">
                    <div class="sales-card-top"><span class="sales-avatar"><x-icon name="folder" /></span><x-badge tone="success">{{ ucfirst($row->status) }}</x-badge></div>
                    <h2><a href="{{ $projectDetailUrl }}">{{ $row->name }}</a></h2>
                    @if($row->city)<p>{{ $row->city }}</p>@endif
                    @if($row->project_type || $row->property_type)<small class="muted">{{ implode(' · ', array_filter([$row->project_type, $row->property_type])) }}</small>@endif
                    @if(isset($row->boq))<small class="muted">{{ $row->room_count }} {{ Str::plural('room', (int) $row->room_count) }} · {{ $row->item_count ?? 0 }} {{ Str::plural('line', (int) ($row->item_count ?? 0)) }} · {{ $row->quotation_number }}</small>@endif
                    <footer>
                        @if(isset($row->boq))<a class="button button-primary" href="{{ route('workspace.boq.show', FriendlyUrl::ref($row->boq_url_reference ?? null, $row->boq, $row->client_name, $row->name)) }}"><x-icon name="layers" />Open BOQ</a>@endif
                        <a class="button" href="{{ $projectDetailUrl }}"><x-icon name="eye" />View details</a>
                    </footer>
                </article>
            @endforeach
                </div>
            </section>
        @empty
            {{-- A search or filter that finds nothing is not a studio without projects. --}}
            @if($list->active())
                <div class="card sales-empty"><x-empty-state title="No projects match">Try a different project or client name, or clear the filters.</x-empty-state></div>
            @else
                <div class="card sales-empty"><x-empty-state title="No confirmed projects yet">Convert an accepted quotation to create linked client and project records.</x-empty-state></div>
            @endif
        @endforelse
        </div>
        <footer class="table-footer">{{ $rows->links() }}</footer>
        <x-list-filters :list="$list" id="sales-record-filters" title="Filter Projects" placeholder="Search project, client or phone" :maxlength="80" />
    @else
    <x-card title="Client directory" description="Contact details, projects, quotation history and client status in one place" class="client-directory client-lead-directory boq-desk">
        <x-list-toolbar :list="$list" id="sales-record-filters" label="Clients" placeholder="Search name, phone or email ( / )" :maxlength="80" />
        @if($rows->count())
            <div class="table-scroll" role="region" aria-label="Clients" tabindex="0" data-drag-scroll>
                <table class="client-table ld-pro-table">
                    <thead><tr><th scope="col">Client &amp; contact</th><th scope="col">Lead owner</th><th scope="col">Location / type</th><th scope="col">Projects</th><th scope="col">Next follow-up</th><th scope="col">Actions</th></tr></thead>
                    <tbody>
                        @foreach($rows as $row)
                            @php
                                $canOpenLead = ! empty($row->lead_ref) && Gate::allows(Permission::EditLeads->value);
                                $friendlyClient = FriendlyUrl::ref($row->url_reference ?? null, $row->public_id, $row->name);
                                $url = $canOpenLead ? route('workspace.leads.client', $row->lead_ref) : route('workspace.clients.show', $friendlyClient);
                                $editUrl = $canOpenLead ? route('workspace.leads.client.edit', $row->lead_ref) : route('workspace.clients.edit', $friendlyClient);
                                $projectsUrl = route('workspace.projects.index', ['client' => $friendlyClient]);
                            @endphp
                            <tr class="ld-row">
                                <th scope="row" class="ld-lead-cell">
                                    <div class="client-person ld-person-wrap">
                                        <div class="ld-person-body">
                                            <div class="ld-identity-line"><a class="ld-name-link" href="{{ $url }}"><strong>{{ $row->name }}</strong></a><span class="ld-count-chip is-repeat" title="Status">Active</span></div>
                                            <div class="ld-contact-line">
                                                @if($row->phone){!! $icons['line-phone'] !!}<span class="ld-phone-text">{{ $row->phone }}</span>@endif
                                                @if($row->phone && $row->email)<span class="ld-dot-sep" aria-hidden="true">·</span>@endif
                                                @if($row->email)<span class="ld-email-text" title="{{ $row->email }}">{{ $row->email }}</span>@endif
                                                @if(! $row->phone && ! $row->email)<span class="muted">No contact saved</span>@endif
                                            </div>
                                            <div class="ld-meta-line">{!! $icons['line-calendar'] !!}<span class="ld-submit-line">Client since {{ DisplayTime::format($row->created_at, 'd M Y') }}</span></div>
                                        </div>
                                        <x-lead-quick-actions class="ld-hover-actions" :name="$row->name" :phone="$row->phone" :whatsapp="WhatsAppModule::ofLead($row->phone, $row->lead_whatsapp)"
                                            :lead="$row->lead_ref && $leadAccess->opens($row->lead_assignee_id) ? $row->lead_ref : null" from="clients"
                                            :log="in_array((int) $row->lead_id, $callLeads, true) ? route('workspace.team-calls.show', $row->lead_ref) : null" />
                                    </div>
                                </th>
                                <td>{{ $row->holder_name ?? 'Unassigned' }}</td>
                                <td>@if($row->city || $row->address)<div class="ld-worked-cell"><strong class="ld-worked-ago">{{ $row->city ?? $row->address }}</strong>@if($row->city && $row->address)<small>{{ $row->address }}</small>@endif</div>@else<span class="muted">—</span>@endif</td>
                                <td>
                                    <div class="ld-actions-cell">
                                        <a class="pill" href="{{ $projectsUrl }}">{{ $row->project_count }} {{ Str::plural('project', (int) $row->project_count) }}</a>
                                        <a class="button ld-view-btn" href="{{ $projectsUrl }}" aria-label="Show projects of {{ $row->name }}"><x-icon name="folder" /><span>Show projects</span></a>
                                    </div>
                                </td>
                                <td>@if($row->next_follow_up)<div class="ld-worked-cell"><strong class="ld-worked-ago">{{ DisplayTime::format($row->next_follow_up, 'd M Y') }}</strong><small>{{ DisplayTime::format($row->next_follow_up, 'g:i a') }}</small></div>@else<span class="muted">—</span>@endif</td>
                                <td>
                                    <div class="ld-actions-cell">
                                        <a class="button ld-view-btn" href="{{ $url }}">{!! $icons['eye'] !!}<span>View details</span></a>
                                        @can(Permission::ViewBoq->value)
                                            <a class="button button-icon ld-more-trigger" href="{{ $url }}#client-documents" title="Documents &amp; files" aria-label="Documents & files"><x-icon name="file" /></a>
                                        @endcan
                                        @can(Permission::FinalizeQuotation->value)
                                            <a class="button button-icon ld-more-trigger" href="{{ $editUrl }}" title="Edit client" aria-label="Edit client">{!! $icons['edit'] !!}</a>
                                        @endcan
                                        @can(Permission::EditLeads->value)
                                            @if($row->lead_public_id)<a class="button button-icon ld-more-trigger" href="{{ route('workspace.work.schedule-lead', $row->lead_ref ?: FriendlyUrl::id($row->lead_public_id, $row->name)) }}" title="Schedule follow-up" aria-label="Schedule follow-up">{!! $icons['clock'] !!}</a>@endif
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <footer class="table-footer">{{ $rows->links('components.directory-pagination') }}</footer>
        @elseif($list->active())
            <x-empty-state title="No clients match">Try a different name or phone number, or remove a filter.</x-empty-state>
        @else
            <x-empty-state title="No clients yet">Convert an accepted quotation to create linked client and project records.</x-empty-state>
        @endif
    </x-card>
    <x-list-filters :list="$list" id="sales-record-filters" title="Filter Clients" placeholder="Search name, phone or email" :maxlength="80" />
    @include('workspace.leads.call-drawer')
    @endunless
    @if($isClient)
        <div class="sales-detail-columns">
            <x-link-card icon="folder" title="Projects linked to clients" :text="$stats['linked_clients'].' '.Str::plural('client', (int) $stats['linked_clients']).' with confirmed project work.'"><a class="button" href="{{ route('workspace.projects.index') }}">View all projects<x-icon name="forward" /></a></x-link-card>
            <x-link-card icon="refresh" title="Lead to client conversion" text="Create a client and project from the accepted quotation on a lead.">@can(Permission::EditLeads->value)<a class="button" href="{{ route('workspace.leads.index') }}">Open lead pipeline<x-icon name="forward" /></a>@endcan</x-link-card>
        </div>
    @endif
    @if($profile)@include('workspace.projects.client-drawer')@endif
@endcomponent