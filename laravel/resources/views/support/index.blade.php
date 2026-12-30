@php
    $isWorkspace = $panel === App\Domain\Identity\Panel::Workspace;
@endphp
@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => $isWorkspace ? 'Support Tickets' : 'Customer Support Chat',
    'description' => $isWorkspace
        ? 'Real-time workspace-isolated support messenger with Platform Support.'
        : 'Real-time support chat across all customer studios with priority & staff assignment.',
    'heroScreen' => 'tickets',
])
    @slot('pageActions')
        @if($isWorkspace)
            <a class="button" href="{{ route('workspace.help.support') }}"><x-icon name="book" />Knowledge Base</a>
        @endif
    @endslot

    @include('support.chat-shell', [
        'panel' => $panel,
        'account' => $account,
        'rows' => $rows,
        'filters' => $filters ?? [],
        'latestPreviews' => $latestPreviews ?? [],
        'unreadByTicket' => $unreadByTicket ?? [],
        'stateCounts' => $stateCounts ?? null,
        'thread' => null,
    ])
@endcomponent
