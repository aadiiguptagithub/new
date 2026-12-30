<div class="admin-devices">
    @foreach($devices as $device)
        @php($current = $device->device === session('platform_device'))
        <article @class(['admin-device', 'is-current' => $current])>
            <div class="admin-device-title">
                <strong>{{ $device->browser }} · #{{ $device->slot }}</strong>
                @if($current)<span>This device</span>@endif
            </div>
            <small>IP {{ $device->ip ?: 'Unavailable' }} · Signed in {{ \Carbon\Carbon::createFromTimestamp($device->signed_at, 'Asia/Kolkata')->format('d M, g:i:s A') }} IST</small>
            <small>Last active {{ $current ? 'now' : \Carbon\Carbon::createFromTimestamp($device->seen_at)->diffForHumans() }}</small>
            @unless($current)
                <form method="post" action="{{ route($choosing ? 'platform.devices.replace' : 'platform.device.destroy') }}" data-submit-once>
                    @csrf
                    @unless($choosing)
                        @method('DELETE')
                    @endunless
                    <input type="hidden" name="device" value="{{ $device->device }}">
                    @if($choosing)
                        <button class="button button-small" type="submit">Sign out this session &amp; continue</button>
                    @else
                        <x-session-confirm :id="'revoke-device-'.$device->slot" action="Sign out this session" title="Sign out this session?" confirm="Confirm sign out">
                            {{ $device->browser }} (#{{ $device->slot }}) will be signed out. This device will stay signed in.
                        </x-session-confirm>
                    @endif
                </form>
            @endunless
        </article>
    @endforeach
</div>
