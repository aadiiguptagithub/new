<div class="context-drawer-stack">
    @if($canViewBoq)
        <div class="row">
            <a class="button button-primary" href="{{ route('workspace.boq.index') }}"><x-icon name="layers" />Transferred enquiries</a>
        </div>
    @endif

    @if(($boqScopes ?? collect())->isNotEmpty())
        <section class="context-drawer-section">
            <div class="context-drawer-head">
                <strong>Active Lead BOQ &amp; quotation workspaces ({{ $boqScopes->count() }})</strong>
                <small class="muted">Jump directly to a lead's BOQ Builder or Quotations:</small>
            </div>
            @if($boqScopes->count() > 3)
                <input
                    type="search"
                    class="context-boq-search"
                    placeholder="Search BOQ or lead name…"
                    aria-label="Search BOQ workspaces"
                    data-context-boq-filter
                    autocomplete="off"
                >
            @endif
            <div class="context-boq-list" data-context-boq-list>
                @foreach($boqScopes as $boqScope)
                    @php
                        $friendlyBoqUrl = route('workspace.boq.show', \App\Support\FriendlyUrl::ref($boqScope->url_reference ?? null, $boqScope->public_id, $boqScope->lead_name ?? null, $boqScope->name));
                        $scopeLeadRef = $boqScope->lead_url_reference ?? ($boqScope->lead_public_id ? \App\Support\FriendlyUrl::id($boqScope->lead_public_id, $boqScope->lead_name ?? null) : null);
                        $quoteCount = (int) ($boqScope->quote_count ?? 0);
                    @endphp
                    <div class="context-boq-card" data-context-boq-item="{{ mb_strtolower($boqScope->name.' '.($boqScope->lead_name ?? '')) }}">
                        <div class="context-boq-copy">
                            <strong>{{ $boqScope->name }}</strong>
                            <small>Lead: {{ $boqScope->lead_name ?? 'Enquiry BOQ' }} · Rev {{ $boqScope->revision }}</small>
                        </div>
                        <div class="context-boq-meta">
                            <a class="button" href="{{ $friendlyBoqUrl }}">BOQ</a>
                            @if($scopeLeadRef)
                                <a class="button" href="{{ route('workspace.quotations.index', ['lead' => $scopeLeadRef]) }}">Quotes ({{ $quoteCount }})</a>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    <details class="context-drawer-details" @if($activeClient || $activeProject) open @endif>
        <summary>Confirmed client projects (after finalization)</summary>
        <div class="context-drawer-details-body">
            @if($contextClients->isEmpty())
                <x-empty-state title="No client projects yet">Projects will appear here after an accepted quotation is converted into a client project.</x-empty-state>
            @else
                <form class="stack" method="post" action="{{ route('workspace.project-context.select') }}" data-project-context-form>
                    @csrf
                    <input type="hidden" name="from_drawer" value="1">
                    <label class="field">Client
                        <select name="client" data-context-client>
                            <option value="">No client selected (clear scope)</option>
                            @foreach($contextClients as $client)
                                <option value="{{ $client->public_id }}" @selected($activeClient?->public_id === $client->public_id)>{{ $client->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="field">Project
                        <select name="project" data-context-project>
                            <option value="">No project selected</option>
                            @foreach($contextProjects as $project)
                                @php($ownerClient = ($clientById ?? collect())->get($project->client_id))
                                @if($ownerClient)
                                    <option
                                        value="{{ $project->public_id }}"
                                        data-client="{{ $ownerClient->public_id }}"
                                        @if($activeClient && $activeClient->public_id !== $ownerClient->public_id) hidden @endif
                                        @selected($activeProject?->public_id === $project->public_id)
                                    >{{ $project->name }} · {{ $ownerClient->name }}</option>
                                @endif
                            @endforeach
                        </select>
                    </label>
                    <div class="row">
                        <x-button primary type="submit">Apply project scope</x-button>
                        <a class="button" href="{{ route('workspace.clients.index') }}">Clients</a>
                        <a class="button" href="{{ route('workspace.projects.index') }}">Projects</a>
                    </div>
                </form>
            @endif
        </div>
    </details>
</div>
