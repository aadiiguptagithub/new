@php
    $isWorkspace = $panel === App\Domain\Identity\Panel::Workspace;
@endphp
@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => $thread->subject,
    'description' => $isWorkspace ? 'Support Chat · '.$thread->company : 'Studio Support Chat · '.$thread->company,
    'heroScreen' => 'tickets',
])
    @slot('pageActions')
        @if($isWorkspace)
            <a class="button" href="{{ route('workspace.help.support') }}"><x-icon name="book" />Knowledge Base</a>
        @endif
        <a class="button" href="{{ route($isWorkspace ? 'workspace.tickets.support' : 'platform.tickets.index') }}">All chats</a>
    @endslot

    @include('support.chat-shell', [
        'panel' => $panel,
        'account' => $account,
        'rows' => $rows ?? collect(),
        'filters' => $filters ?? [],
        'latestPreviews' => $latestPreviews ?? [],
        'unreadByTicket' => $unreadByTicket ?? [],
        'stateCounts' => $stateCounts ?? null,
        'thread' => $thread,
        'messages' => $messages,
        'notifications' => $notifications ?? collect(),
        'unread' => $unread ?? 0,
        'assignees' => $assignees ?? collect(),
    ])
@endcomponent
