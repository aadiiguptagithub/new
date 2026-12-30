@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => 'Mobile Devices',
    'description' => 'Manage Android app tokens connected to this workspace for call log sync.',
])
    <section class="card mobile-devices-card">
        <div class="lead-detail-card-heading mobile-devices-head">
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
            <div class="table-wrap mobile-devices-table">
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

            <div class="mobile-devices-list" aria-label="Connected mobile devices">
                @foreach($tokens as $token)
                    <article class="mobile-device-item">
                        <div class="mobile-device-item-top">
                            <strong>{{ $token->device_name ?: 'Android device' }}</strong>
                            @if($token->can_revoke ?? true)
                                <form method="post" action="{{ route('workspace.mobile-devices.destroy', $token->id) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="button button-danger">Revoke</button>
                                </form>
                            @else
                                <x-badge tone="neutral">Owner device</x-badge>
                            @endif
                        </div>
                        @if($canManageAll)
                            <p class="muted">{{ $token->user_name }} · {{ $token->user_email }}</p>
                        @endif
                        <dl class="mobile-device-meta">
                            <div><dt>Device ID</dt><dd><code>{{ $token->device_id }}</code></dd></div>
                            <div><dt>Last used</dt><dd>{{ $token->last_used_at ? \App\Support\DisplayTime::format($token->last_used_at, 'd M Y, g:i a', true) : 'Never' }}</dd></div>
                            <div><dt>Expires</dt><dd>{{ $token->expires_at ? \App\Support\DisplayTime::format($token->expires_at, 'd M Y', true) : '—' }}</dd></div>
                        </dl>
                    </article>
                @endforeach
            </div>
        @endif
    </section>
@endcomponent
