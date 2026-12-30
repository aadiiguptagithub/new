@props(['activeWorkspace' => null, 'workspaceChoices' => collect(), 'boqContext' => null])
@if($boqContext)
    @if(! empty($boqContext['project']))
        <section class="context-bar" aria-label="Active workspace context">
            <div class="context-scope"><span class="context-dot" aria-hidden="true"></span><div><small>ACTIVE PROJECT</small><strong>Confirmed project</strong><span class="sr-only">{{ $activeWorkspace->name ?? 'Workspace' }}</span></div></div>
            <div class="context-item"><x-icon name="user" /><div><small>Client / Lead</small><span>{{ $boqContext['lead'] }}</span></div></div>
            <div class="context-item"><x-icon name="folder" /><div><small>Project</small><span>{{ $boqContext['project']->name }}</span></div></div>
            <div class="row context-switch">
                @if(! empty($boqContext['project_url']))<a class="button" href="{{ $boqContext['project_url'] }}">Open project</a>@endif
                @if($activeWorkspace)<x-button type="button" data-dialog-open="switch-project"><x-icon name="layers" />Switch lead &amp; BOQ</x-button>@endif
            </div>
        </section>
    @else
        <section class="context-bar" aria-label="Active workspace context">
            <div class="context-scope"><span class="context-dot" aria-hidden="true"></span><div><small>ACTIVE LEAD</small><strong>Lead BOQ</strong><span class="sr-only">{{ $activeWorkspace->name ?? 'Workspace' }}</span></div></div>
            <div class="context-item"><x-icon name="user" /><div><small>Lead / Enquiry</small><span>{{ $boqContext['lead'] }}</span></div></div>
            <div class="context-item"><x-icon name="layers" /><div><small>BOQ Scope</small><span>{{ $boqContext['scope'] }} · <em data-boq-context-status>{{ $boqContext['status'] }}</em></span></div></div>
            <div class="row context-switch">
                @if(! empty($boqContext['lead_url']))<a class="button" href="{{ $boqContext['lead_url'] }}">Open lead</a>@endif
                @if($activeWorkspace)<x-button type="button" data-dialog-open="switch-project"><x-icon name="layers" />Switch lead &amp; BOQ</x-button>@endif
            </div>
        </section>
    @endif
@elseif($activeClient || $activeProject)
    <section class="context-bar" aria-label="Active workspace context">
        <div class="context-scope"><span class="context-dot" aria-hidden="true"></span><div><small>ACTIVE PROJECT</small><strong>Selected scope</strong><span class="sr-only">{{ $activeWorkspace->name ?? 'Workspace' }}</span></div></div>
        <div class="context-item"><x-icon name="user" /><div><small>Client</small><span>{{ $activeClient?->name ?? '—' }}</span></div></div>
        <div class="context-item"><x-icon name="folder" /><div><small>Project</small><span>{{ $activeProject?->name ?? 'All client projects' }}</span></div></div>
        @if($activeWorkspace)
            <x-button type="button" data-dialog-open="switch-project" class="context-switch"><x-icon name="layers" />Switch lead &amp; BOQ</x-button>
        @endif
    </section>
@endif
