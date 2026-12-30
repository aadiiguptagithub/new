{{-- Every WhatsApp page: heading, a notice when the plan has no WhatsApp, then the content or its empty state. --}}
@props(['panel', 'account', 'title', 'help' => '', 'state' => 'ready', 'inPlan' => true, 'backHref' => null, 'backLabel' => null, 'script' => null, 'inbox' => false])
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => $title, 'description' => $help, 'hidePageHeading' => true])
    <div {{ $attributes->class(['wa-page', 'wa-page-inbox' => $inbox]) }} data-wa-page="{{ $script }}" data-wa-csrf="{{ csrf_token() }}"
        data-wa-api="{{ Str::beforeLast(route('workspace.api.whatsapp.connections.index', absolute: false), '/connections') }}" data-wa-pages="{{ Str::beforeLast(route('workspace.whatsapp.chats', absolute: false), '/chats') }}">
        @unless($inbox && $state === 'ready')
            <header class="wa-head">
                <div>
                    @if($backHref)<a class="wa-back" href="{{ $backHref }}"><x-icon name="forward" />{{ $backLabel }}</a>@endif
                    <h1>{{ $title }}</h1>
                    <p>{{ $help }}</p>
                </div>
                @isset($actions)<div class="wa-head-actions">{{ $actions }}</div>@endisset
            </header>
        @endunless
        @unless($inPlan)
            <x-wa.plan-notice />
        @endunless
        @if($state === 'empty')
            {{ $empty }}
        @else
            {{ $slot }}
        @endif
        {{-- Panels opened from the page heading must exist in every state. --}}
        {{ $extras ?? '' }}
    </div>
@endcomponent
