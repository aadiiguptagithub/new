@props(['alert', 'count', 'access', 'query', 'note' => null])
@php
    /** @var \App\Support\DashboardAlert $face */
    $face = \App\Support\DashboardAlert::named($alert);
    $page = $face->page($access, $query);
    $tag = $page === null ? 'button' : 'a';
@endphp
{{-- A click opens the first rows in a popup. In a new tab, or without scripts, the link leads to the full list. --}}
<{{ $tag }} @if($page) href="{{ $page }}" @else type="button" @endif class="wd-alert wd-alert-{{ $face->tone }} {{ $count > 0 ? '' : 'is-clear' }}"
    data-dialog-open="dashboard-popup" data-drawer-title="{{ $face->title }}" data-drawer-note="{{ $note ?? $face->note }}" data-drawer-url="{{ route('workspace.dashboard.alert', ['alert' => $alert] + $query) }}">
    <span class="wd-alert-icon" aria-hidden="true"><x-icon :name="$face->icon" /></span>
    <span class="wd-alert-copy"><strong>{{ $face->title }}</strong><small>{{ $note ?? $face->note }}</small></span>
    <b class="wd-alert-count">{{ $count }}</b>
    <x-icon name="forward" class="wd-alert-go" />
</{{ $tag }}>
