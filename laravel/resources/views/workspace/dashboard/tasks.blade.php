@use('App\Support\DisplayTime')
<section class="wd-card">
    <header class="wd-card-head">
        <h2><x-icon name="check" />Today’s Tasks @if($due > 0)<span class="wd-pill" title="Due by tonight">{{ $due }} due</span>@endif</h2>
        <a class="wd-link" href="{{ route('workspace.work.friendly') }}">View all <x-icon name="forward" class="icon-inline" /></a>
    </header>
    @if($tasks->isNotEmpty())
        <ul class="wd-tasks">
            @foreach($tasks as $task)
                @php($visit = $task->kind === 'site_visit')
                <li>
                    <a href="{{ $visit && $access->visits ? route('workspace.site-visits.show', [$task->lead_reference ?? $task->lead_public_id, $task->public_id]) : route('workspace.leads.show', $task->lead_reference ?? $task->lead_public_id) }}">
                        <i class="wd-check" aria-hidden="true"></i>
                        <span>{{ $task->title ?: ($visit ? 'Site visit' : 'Client follow-up') }} – {{ $task->lead }}
                            <small @class(['is-late' => DisplayTime::parse($task->starts_at)->isPast()])>{{ DisplayTime::format($task->starts_at, 'd M, g:i a') }}</small>
                        </span>
                    </a>
                </li>
            @endforeach
        </ul>
    @elseif(collect($steps)->contains('done', false))
        @include('workspace.dashboard.steps')
    @else
        <p class="wd-none">No open task. Follow-ups and site visits you schedule show up here.</p>
    @endif
</section>
