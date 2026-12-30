@php
    $leadRouteRef = $lead->url_reference ?? $lead->public_id;
    $activeBoqScope = $scopes->firstWhere('status', 'active');
    $acceptedQuote = $quotations->firstWhere('status', 'accepted');
    $canEditRecords = Gate::allows(\App\Domain\Identity\Permission::FinalizeQuotation->value);
@endphp

<section class="lead-detail-section" aria-label="Client profile" @if($tab !== 'client') hidden @endif>
    <div class="lead-detail-columns">
        <div class="lead-detail-column">
            <section class="card lead-detail-card ld-pro-card" id="client-profile">
                <div class="lead-detail-card-heading">
                    <div class="ld-card-title-wrap">
                        <h2><x-icon name="user" />Client profile &amp; contact <x-info-tip text="Primary contact and billing details for this converted studio customer." /></h2>
                        <p class="ld-card-sub">Customer directory details linked across all their projects.</p>
                    </div>
                    <div class="row">
                        @if($canEditRecords)
                            <x-button type="button" data-dialog-open="edit-lead-client"><x-icon name="edit" />Edit client</x-button>
                        @endif
                    </div>
                </div>
                <dl class="lead-attribution-fields ld-kv-grid">
                    <div class="ld-kv-tile"><dt>Client name</dt><dd><strong>{{ $convertedClient->name }}</strong></dd></div>
                    <div class="ld-kv-tile"><dt>Status</dt><dd><x-badge tone="success">Active client</x-badge></dd></div>
                    <div class="ld-kv-tile"><dt>Phone</dt><dd>{{ $convertedClient->phone ?: ($lead->phone ?: 'Not provided') }}</dd></div>
                    <div class="ld-kv-tile"><dt>Email</dt><dd>{{ $convertedClient->email ?: ($lead->email ?: 'Not provided') }}</dd></div>
                    <div class="ld-kv-tile"><dt>City</dt><dd>{{ $convertedClient->city ?: 'Not provided' }}</dd></div>
                    <div class="ld-kv-tile ld-attr-span2"><dt>Billing / studio address</dt><dd>{{ $convertedClient->address ?: 'Not provided' }}</dd></div>
                </dl>
            </section>

            <section class="card lead-detail-card ld-pro-card">
                <div class="lead-detail-card-heading">
                    <div class="ld-card-title-wrap">
                        <h2><x-icon name="folder" />Client projects <x-info-tip text="All confirmed interior projects linked to this client account." /></h2>
                        <p class="ld-card-sub">Each returning enquiry can be converted into a separate project under this client.</p>
                    </div>
                    <span class="pill">{{ $clientProjects->count() }} {{ \Illuminate\Support\Str::plural('project', $clientProjects->count()) }}</span>
                </div>
                <div class="stack">
                    @forelse($clientProjects as $cProj)
                        @php
                            $projLeadRef = $cProj->lead_ref ?: $cProj->lead_public_id;
                            $cProjUrl = $projLeadRef ? route('workspace.leads.project', $projLeadRef) : route('workspace.projects.show', \App\Support\FriendlyUrl::ref($cProj->url_reference ?? null, $cProj->public_id, $convertedClient->name, $cProj->name));
                        @endphp
                        <div class="lead-detail-entry lead-quotation-entry">
                            <div>
                                <strong>{{ $cProj->name }}</strong>
                                <p class="muted">{{ implode(' · ', array_filter([$cProj->city, $cProj->project_type, $cProj->property_type])) ?: 'Confirmed interior project' }}</p>
                            </div>
                            <div class="row">
                                <x-badge tone="success">{{ ucfirst($cProj->status) }}</x-badge>
                                <a class="button" href="{{ $cProjUrl }}"><x-icon name="folder" />Open project</a>
                            </div>
                        </div>
                    @empty
                        <p class="muted">No linked projects found.</p>
                    @endforelse
                </div>
            </section>
        </div>

        <div class="lead-detail-column">
            <section class="card lead-detail-card ld-pro-card">
                <div class="lead-detail-card-heading">
                    <div class="ld-card-title-wrap">
                        <h2><x-icon name="layers" />Commercial &amp; workspace actions <x-info-tip text="Switch your active top-bar project scope or jump straight to the BOQ and follow-up scheduler." /></h2>
                        <p class="ld-card-sub">Quick actions for this client’s active project.</p>
                    </div>
                </div>
                <div class="row">
                    <form method="post" action="{{ route('workspace.project-context.select') }}" data-submit-once>
                        @csrf
                        <input type="hidden" name="from_drawer" value="1">
                        <input type="hidden" name="client" value="{{ $convertedClient->public_id }}">
                        <input type="hidden" name="project" value="{{ $convertedProject->public_id }}">
                        <x-button primary type="submit"><x-icon name="folder" />Set as active project</x-button>
                    </form>
                    @if($activeBoqScope)
                        <a class="button" href="{{ route('workspace.boq.show', \App\Support\FriendlyUrl::ref($activeBoqScope->url_reference ?? null, $activeBoqScope->public_id, $convertedClient->name, $activeBoqScope->name)) }}"><x-icon name="layers" />Open BOQ</a>
                    @endif
                    <x-button type="button" data-dialog-open="schedule-follow-up"><x-icon name="clock" />Schedule follow-up</x-button>
                </div>
                @if($conversion)
                    <div class="lead-detail-entry row">
                        <span>Conversion reference · {{ substr($conversion->public_id, -8) }}</span>
                        <a class="button" href="{{ route('workspace.conversions.show', \App\Support\FriendlyUrl::id($conversion->public_id, $convertedClient->name, $convertedProject->name)) }}">Conversion details</a>
                    </div>
                @endif
            </section>
        </div>
    </div>

    @if($clientDocuments)
        <section class="card lead-detail-card client-directory sales-directory" id="client-documents">
            <div class="lead-detail-card-heading">
                <h2><x-icon name="file" />Client documents &amp; files</h2>
                <a class="button" href="{{ route('workspace.documents.index', ['client' => $convertedClient->url_reference ?? $convertedClient->public_id]) }}">Manage private documents</a>
            </div>
            @include('workspace.documents.table', ['rows' => $clientDocuments])
        </section>
    @endif
</section>

<section class="lead-detail-section" aria-label="Project details" @if($tab !== 'project') hidden @endif>
    <div class="lead-detail-columns">
        <div class="lead-detail-column">
            <section class="card lead-detail-card ld-pro-card">
                <div class="lead-detail-card-heading">
                    <div class="ld-card-title-wrap">
                        <h2><x-icon name="folder" />Project specifications &amp; site <x-info-tip text="Confirmed project metadata, property classification, and site address." /></h2>
                        <p class="ld-card-sub">Execution scope and location details for this project.</p>
                    </div>
                    <div class="row">
                        @if($canEditRecords)
                            <x-button type="button" data-dialog-open="edit-lead-project"><x-icon name="edit" />Edit project</x-button>
                        @endif
                    </div>
                </div>
                <dl class="lead-attribution-fields ld-kv-grid">
                    <div class="ld-kv-tile"><dt>Project name</dt><dd><strong>{{ $convertedProject->name }}</strong></dd></div>
                    <div class="ld-kv-tile"><dt>Project status</dt><dd><x-badge tone="success">{{ ucfirst($convertedProject->status) }}</x-badge></dd></div>
                    <div class="ld-kv-tile"><dt>Client</dt><dd><a href="{{ route('workspace.leads.show', ['lead' => $leadRouteRef, 'tab' => 'client']) }}">{{ $convertedClient->name }}</a></dd></div>
                    <div class="ld-kv-tile"><dt>City</dt><dd>{{ $convertedProject->city ?: 'Not provided' }}</dd></div>
                    <div class="ld-kv-tile"><dt>Project type</dt><dd>{{ $convertedProject->project_type ?: 'Not provided' }}</dd></div>
                    <div class="ld-kv-tile"><dt>Property type</dt><dd>{{ $convertedProject->property_type ?: 'Not provided' }}</dd></div>
                    <div class="ld-kv-tile ld-attr-span2"><dt>Site address</dt><dd>{{ $convertedProject->address ?: 'Not provided' }}</dd></div>
                    <div class="ld-kv-tile"><dt>Primary contact</dt><dd>{{ $convertedClient->phone ?: ($lead->phone ?: 'Not provided') }}</dd></div>
                </dl>
            </section>
        </div>

        <div class="lead-detail-column">
            <section class="card lead-detail-card ld-pro-card">
                <div class="lead-detail-card-heading">
                    <div class="ld-card-title-wrap">
                        <h2><x-icon name="layers" />Enquiry, BOQ &amp; accepted quotation <x-info-tip text="Jump to the original BOQ scope, approved quotation PDF, or conversion audit record." /></h2>
                        <p class="ld-card-sub">Linked commercial documents backing this confirmed project.</p>
                    </div>
                </div>
                <div class="row">
                    @if($activeBoqScope)
                        <a class="button button-primary" href="{{ route('workspace.boq.show', $activeBoqScope->url_reference ?? $activeBoqScope->public_id) }}"><x-icon name="layers" />Open BOQ</a>
                    @endif
                    @if($acceptedQuote)
                        <a class="button" href="{{ route('workspace.quotations.show', \App\Support\FriendlyUrl::quote($acceptedQuote->public_id, $acceptedQuote->number)) }}"><x-icon name="file" />{{ $acceptedQuote->number }}</a>
                    @endif
                    @if($conversion)
                        <a class="button" href="{{ route('workspace.conversions.show', \App\Support\FriendlyUrl::id($conversion->public_id, $convertedClient->name)) }}">View conversion details</a>
                    @endif
                </div>
                <div class="lead-detail-entry lead-quotation-entry">
                    <span>Set <strong>{{ $convertedProject->name }}</strong> as active header project</span>
                    <form method="post" action="{{ route('workspace.project-context.select') }}" data-submit-once>
                        @csrf
                        <input type="hidden" name="from_drawer" value="1">
                        <input type="hidden" name="client" value="{{ $convertedClient->public_id }}">
                        <input type="hidden" name="project" value="{{ $convertedProject->public_id }}">
                        <x-button type="submit">Select project</x-button>
                    </form>
                </div>
            </section>
        </div>
    </div>

    @if($projectDocuments)
        <section class="card lead-detail-card client-directory sales-directory" id="project-documents">
            <div class="lead-detail-card-heading">
                <h2><x-icon name="file" />Documents &amp; files</h2>
                <a class="button" href="{{ route('workspace.documents.index', ['client' => $convertedClient->url_reference ?? $convertedClient->public_id, 'project' => $convertedProject->url_reference ?? $convertedProject->public_id]) }}">Manage private documents</a>
            </div>
            @include('workspace.documents.table', ['rows' => $projectDocuments])
        </section>
    @endif
</section>

@if($canEditRecords)
    <x-drawer id="edit-lead-client" title="Edit client details" :description="$convertedClient->name" class="sales-form-drawer" :initial-open="($editRecord ?? null) === 'client' || (old('edit_kind') === 'client' && $errors->any())">
        <form id="lead-client-edit-form" class="stack" method="post" action="{{ route('workspace.clients.update', $convertedClient->public_id) }}" data-submit-once>
            @csrf
            @method('PATCH')
            <input type="hidden" name="edit_kind" value="client">
            <input type="hidden" name="return_lead" value="{{ $leadRouteRef }}">
            <input type="hidden" name="revision" value="{{ $convertedClient->revision }}">
            <x-input id="lead-client-name" name="name" label="Client name" :value="$convertedClient->name" maxlength="120" required />
            <x-input id="lead-client-email" name="email" label="Email" type="email" :value="$convertedClient->email" maxlength="254" />
            <x-input id="lead-client-phone" name="phone" label="Phone" :value="$convertedClient->phone" maxlength="24" />
            <x-input id="lead-client-address" name="address" label="Address" :value="$convertedClient->address" maxlength="320" />
            <x-input id="lead-client-city" name="city" label="City" :value="$convertedClient->city" maxlength="80" />
        </form>
        <x-slot:footer>
            <x-button type="button" data-dialog-close>Cancel</x-button>
            <x-button primary type="submit" form="lead-client-edit-form">Save client</x-button>
        </x-slot:footer>
    </x-drawer>

    <x-drawer id="edit-lead-project" title="Edit project details" :description="$convertedProject->name" class="sales-form-drawer" :initial-open="($editRecord ?? null) === 'project' || (old('edit_kind') === 'project' && $errors->any())">
        <form id="lead-project-edit-form" class="stack" method="post" action="{{ route('workspace.projects.update', $convertedProject->public_id) }}" data-submit-once>
            @csrf
            @method('PATCH')
            <input type="hidden" name="edit_kind" value="project">
            <input type="hidden" name="return_lead" value="{{ $leadRouteRef }}">
            <input type="hidden" name="revision" value="{{ $convertedProject->revision }}">
            <x-input id="lead-project-name" name="name" label="Project name" :value="$convertedProject->name" maxlength="120" required />
            @foreach(['project_type' => 'Project type', 'property_type' => 'Property type'] as $field => $label)
                <x-lead-select :id="'lead-project-'.$field" :name="$field" :label="$label">
                    <option value="">Choose {{ strtolower($label) }}</option>
                    @if($convertedProject->$field && ! in_array($convertedProject->$field, $workspaceTypes[$field.'s'] ?? [], true))
                        <option selected value="{{ $convertedProject->$field }}">{{ $convertedProject->$field }}</option>
                    @endif
                    @foreach(($workspaceTypes[$field.'s'] ?? []) as $choice)
                        <option value="{{ $choice }}" @selected($convertedProject->$field === $choice)>{{ $choice }}</option>
                    @endforeach
                </x-lead-select>
            @endforeach
            <x-input name="address" label="Site address" :value="$convertedProject->address" maxlength="320" />
            <x-input name="city" label="City" :value="$convertedProject->city" maxlength="80" />
        </form>
        <x-slot:footer>
            <x-button type="button" data-dialog-close>Cancel</x-button>
            <x-button primary type="submit" form="lead-project-edit-form">Save project</x-button>
        </x-slot:footer>
    </x-drawer>
@endif
