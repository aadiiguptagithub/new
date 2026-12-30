{{-- The mail link keeps working after it was used: it then opens the workspace, and must not ask the person to accept again. --}}
@php($alreadyJoined = ($invite->status ?? 'invited') === 'active')
@php($invitedRole = ($invite->custom_role_name ?? null) ?: \App\Domain\Tenancy\WorkspaceRoles::label((string) $invite->role))
@component('layouts.auth', ['panel' => $panel, 'title' => $alreadyJoined ? 'Invitation already accepted' : 'Accept workspace invitation', 'description' => $alreadyJoined ? 'You already belong to this workspace.' : 'Confirm your workspace membership invitation.'])
    <div class="stack">
        <h1>{{ $alreadyJoined ? 'Open' : 'Join' }} {{ $invite->studio_name }}</h1>
        <p class="muted">
            @if($alreadyJoined)
                You already accepted this invitation and work as <strong>{{ $invitedRole }}</strong> in
                <strong>{{ $invite->studio_name }}</strong>. Open the workspace below.
            @else
                You have been invited as <strong>{{ $invitedRole }}</strong> in
                <strong>{{ $invite->studio_name }}</strong>. Confirm below to activate access and switch into this workspace.
            @endif
        </p>
        <form method="post" action="{{ $postUrl }}" class="stack" data-submit-once>
            @csrf
            <x-button primary>{{ $alreadyJoined ? 'Open workspace' : 'Accept & open workspace' }}</x-button>
        </form>
    </div>
@endcomponent
