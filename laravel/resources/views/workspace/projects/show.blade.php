@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => $entry->name, 'description' => ucfirst($kind === 'clients' ? 'Client profile' : 'Confirmed project')])
    @slot('pageActions')<a class="button" href="{{ route('workspace.'.$kind.'.index') }}">Back to {{ $kind }}</a>@can(App\Domain\Identity\Permission::FinalizeQuotation->value)<x-button primary type="button" data-dialog-open="edit-client-project">Edit details</x-button>@endcan @if($kind === 'clients') @can(App\Domain\Identity\Permission::EditLeads->value)<form method="post" action="{{ route('workspace.clients.enquiries.store', $entry->public_id) }}" data-submit-once>@csrf<input type="hidden" name="request_key" value="{{ (string) Illuminate\Support\Str::uuid() }}"><x-button primary>New enquiry for this client</x-button></form>@endcan @endif @endslot
    <section class="card sales-profile">
        <x-sales-identity :name="$entry->name">
            {{ $entry->city ?? ($kind === 'clients' ? 'Client profile' : 'Confirmed project') }}
            @if($client) · <a href="{{ route('workspace.clients.show', \App\Support\FriendlyUrl::ref($client->url_reference ?? null, $client->public_id, $client->name)) }}">{{ $client->name }}</a>@endif
        </x-sales-identity>
        <div class="row">
            @if($relatedLead)<a class="button" href="{{ route('workspace.work.schedule-lead', \App\Support\FriendlyUrl::ref($relatedLeadReference ?? null, $relatedLead, ($client ?? $entry)->name)) }}"><x-icon name="clock" />Schedule follow-up</a>@endif
            @if($documents !== null)<a class="button" href="#client-documents"><x-icon name="file" />Documents &amp; files</a>@endif
        </div>
    </section>
    <div class="sales-detail-columns">
    <x-card title="Contact & location">
        <dl class="grid">
            <div><dt>Address</dt><dd>{{ $entry->address ?? 'Not provided' }}</dd></div>
            <div><dt>City</dt><dd>{{ $entry->city ?? 'Not provided' }}</dd></div>
            @if($client)
                <div><dt>Client</dt><dd><a href="{{ route('workspace.clients.show', \App\Support\FriendlyUrl::ref($client->url_reference ?? null, $client->public_id, $client->name)) }}">{{ $client->name }}</a></dd></div>
                <div><dt>Project type</dt><dd>{{ $entry->project_type ?? 'Not provided' }}</dd></div>
                <div><dt>Property type</dt><dd>{{ $entry->property_type ?? 'Not provided' }}</dd></div>
            @endif
            <div><dt>Email</dt><dd>{{ ($client ?? $entry)->email ?? 'Not provided' }}</dd></div>
            <div><dt>Phone</dt><dd>{{ ($client ?? $entry)->phone ?? 'Not provided' }}</dd></div>
        </dl>

    </x-card>
    @if($conversion)
        <x-card title="Enquiry, BOQ & accepted quotation">
            <p class="muted">Open the confirmed project’s original enquiry, saved scope and accepted quotation.</p>
            <div class="row">
                @if($scope)<a class="button button-primary" href="{{ route('workspace.boq.show', \App\Support\FriendlyUrl::ref($scope->url_reference ?? null, $scope->public_id, ($client ?? $entry)->name, $scope->name ?? null)) }}">Open BOQ</a>@endif
                @if(Gate::allows(\App\Domain\Identity\Permission::ViewAllLeads->value) || Gate::allows(\App\Domain\Identity\Permission::ViewBoq->value))
                    <a class="button" href="{{ route('workspace.conversions.show', \App\Support\FriendlyUrl::id($conversion->public_id, ($client ?? $entry)->name)) }}">View conversion details</a>
                @endif
            </div>
        </x-card>
    @endif
    @if($projects)<x-card title="Client projects"><ul>@forelse($projects as $project)<li><a href="{{ route('workspace.projects.show', \App\Support\FriendlyUrl::ref($project->url_reference ?? null, $project->public_id, $entry->name, $project->name)) }}">{{ $project->name }}</a> · {{ $project->status }}</li>@empty<li>No projects.</li>@endforelse</ul>{{ $projects->links() }}</x-card>@endif
    </div>
    {{-- Documents belong to BOQ work; a member who cannot read BOQs sees the client and its projects only. --}}
    @if($documents !== null)
    <x-card id="client-documents" title="Documents & files" description="Keep agreements, drawings and site documents together." class="client-directory sales-directory">
        <x-slot:actions><a class="button" href="{{ route('workspace.documents.index', array_filter(['client' => ($client ?? $entry)->url_reference ?? ($client ?? $entry)->public_id, 'project' => $client ? ($entry->url_reference ?? $entry->public_id) : null])) }}">Manage private documents</a></x-slot:actions>
        @include('workspace.documents.table', ['rows' => $documents])
    </x-card>
    @endif
    @can(App\Domain\Identity\Permission::FinalizeQuotation->value)
        <x-drawer id="edit-client-project" title="Edit details" class="sales-form-drawer" :initial-open="$openEdit || $errors->any()"><form id="client-project-form" class="stack" method="post" action="{{ route('workspace.'.$kind.'.update', $entry->public_id) }}">@csrf @method('PATCH')<input type="hidden" name="revision" value="{{ $entry->revision }}"><x-input name="name" label="Name" :value="$entry->name" maxlength="120" required />@if($kind === 'clients')<x-input name="email" label="Email" type="email" :value="$entry->email" maxlength="254" /><x-input name="phone" label="Phone" :value="$entry->phone" maxlength="24" />@else
@foreach(['project_type' => 'Project type', 'property_type' => 'Property type'] as $field => $label)<x-lead-select :id="'project-'.$field" :name="$field" :label="$label"><option value="">Choose {{ strtolower($label) }}</option>@if($entry->$field && !in_array($entry->$field, $workspaceTypes[$field.'s'], true))<option selected value="{{ $entry->$field }}">{{ $entry->$field }}</option>@endif @foreach($workspaceTypes[$field.'s'] as $choice)<option value="{{ $choice }}" @selected($entry->$field === $choice)>{{ $choice }}</option>@endforeach</x-lead-select>@endforeach
@endif<x-input name="address" label="Address" :value="$entry->address" maxlength="320" /><x-input name="city" label="City" :value="$entry->city" maxlength="80" /></form><x-slot:footer><x-button type="button" data-dialog-close>Cancel</x-button><x-button primary type="submit" form="client-project-form">Save details</x-button></x-slot:footer></x-drawer>
    @endcan
@endcomponent
