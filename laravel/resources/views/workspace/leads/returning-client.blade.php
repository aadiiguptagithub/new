{{-- "This is an existing client": shown on the lead page and on the lead's BOQ page when the enquiry comes from
     someone who is already a client, with their earlier projects. Needs $returningClient (App\Domain\Crm\ReturningClients). --}}
@use('App\Domain\Crm\ClientScope')
@use('App\Support\DisplayTime')
@use('App\Support\FriendlyUrl')
@php
    $knownClient = $returningClient->client;
    $canOpenClient = ClientScope::canRead() && app(ClientScope::class)->allowsClient((int) $knownClient->id);
    // On the client's own page the button goes to the client's profile card instead of opening the same page again.
    $onClientPage = request()->routeIs('workspace.clients.*', 'workspace.leads.client');
    $leadToUnlink = $lead ?? null;
    $canUnlink = ! $onClientPage && request()->routeIs('workspace.leads.*') && $leadToUnlink !== null && ($conversion ?? null) === null
        && \Illuminate\Support\Facades\Gate::allows(\App\Domain\Identity\Permission::ViewAllLeads->value);
    $moreProjects = $returningClient->project_count - $returningClient->projects->count();
@endphp
<section class="card returning-client" role="note" aria-label="Existing client" data-returning-client>
    <div class="returning-client-head">
        <x-badge tone="warning">Existing client</x-badge>
        <strong class="returning-client-title">{{ $knownClient->name }} is already a client &middot; enquiry no. {{ $returningClient->enquiry_number }}</strong>
        @if($canOpenClient)
            <a class="button" href="{{ $onClientPage ? '#client-profile' : route('workspace.clients.show', FriendlyUrl::ref($knownClient->url_reference ?? null, $knownClient->public_id, $knownClient->name)) }}"><x-icon name="user" />Open client</a>
        @endif
        @if($canUnlink)
            <form method="post" action="{{ route('workspace.leads.client.link', [$leadToUnlink->url_reference ?? $leadToUnlink->public_id, 'unlink']) }}" data-submit-once
                data-confirm="Take this lead off {{ $knownClient->name }}? Use this when it is a different person with the same phone or email. You can link it again.">
                @csrf
                <button type="submit" class="button" data-unlink-client><x-icon name="close" />Not this client</button>
            </form>
        @endif
    </div>
    @if($returningClient->projects->isNotEmpty())
        <ul class="returning-client-projects" aria-label="Earlier projects">
            @foreach($returningClient->projects as $earlier)
                <li>
                    <strong>{{ $earlier->name }}</strong>
                    <span class="muted">&middot; {{ ucfirst($earlier->status) }} &middot; created {{ DisplayTime::format($earlier->created_at, 'd M Y') }}@if($earlier->quotation_number) &middot; quotation {{ $earlier->quotation_number }}@endif</span>
                </li>
            @endforeach
        </ul>
        @if($moreProjects > 0)
            <p class="muted returning-client-note">and {{ $moreProjects }} more earlier {{ \Illuminate\Support\Str::plural('project', $moreProjects) }}.</p>
        @endif
    @else
        <p class="muted returning-client-note">No project has been created for this client yet.</p>
    @endif
    @if($returningClient->last_maker)
        <p class="muted returning-client-note" data-returning-last-maker>The last BOQ for this client was built by {{ $returningClient->last_maker }}.</p>
    @endif
    <p class="muted returning-client-note">This enquiry is its own lead with its own BOQ and quotation. When it is final, a new project is added under the same client.</p>
</section>
