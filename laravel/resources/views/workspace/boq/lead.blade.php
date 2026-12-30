@use('App\Domain\Crm\BoqRequests')
@use('App\Support\DisplayTime')
@use('App\Support\FriendlyUrl')
@use('Illuminate\Support\Str')
@php($leadRef = $lead->url_reference ?? $lead->public_id)
@component('layouts.panel', [
    'panel' => $panel, 'account' => $account, 'title' => $lead->name.' · BOQs', 'breadcrumbTitle' => 'Lead BOQs',
    'description' => 'The BOQs of this enquiry, and what the salesperson and the site visitor recorded for it.',
])
    @slot('pageActions')
        <a class="button" href="{{ route('workspace.boq.index') }}">All BOQ enquiries</a>
        @if($lead->phone)
            <x-team-call-link class="button boq-desk-call" :phone="$lead->phone" :log="$canLogCall ? route('workspace.team-calls.show', $leadRef) : null" aria-label="Call {{ $lead->name }}"><x-icon name="phone" />Call client</x-team-call-link>
        @endif
        @if($canChat)
            <a class="button" href="{{ route('workspace.whatsapp.chats', ['lead' => $leadRef]) }}"><x-icon name="whatsapp" />WhatsApp chat</a>
        @endif
        @if($canOpenLead)
            <a class="button" href="{{ route('workspace.leads.commercial', $leadRef) }}">Lead detail</a>
        @endif
        @if($canCreate && $section === 'boqs')
            <x-button type="button" primary data-dialog-open="create-lead-boq"><x-icon name="add" />Create BOQ</x-button>
        @endif
    @endslot

    @if($returningClient !== null)
        @include('workspace.leads.returning-client')
    @endif

    {{-- Everything about this lead that the BOQ is built on stays inside the BOQ module. --}}
    <nav class="boq-desk-tabs boq-lead-sections" aria-label="Sections of this lead" data-page-tabs>
        @foreach($sections as $key => [$label, $icon, $count])
            <a class="boq-desk-tab {{ $section === $key ? 'is-current' : '' }}" href="{{ route('workspace.boq.lead', $key === 'boqs' ? [$leadRef] : [$leadRef, $key]) }}" @if($section === $key) aria-current="page" @endif>
                <x-icon :name="$icon" />{{ $label }}@if($count !== null)<span class="boq-lead-section-count" aria-hidden="true">{{ $count }}</span>@endif
            </a>
        @endforeach
    </nav>

    @if($section === 'hand-over')
        @include('workspace.boq.lead-hand-over')
    @elseif($section === 'requirements')
        @include('workspace.boq.lead-requirements')
    @elseif($section === 'remarks')
        @include('workspace.boq.lead-remarks')
    @elseif($section === 'site-report')
        @include('workspace.boq.lead-site-report')
    @else
    <x-card title="BOQ Maker" description="Who builds this lead's BOQ." class="boq-handover boq-desk-maker">
        <p class="boq-desk-maker-line" data-boq-maker-name>
            @if(($maker->maker_id ?? null) !== null)
                <strong>{{ $maker->maker_name }}</strong>
                <span class="muted">· given{{ $maker->assigned_by_name ? ' by '.$maker->assigned_by_name : '' }} on {{ DisplayTime::format($maker->assigned_at, 'd M Y, g:i a', true) }}</span>
            @else
                <strong>Not assigned yet</strong>
                <span class="muted">· {{ $runsDesk ? 'choose who builds this BOQ' : 'the BOQ Lead will give this BOQ to a Maker' }}</span>
            @endif
        </p>
        @if(($maker->maker_id ?? null) !== null && ! $maker->maker_active)
            <p class="boq-desk-warning" data-boq-maker-inactive>{{ $maker->maker_name }} is no longer active. Give this BOQ to someone else.</p>
        @elseif($runsDesk && ($maker->maker_id ?? null) !== null && $makers->count() < 200 && ! $makers->contains('id', $maker->maker_id))
            {{-- Their role changed: they are not among the choices below any more. --}}
            <p class="boq-desk-warning" data-boq-maker-unable>{{ $maker->maker_name }} has this BOQ but can no longer build BOQs. Give it to someone else.</p>
        @endif
        @if($runsDesk)
            <form method="post" action="{{ route('workspace.boq.lead.maker', $leadRef) }}" class="boq-desk-assign" data-submit-once>
                @csrf
                <input type="hidden" name="back" value="lead">
                <select name="maker" class="boq-desk-select" aria-label="BOQ Maker for {{ $lead->name }}">
                    <option value="">Not assigned</option>
                    @foreach($makers as $option)
                        <option value="{{ $option->public_id }}" @selected((int) ($maker->maker_id ?? 0) === (int) $option->id)>{{ $option->name }} · {{ $option->role_label }}</option>
                    @endforeach
                </select>
                <x-button type="submit" :primary="($maker->maker_id ?? null) === null">{{ ($maker->maker_id ?? null) === null ? 'Assign' : 'Change' }}</x-button>
            </form>
            @error('maker')<p class="field-error">{{ $message }}</p>@enderror
        @endif
    </x-card>

    @if($clientRemarks->isNotEmpty())
        <x-card title="Changes the client asked for" description="Written by the client on the quotation link. Answer them in the next version." class="boq-handover" data-boq-client-remarks>
            <ol class="quotation-remark-list">
                @foreach($clientRemarks as $remark)
                    <li class="quotation-remark-item">
                        <p class="quotation-remark-body">{{ $remark->body }}</p>
                        <small class="quotation-remark-meta">On <a href="{{ route('workspace.quotations.show', \App\Support\FriendlyUrl::quote($remark->quotation, $remark->number)) }}">{{ $remark->number }}</a> · {{ $remark->author_name ?: $lead->name }} · {{ DisplayTime::format($remark->created_at, 'd M Y, g:i a', true) }}</small>
                    </li>
                @endforeach
            </ol>
        </x-card>
    @endif

    <x-card title="Working BOQs" class="boq-list">
        @if($scopes->count())
            <div class="table-scroll" role="region" aria-label="Working BOQs" tabindex="0">
                <table role="table">
                    <thead role="rowgroup"><tr role="row"><th scope="col" role="columnheader">BOQ workspace</th><th scope="col" role="columnheader">Revision</th><th scope="col" role="columnheader">Status</th><th scope="col" role="columnheader">Last updated</th><th scope="col" role="columnheader" class="boq-list-action">Actions</th></tr></thead>
                    <tbody role="rowgroup">
                        @foreach($scopes as $scope)
                            @php($scopeUrl = route('workspace.boq.show', FriendlyUrl::ref($scope->url_reference ?? null, $scope->public_id, $lead->name, $scope->name)))
                            <tr role="row">
                                <th scope="row" role="rowheader"><a href="{{ $scopeUrl }}">{{ $scope->name }}</a></th>
                                <td role="cell">Rev {{ $scope->revision }}</td>
                                <td role="cell"><x-badge :tone="$scope->status === 'active' ? 'success' : 'neutral'">{{ ucfirst($scope->status) }}</x-badge></td>
                                <td role="cell">{{ DisplayTime::format($scope->updated_at) }}</td>
                                <td role="cell" class="boq-list-action"><a class="button" href="{{ $scopeUrl }}">{{ $scope->status === 'active' ? 'Open working BOQ' : 'View BOQ' }}</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <x-empty-state title="No BOQs for this enquiry">Create a BOQ to start estimating.</x-empty-state>
        @endif
        @if($scopes->total() > 0)
            <footer class="table-footer">{{ $scopes->links() }}</footer>
        @endif
    </x-card>

    <x-card title="Saved BOQ versions" description="Read-only snapshots from the working BOQs." class="boq-list">
        @if($versions->count())
            <div class="table-scroll" role="region" aria-label="Saved BOQ versions" tabindex="0">
                <table role="table">
                    <thead role="rowgroup"><tr role="row"><th scope="col" role="columnheader">BOQ workspace</th><th scope="col" role="columnheader">Saved revision</th><th scope="col" role="columnheader">Saved at</th><th scope="col" role="columnheader" class="boq-list-action">Actions</th></tr></thead>
                    <tbody role="rowgroup">
                        @foreach($versions as $version)
                            @php($scopeRef = FriendlyUrl::ref($version->scope_url_reference ?? null, $version->scope_ref, $lead->name, $version->scope_name))
                            <tr role="row">
                                <th scope="row" role="rowheader">{{ $version->scope_name }}</th>
                                <td role="cell">Rev {{ $version->scope_revision }}</td>
                                <td role="cell">{{ DisplayTime::format($version->created_at) }}</td>
                                <td role="cell" class="boq-list-action"><a class="button" href="{{ route('workspace.boq.version', [$scopeRef, $version->version_ref]) }}">View saved version</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <x-empty-state title="No saved versions yet">Save a version from a working BOQ to add it here.</x-empty-state>
        @endif
        @if($versions->total() > 0)
            <footer class="table-footer">{{ $versions->links() }}</footer>
        @endif
    </x-card>

    @endif

    @include('workspace.leads.call-drawer')
    @if($canCreate && $section === 'boqs')
        <x-drawer id="create-lead-boq" title="Create BOQ" :description="$lead->name" :initial-open="$errors->any()">
            <form method="post" class="stack" action="{{ route('workspace.boq.lead.store', $leadRef) }}" data-submit-once>
                @csrf
                <input type="hidden" name="request_key" value="{{ old('request_key', Str::uuid()) }}">
                <x-input name="name" label="BOQ title" :value="old('name', $scopes->total() === 0 ? mb_substr($lead->name.' BOQ', 0, 140) : '')" maxlength="140" required />
                <div class="row"><x-button type="submit" primary>Create BOQ</x-button></div>
            </form>
        </x-drawer>
    @endif
@endcomponent
