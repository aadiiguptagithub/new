@use('Carbon\CarbonImmutable')
@use('Illuminate\Support\Str')
<div class="table-scroll" role="region" aria-label="Lead tasks" tabindex="0" data-drag-scroll>
    <table class="client-table ld-pro-table sv-task-table">
        <thead>
            <tr>
                <th scope="col">Lead</th>
                <th scope="col">Work &amp; location</th>
                <th scope="col">Schedule (IST)</th>
                <th scope="col">Assignee</th>
                <th scope="col">Status</th>
                <th scope="col">Actions</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $task)
                @php
                    $taskIst = CarbonImmutable::parse($task->starts_at, 'UTC')->setTimezone('Asia/Kolkata');
                    $taskRescheds = (int) ($task->reschedule_count ?? 0);
                    $taskTone = match ($task->state) {
                        'complete' => 'green',
                        'cancelled' => 'red',
                        default => $taskIst->isPast() ? 'red' : 'amber',
                    };
                @endphp
                <tr class="ld-row">
                    <th scope="row" class="ld-lead-cell">
                        <a class="ld-name-link" href="{{ route('workspace.leads.show', $task->lead_url_reference ?? $task->lead_public_id) }}"><strong>{{ $task->lead_name }}</strong></a>
                    </th>
                    <td>
                        <div class="sv-location-cell">
                            <strong class="sv-visit-purpose">{{ $task->title ?? ($task->kind === 'site_visit' ? 'Site visit' : 'Follow-up') }}</strong>
                            @if($task->location)<small class="muted">{{ $task->location }}</small>@endif
                            @if($task->notes)<p class="ld-remark-snippet">{{ Str::limit($task->notes, 80) }}</p>@endif
                        </div>
                    </td>
                    <td>
                        <div class="ld-worked-cell">
                            <strong class="ld-worked-ago">{{ $taskIst->format('d M Y, g:i a') }} IST</strong>
                            @if($taskRescheds > 0)
                                <span class="sv-resched-badge"><x-icon name="refresh" class="icon-inline" /> Rescheduled {{ $taskRescheds }}×</span>
                            @endif
                        </div>
                    </td>
                    <td><span class="sv-visitor-pill">{{ $task->assignee }}</span></td>
                    <td>
                        <span class="ld-stage-select-wrap ld-tone-{{ $taskTone }}">
                            <span class="ld-stage-dot" aria-hidden="true"></span>
                            <span>{{ $task->state === 'complete' ? 'Completed' : ucfirst($task->state) }}</span>
                        </span>
                    </td>
                    <td>
                        @if($task->state === 'open')
                            <div class="ld-actions-cell">
                                @if($task->kind === 'site_visit')
                                    <span class="muted">Managed in Site Visits</span>
                                @else
                                    <details class="sv-inline-resched">
                                        <summary class="button ld-view-btn">Reschedule</summary>
                                        <div class="sv-inline-resched-pop">
                                            @include('workspace.leads.task-reschedule')
                                        </div>
                                    </details>
                                @endif
                                @if($task->kind !== 'site_visit')
                                <form method="post" action="{{ route('workspace.leads.tasks.update', [$task->lead_public_id, $task->public_id]) }}" class="ld-actions-cell">
                                    @csrf @method('PATCH')
                                    <button type="submit" class="button ld-view-btn" name="state" value="complete">Complete</button>
                                    <button type="submit" class="button ld-view-btn" name="state" value="cancelled">Cancel</button>
                                </form>
                                @endif
                            </div>
                        @elseif($task->kind === 'site_visit')
                            <span class="muted">Managed in Site Visits</span>
                        @else
                            <span class="muted">—</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6">{{ $empty }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
<footer class="table-footer">{{ $rows->links() }}</footer>
