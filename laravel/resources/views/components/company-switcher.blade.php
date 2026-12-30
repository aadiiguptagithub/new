@props(['activeWorkspace' => null, 'workspaceChoices' => collect()])
@if($workspaceChoices->count() > 1)
    <x-drawer id="switch-company" title="Switch company">
        <p class="muted">Choose another company you belong to. Client and project context will be cleared.</p>
        <form method="post" action="{{ route('workspace.tenants.switch') }}" class="stack">@csrf
            <label class="field">Company workspace<select name="tenant" required>
                @foreach($workspaceChoices as $choice)<option value="{{ $choice->public_id }}" @selected($activeWorkspace?->public_id === $choice->public_id)>{{ $choice->name }} · {{ ($choice->custom_role_name ?? null) ?: \App\Domain\Tenancy\WorkspaceRoles::label($choice->role) }}</option>@endforeach
            </select></label>
            <x-button primary>Switch company</x-button>
        </form>
    </x-drawer>
@endif
