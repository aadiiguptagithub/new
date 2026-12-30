@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => 'Mobile Devices',
    'description' => 'Manage Android app tokens connected to this workspace for call log sync.',
])
    <section class="card">
        <div class="lead-detail-card-heading">
            <div class="ld-card-title-wrap">
                <h2>Connected devices</h2>
                <p class="ld-card-sub">
                    @if($canManageAll)
                        Showing all mobile device tokens in this workspace.
                    @else
                        Showing your mobile device tokens in this workspace.
                    @endif
                </p>
            </div>
        </div>

        @if($tokens->isEmpty())
            <p class="muted">No mobile devices are currently connected.</p>
        @else
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Device</th>
                            @if($canManageAll)
                                <th>Member</th>
                            @endif
                            <th>Device ID</th>
                            <th>Last used</th>
                            <th>Expires</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($tokens as $token)
                            <tr>
                                <td><strong>{{ $token->device_name ?: 'Android device' }}</strong></td>
                                @if($canManageAll)
                                    <td>{{ $token->user_name }} <span class="muted">({{ $token->user_email }})</span></td>
                                @endif
                                <td><code>{{ $token->device_id }}</code></td>
                                <td>{{ $token->last_used_at ? \App\Support\DisplayTime::format($token->last_used_at, 'd M Y, g:i a', true) : 'Never' }}</td>
                                <td>{{ $token->expires_at ? \App\Support\DisplayTime::format($token->expires_at, 'd M Y', true) : '—' }}</td>
                                <td class="text-right">
                                    @if($token->can_revoke ?? true)
                                        <form method="post" action="{{ route('workspace.mobile-devices.destroy', $token->id) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="button button-danger">Revoke</button>
                                        </form>
                                    @else
                                        <span class="muted">Owner device</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endcomponent
