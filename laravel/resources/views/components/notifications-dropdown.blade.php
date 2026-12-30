@props(['panel', 'items' => [], 'tenantId' => null])
@php
    $count = count($items);
    $allUrl = route($panel->value.'.notifications');
    $readRoute = route($panel->value.'.notifications.read');
    $sig = \App\Support\PanelNotifications::signature($items);
    $resolvedTenantId = $tenantId ?? ($panel->value === 'workspace' ? (request()->attributes->get('membership')->tenant_id ?? session('tenant_id')) : null);
    $isRead = \App\Support\PanelNotifications::isRead($items, session(\App\Support\PanelNotifications::seenKey($panel, $resolvedTenantId)));
    $events = array_values(array_map(fn (array $item): array => array_intersect_key($item, array_flip(['key', 'alert', 'title', 'meta', 'href'])), array_filter($items, fn (array $item): bool => isset($item['key']))));
@endphp
<details
    class="notify-menu"
    data-topbar-notifications
    data-notify-feed="{{ route($panel->value.'.notifications.feed') }}"
    data-notify-scope="{{ substr(hash('sha256', $panel->value.'|'.$resolvedTenantId.'|'.auth()->id()), 0, 16) }}"
    data-notify-items="{{ json_encode($events) }}"
>
    <summary class="button button-icon topbar-notify-btn" aria-label="Notifications" title="Notifications">
        <x-icon name="bell" />
        @if($count > 0 && ! $isRead)
            <span class="topbar-notify-dot" aria-hidden="true"></span>
        @endif
    </summary>
    <div class="notify-menu-popover" role="region" aria-label="Notifications">
        <header class="notify-popover-head">
            <div class="notify-popover-title">
                <strong>Notifications</strong>
                @if($count > 0)
                    <span class="notify-count-pill">{{ $count }}</span>
                @endif
            </div>
            <div class="row">
                <button type="button" class="notify-sound" data-notify-sound aria-pressed="true" title="Bell sound for new notifications">
                    <span data-notify-sound-on><x-icon name="sound" /></span>
                    <span data-notify-sound-off hidden><x-icon name="mute" /></span>
                    <span class="sr-only" data-notify-sound-label>Bell sound on</span>
                </button>
                @if($count > 0 && ! $isRead)
                    <form method="post" action="{{ $readRoute }}">
                        @csrf
                        <input type="hidden" name="signature" value="{{ $sig }}">
                        <button type="submit" class="notify-head-link">Mark read</button>
                    </form>
                @endif
                <a class="notify-head-link" href="{{ $allUrl }}">View all</a>
            </div>
        </header>

        <div class="notify-popover-list">
            @forelse($items as $item)
                <a class="notify-item" href="{{ $item['href'] }}">
                    <span class="notify-item-icon" aria-hidden="true">
                        <x-icon :name="$item['icon'] ?? 'bell'" />
                    </span>
                    <span class="notify-item-copy">
                        <span class="notify-item-top">
                            <span class="notify-item-tag">{{ $item['tag'] }}</span>
                            @if(! empty($item['time']))
                                <small>{{ $item['time'] }}</small>
                            @endif
                        </span>
                        <strong>{{ $item['title'] }}</strong>
                        @if(! empty($item['meta']))
                            <span class="notify-item-meta">{{ $item['meta'] }}</span>
                        @endif
                    </span>
                </a>
            @empty
                <div class="notify-empty">
                    <span class="notify-empty-icon" aria-hidden="true"><x-icon name="bell" /></span>
                    <strong>All caught up</strong>
                    <span class="notify-empty-sub">No unread announcements, due tasks, or open alerts right now.</span>
                </div>
            @endforelse
        </div>

        <footer class="notify-popover-foot">
            @if($panel->value === 'workspace')
                <a href="{{ route('workspace.announcements.support') }}"><x-icon name="megaphone" />Announcements</a>
                <a href="{{ $allUrl }}">All updates <x-icon name="forward" /></a>
            @else
                <a href="{{ $allUrl }}">Open notifications page <x-icon name="forward" /></a>
            @endif
        </footer>
    </div>
</details>
