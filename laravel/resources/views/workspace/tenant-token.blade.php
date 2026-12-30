@component('layouts.auth', [
    'panel' => $panel,
    'title' => 'Enter workspace PIN',
    'description' => 'This device has not opened '.$workspaceName.' before. Enter that workspace\'s 4-digit PIN to continue. Ask the workspace owner if you do not have it.',
])
    @if(session('status'))
        <div class="alert alert-success" role="status">{{ session('status') }}</div>
    @endif
    <form action="{{ route('workspace.tenant-token.verify') }}" method="post" data-submit-once class="stack">
        @csrf
        <label class="field" for="tenant-workspace-token">4-digit PIN for {{ $workspaceName }}
            <input class="token-input" id="tenant-workspace-token" name="workspace_token" type="text" inputmode="numeric" pattern="[0-9]{4}" minlength="4" maxlength="4" autocomplete="off" placeholder="0000" required autofocus>
        </label>
        @error('workspace_token')<p class="field-error" role="alert">{{ $message }}</p>@enderror
        <p class="muted">{{ $attemptsLeft }} attempt(s) left.</p>
        <x-button :primary="true">Verify PIN &amp; open workspace</x-button>
    </form>
    @foreach($otherWorkspaces as $workspace)
        <form action="{{ route('workspace.tenants.switch') }}" method="post" data-submit-once class="stack">
            @csrf
            <input type="hidden" name="tenant" value="{{ $workspace->public_id }}">
            <x-button>Go back to {{ $workspace->name }}</x-button>
        </form>
    @endforeach
    <form action="{{ route('workspace.logout') }}" method="post" class="stack">
        @csrf
        <x-button>Sign out</x-button>
    </form>
@endcomponent
