<x-drawer id="client-profile" title="Client profile" description="Contact, related projects and quick actions." class="sales-form-drawer sales-client-profile" initial-open wide>
    <div class="sales-profile">
        <x-sales-identity :name="$profile->name">{{ $profile->city ?? 'Location not set' }}</x-sales-identity>
        <x-badge tone="success">Active</x-badge>
    </div>
    <dl class="form-grid sales-contact-facts">
        <div><dt>Phone</dt><dd>{{ $profile->phone ?? '—' }}</dd></div>
        <div><dt>Email</dt><dd>{{ $profile->email ?? '—' }}</dd></div>
        <div><dt>Address</dt><dd>{{ $profile->address ?? '—' }}</dd></div>
    </dl>
    <x-card title="Linked projects">
        @forelse($linkedProjects as $project)
            <div class="sales-linked-project">
                <div><strong>{{ $project->name }}</strong><small class="muted">{{ ucfirst($project->status) }}</small></div>
                <a class="button" href="{{ route('workspace.projects.show', \App\Support\FriendlyUrl::ref($project->url_reference ?? null, $project->public_id, $profile->name, $project->name)) }}">Open project</a>
            </div>
        @empty
            <p class="muted">No projects linked yet.</p>
        @endforelse
    </x-card>
    <x-card title="Documents & files" description="Keep agreements, drawings and site documents together." class="client-directory">
        @include('workspace.documents.table', ['rows' => $profileDocuments])
    </x-card>
    <x-slot:footer>
        @php($friendlyProfile = \App\Support\FriendlyUrl::ref($profile->url_reference ?? null, $profile->public_id, $profile->name))
        <a class="button" href="{{ route('workspace.clients.show', $friendlyProfile) }}">Open full profile</a>
        @can(App\Domain\Identity\Permission::FinalizeQuotation->value)
            <a class="button button-primary" href="{{ route('workspace.clients.edit', $friendlyProfile) }}">Edit client</a>
        @endcan
    </x-slot:footer>
</x-drawer>