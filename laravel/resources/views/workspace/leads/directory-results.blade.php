@use('App\Domain\Crm\LeadHandlers')
@use('App\Domain\Crm\LeadJourney')
@use('App\Domain\Crm\LeadSource')
@use('App\Support\DisplayTime')
@use('App\Support\LeadRowIcons')
@use('Carbon\CarbonImmutable')
@use('Illuminate\Support\Str')
@php
    $labels = ['campaign_id' => 'Campaign', 'ad_set_id' => 'Ad set', 'ad_group_id' => 'Ad group', 'ad_id' => 'Ad', 'form_id' => 'Form'];
    $sourceLabels = collect($sources)->mapWithKeys(fn ($source) => [$source->value => $source->label()])->all();
    $assigneeOptions = ['' => 'Any co-worker', 'unassigned' => 'Unassigned'];
    foreach ($intakeAssignees as $member) {
        $assigneeOptions[$member->public_id] = $member->name.(($currentMemberPublicId ?? null) === $member->public_id ? ' (Me)' : '');
    }
    $chipGroups = $groups ?? [
        ['name' => 'source', 'label' => 'Lead source / platform', 'options' => ['' => 'Any source'] + $sourceLabels],
        ['name' => 'status', 'label' => 'Status', 'options' => ['' => 'Any status'] + $statuses->pluck('name', 'public_id')->all()],
        ['name' => 'assignee', 'label' => 'Co-worker', 'options' => $assigneeOptions],
        ['name' => 'traffic', 'label' => 'Traffic type', 'options' => ['' => 'All traffic', 'paid' => 'Paid', 'organic' => 'Organic', 'unknown' => 'Unknown']],
    ];
    if (! isset($groups)) {
        foreach ($labels as $key => $label) {
            $chipGroups[] = ['name' => $key, 'label' => $label, 'options' => [], 'remote' => true];
        }
    }
    foreach (\App\Domain\Crm\LeadDirectoryFilters::OPTIONS as $key => [$label, $values]) {
        $chipGroups[] = ['name' => $key, 'label' => $label, 'options' => $values];
    }
    foreach (['disposition' => 'Latest outcome', 'remark' => 'Remark contains', 'website_page' => 'Website page'] as $key => $label) {
        $chipGroups[] = ['name' => $key, 'label' => $label, 'options' => []];
    }
    foreach (\App\Domain\Crm\LeadDirectoryFilters::DATES as $key => $label) {
        foreach (['from', 'to'] as $side) {
            $chipGroups[] = ['name' => $key.'_'.$side, 'label' => $label.' '.$side, 'options' => []];
        }
    }
    $canBulkManage = \Illuminate\Support\Facades\Gate::allows(\App\Domain\Identity\Permission::DeleteLeads->value);
    // Asked once for the table, not once for every line.
    $canSeeBoq = \Illuminate\Support\Facades\Gate::any([\App\Domain\Identity\Permission::ViewBoq->value, \App\Domain\Identity\Permission::EditBoq->value]);
    $isArchiveScreen = request()->routeIs('workspace.archive.*') || (($filters['view'] ?? '') === 'archived');
    $bulkReturnTo = $isArchiveScreen ? 'archive' : 'leads';
    // One list each for the whole table: a row only says which entry is chosen.
    $ownerPicks = LeadHandlers::picks($ownerChoices, $currentMemberPublicId ?? null);
    $stagePicks = $statuses->map(fn ($status) => ['value' => $status->public_id, 'label' => $status->name, 'tone' => match ($status->stage) {
        'closed' => mb_strtolower(trim((string) $status->name)) === 'won' ? 'green' : 'red',
        'qualified', 'active' => 'green',
        default => 'amber',
    }])->values();
@endphp
<div class="ld-ajax-results" data-lead-ajax-results data-owner-picks="{{ json_encode($ownerPicks) }}" data-stage-picks="{{ json_encode($stagePicks) }}">
    <div class="chip-options" aria-label="Active lead filters" @if(! array_filter(\Illuminate\Support\Arr::except($filters, ['page', 'search', 'view']))) hidden @endif>
        @if(collect(\Illuminate\Support\Arr::except($filters, ['page', 'search', 'view']))->filter(fn ($value) => filled($value))->isNotEmpty())
            <a class="chip" data-lead-ajax-link data-no-soft-nav href="{{ route('workspace.leads.index', \Illuminate\Support\Arr::only($filters, ['view', 'search'])) }}">Clear all filters</a>
        @endif
        @foreach($chipGroups as $group)
            @php
                $choice = $filters[$group['name']] ?? null;
            @endphp
            @if($choice !== null)
                @php
                    $without = \Illuminate\Support\Arr::except($filters, $group['name'] === 'source' || ($group['remote'] ?? false) ? ['page', $group['name'], ...LeadSource::ATTRIBUTION] : ['page', $group['name']]);
                @endphp
                <a class="chip" href="{{ route('workspace.leads.index', $without) }}" aria-label="Remove {{ $group['label'] }} filter" data-lead-ajax-link data-no-soft-nav>{{ $group['label'] }} · {{ $group['options'][$choice] ?? $choice }} <x-icon name="close" class="icon-inline" /></a>
            @endif
        @endforeach
    </div>
    @if($canBulkManage)
        <div class="ld-bulk-bar" data-lead-bulk-bar hidden>
            <div class="ld-bulk-summary">
                <strong data-lead-bulk-count>0 selected</strong>
                <button type="button" class="button" data-lead-bulk-clear>Clear</button>
            </div>
            <div class="ld-bulk-actions">
                @if($isArchiveScreen)
                    <form method="post" action="{{ route('workspace.leads.bulk-restore') }}" data-lead-bulk-form>
                        @csrf
                        <input type="hidden" name="return_to" value="archive">
                        <div data-lead-bulk-inputs></div>
                        <button type="submit" class="button">Restore selected</button>
                    </form>
                @else
                    <form method="post" action="{{ route('workspace.leads.bulk-archive') }}" data-lead-bulk-form>
                        @csrf
                        <input type="hidden" name="return_to" value="leads">
                        <div data-lead-bulk-inputs></div>
                        <button type="submit" class="button">Archive selected</button>
                    </form>
                @endif
                <form method="post" action="{{ route('workspace.leads.bulk-delete') }}" data-lead-bulk-form data-confirm="Permanently delete selected leads, their activity history and all site visit files? Archive preserves the history. Leads with a BOQ, quotation or project will be skipped.">
                    @csrf
                    <input type="hidden" name="return_to" value="{{ $bulkReturnTo }}">
                    <div data-lead-bulk-inputs></div>
                    <button type="submit" class="button button-danger">Delete selected</button>
                </form>
            </div>
        </div>
    @endif
    <div class="table-scroll" role="region" aria-label="Lead directory" tabindex="0" data-assign-csrf="{{ csrf_token() }}" data-drag-scroll>
        <table class="client-table ld-pro-table" data-lead-directory-table>
            <thead>
                <tr>
                    @if($canBulkManage)
                        <th scope="col" class="ld-check-col"><input type="checkbox" class="ld-row-check" aria-label="Select all visible leads" data-lead-select-all></th>
                    @endif
                    <th scope="col" data-lead-col="lead">Lead &amp; contact</th>
                    <th scope="col" data-lead-col="owner">Owner</th>
                    <th scope="col" data-lead-col="stage">Stage / status</th>
                    <th scope="col" data-lead-col="followup">Follow-up</th>
                    <th scope="col" data-lead-col="visit">Site visit</th>
                    <th scope="col" data-lead-col="worked">Last worked</th>
                    <th scope="col" data-lead-col="remark">Last remark</th>
                    <th scope="col" data-lead-col="actions">Actions</th>
                </tr>
            </thead>
            <tbody>
            @php
                $icons = LeadRowIcons::draw();
                $assigneeLabels = [];
                foreach ($intakeAssignees as $member) {
                    $assigneeLabels[$member->public_id] = $member->name.(($currentMemberPublicId ?? null) === $member->public_id ? ' (Me)' : '');
                }
            @endphp
            @forelse($leads as $entry)
                @php
                    $journey = $journeys->get($entry->id);
                    $intake = json_decode($entry->intake ?? '{}', true) ?: [];
                    $leadRef = $entry->url_reference ?? $entry->public_id;
                    $leadUrl = route('workspace.leads.show', $leadRef);
                    $follow = $journey->next_follow_up ?? $entry->callback_at;
                    $visit = $journey->next_site_visit ?? null;
                    $visitPublicId = $journey->next_site_visit_public_id ?? null;
                    $visitReschedules = (int) ($journey->next_site_visit_reschedules ?? 0);
                    $totalVisits = (int) ($journey->total_site_visits ?? 0);
                    $visitStatus = $journey ? LeadJourney::siteVisitStatus($journey) : null;
                    $leadDefaultLoc = trim((string) ($intake['property_address'] ?? $intake['city'] ?? ''));
                    $leadDefaultLat = (string) ($intake['property_lat'] ?? '');
                    $leadDefaultLng = (string) ($intake['property_lng'] ?? '');
                    $stageKey = (string) ($entry->stage ?? 'new');
                    $dotTone = match (true) {
                        $stageKey === 'closed' => mb_strtolower(trim((string) $entry->status)) === 'won' || (int) ($journey->converted ?? 0) > 0 ? 'green' : 'red',
                        $stageKey === 'qualified' || (int) ($journey->converted ?? 0) > 0 => 'green',
                        $stageKey === 'active' || ($journey->last_worked_at ?? null) !== null => 'green',
                        default => 'amber',
                    };
                    $lastWorkedAt = $journey->last_worked_at ?? null;
                    $lastWorkedHuman = $lastWorkedAt ? CarbonImmutable::parse((string) $lastWorkedAt, 'UTC')->diffForHumans() : null;
                    $lastRemark = $journey->last_remark ?? null;
                    $followUtc = $follow ? CarbonImmutable::parse((string) $follow, 'UTC') : null;
                    $followOverdue = $followUtc !== null && $followUtc->lt(\App\Support\WorkScheduleClock::current()->today) && $stageKey !== 'closed';
                    $recentRemarks = $journey->recent_remarks ?? [];
                    $remarksCount = (int) ($journey->remarks_count ?? count($recentRemarks));
                    $conversationUrl = route('workspace.leads.show', [$leadRef, 'tab' => 'conversation']);
                    $currentStatusObj = $statuses->firstWhere('public_id', (string) ($entry->status_public_id ?? '')) ?? $statuses->first();
                    $mobileStatusName = $currentStatusObj->name ?? ($entry->status ?? 'New');
                    $mobileFollowTone = null;
                    $mobileFollowLabel = null;
                    if ($followUtc !== null) {
                        $istClock = \App\Support\WorkScheduleClock::current();
                        $followIst = $followUtc->setTimezone('Asia/Kolkata');
                        if ($followOverdue) {
                            $mobileFollowTone = 'is-overdue';
                        } elseif ($followUtc->lt($istClock->today->endOfDay())) {
                            $mobileFollowTone = 'is-today';
                        } else {
                            $mobileFollowTone = 'is-upcoming';
                        }
                        $mobileFollowLabel = $followIst->format('d M, g:i a');
                    }
                    $mobileOwnerName = ($canViewAllLeads ?? Gate::allows(\App\Domain\Identity\Permission::ViewAllLeads->value))
                        ? ($assigneeLabels[$entry->assignee_public_id ?? ''] ?? ($entry->assignee_name ?? null))
                        : null;
                @endphp
                <tr class="ld-row" data-card-href="{{ $leadUrl }}">
                    @if($canBulkManage)
                        <td class="ld-check-col">
                            <input type="checkbox" class="ld-row-check" value="{{ $entry->public_id }}" aria-label="Select {{ $entry->name }}" data-lead-row-check>
                        </td>
                    @endif
                    @include('workspace.leads.lead-cell', ['from' => 'leads'])

                    @include('workspace.leads.owner-cell')

                    {{-- 3. Stage / Status (Custom SaaS Popover Dropdown) --}}
                    <td data-lead-col="stage">
                        @php
                            $currentStatusId = (string) ($entry->status_public_id ?? '');
                            $currentStatusObj = $statuses->firstWhere('public_id', $currentStatusId) ?? $statuses->first();
                            $currentStatusName = $currentStatusObj->name ?? ($entry->status ?? 'New');
                        @endphp
                        <div
                            class="ld-cselect"
                            data-ld-cselect="stage"
                            data-lead-status-url="{{ route('workspace.leads.quick-status', $entry->public_id) }}"
                            data-current-value="{{ $currentStatusId }}"
                        >
                            <button
                                type="button"
                                class="ld-stage-select-wrap ld-stage-trigger ld-tone-{{ $dotTone }}"
                                aria-haspopup="listbox"
                                aria-expanded="false"
                                aria-label="Stage for {{ $entry->name }}"
                                data-ld-cselect-btn
                            >
                                <span class="ld-stage-dot" aria-hidden="true"></span>
                                <span class="ld-cselect-text" data-ld-cselect-label>{{ $currentStatusName }}</span>
                                <span class="ld-cselect-caret" aria-hidden="true">{!! $icons['chevron'] !!}</span>
                            </button>
                        </div>
                    </td>

                    {{-- 4. Follow-up --}}
                    <td data-lead-col="followup">
                        <button
                            type="button"
                            class="{{ $follow ? 'ld-sched-pill '.($followOverdue ? 'is-overdue' : 'is-followup') : 'ld-sched-empty' }}"
                            data-dialog-open="lead-follow-up-drawer"
                            data-drawer-url="{{ route('workspace.leads.follow-ups.drawer', $leadRef) }}"
                            title="{{ $follow ? 'Change this follow-up or add another' : 'Add a follow-up' }}"
                            aria-label="{{ $follow ? 'Follow-up on '.DisplayTime::format($follow, 'd M, g:i a').'. Change or add' : 'Add a follow-up' }} for {{ $entry->name }}"
                        >@if($follow){!! $icons['clock'] !!}<span>{{ DisplayTime::format($follow, 'd M, g:i a') }}</span>@else+ Follow-up @endif</button>
                    </td>

                    {{-- 5. Site Visit (Separate Column + Hover Tooltip Listing All Pending / Completed / Overdue Visits) --}}
                    <td data-lead-col="visit">
                        @php
                            $allLeadVisits = $journey->site_visits ?? [];
                            $visitUtcObj = $visit ? CarbonImmutable::parse((string) $visit, 'UTC') : null;
                            $visitIsOverdue = $visitUtcObj !== null && $visitUtcObj->isPast() && $stageKey !== 'closed';
                            $vPendingCount = 0;
                            $vOverdueCount = 0;
                            $vCompletedCount = 0;
                            foreach ($allLeadVisits as $vRow) {
                                if ($vRow->state === 'complete') {
                                    $vCompletedCount++;
                                } elseif ($vRow->state === 'open') {
                                    if (CarbonImmutable::parse((string) $vRow->starts_at, 'UTC')->isPast()) {
                                        $vOverdueCount++;
                                    } else {
                                        $vPendingCount++;
                                    }
                                }
                            }
                        @endphp
                        <div class="ld-schedule-stack">
                            @if(count($allLeadVisits) > 0)
                                <div class="ld-visit-tip-wrap">
                                    @if($visit && $visitPublicId)
                                        @if($canAssignVisit ?? false)
                                            <button
                                                type="button"
                                                class="ld-sched-pill {{ $visitIsOverdue ? 'is-overdue' : 'is-visit' }}"
                                                data-dialog-open="shared-visit-editor"
                                                data-drawer-url="{{ route('workspace.site-visits.drawer', [$leadRef, $visitPublicId, 'from' => 'leads']) }}"
                                                data-drawer-title="Edit & reschedule site visit · {{ $entry->name }}"
                                            >
                                                {!! $icons['pin'] !!}
                                                <span>{!! $visitReschedules > 0 ? $icons['refresh']."&nbsp;" : '' !!}Visit · {{ DisplayTime::format($visit, 'd M') }}{{ $totalVisits > 1 ? ' ('.$totalVisits.')' : '' }}</span>
                                            </button>
                                        @else
                                            <span class="ld-sched-pill {{ $visitIsOverdue ? 'is-overdue' : 'is-visit' }}">
                                                {!! $icons['pin'] !!}
                                                <span>{!! $visitReschedules > 0 ? $icons['refresh']."&nbsp;" : '' !!}Visit · {{ DisplayTime::format($visit, 'd M') }}{{ $totalVisits > 1 ? ' ('.$totalVisits.')' : '' }}</span>
                                            </span>
                                        @endif
                                    @else
                                        @if($canAssignVisit ?? false)
                                            <button
                                                type="button"
                                                class="ld-sched-pill is-visit"
                                                data-dialog-open="shared-visit-editor"
                                                data-drawer-url="{{ route('workspace.site-visits.drawer', [$leadRef, $allLeadVisits[count($allLeadVisits) - 1]->public_id, 'from' => 'leads']) }}"
                                                data-drawer-title="Site visit details · {{ $entry->name }}"
                                            >
                                                {!! $icons['pin'] !!}
                                                <span>{{ $visitStatus ?? 'Visits' }}{{ $totalVisits > 1 ? ' ('.$totalVisits.')' : '' }}</span>
                                            </button>
                                        @else
                                            <span class="ld-sched-pill is-visit">
                                                {!! $icons['pin'] !!}
                                                <span>{{ $visitStatus ?? 'Visits' }}{{ $totalVisits > 1 ? ' ('.$totalVisits.')' : '' }}</span>
                                            </span>
                                        @endif
                                    @endif

                                    <div class="ld-visit-tooltip" role="tooltip" aria-label="Site visits for {{ $entry->name }}">
                                        <div class="ld-vtip-head">
                                            <strong>Site Visits ({{ count($allLeadVisits) }})</strong>
                                            <div class="ld-vtip-stats">
                                                @if($vPendingCount > 0)<span class="ld-vtip-badge is-pending">{{ $vPendingCount }} Pending</span>@endif
                                                @if($vOverdueCount > 0)<span class="ld-vtip-badge is-overdue">{{ $vOverdueCount }} Overdue</span>@endif
                                                @if($vCompletedCount > 0)<span class="ld-vtip-badge is-complete">{{ $vCompletedCount }} Completed</span>@endif
                                            </div>
                                        </div>
                                        <div class="ld-vtip-list">
                                            @foreach($allLeadVisits as $vIdx => $vItem)
                                                @php
                                                    $vItemUtc = CarbonImmutable::parse((string) $vItem->starts_at, 'UTC');
                                                    $vItemIst = $vItemUtc->setTimezone('Asia/Kolkata');
                                                    $vStateClass = match (true) {
                                                        $vItem->state === 'complete' => 'is-complete',
                                                        $vItem->state === 'cancelled' => 'is-cancelled',
                                                        $vItemUtc->isPast() => 'is-overdue',
                                                        default => 'is-pending',
                                                    };
                                                    $vStateLabel = match (true) {
                                                        $vItem->state === 'complete' => 'Completed',
                                                        $vItem->state === 'cancelled' => 'Cancelled',
                                                        $vItemUtc->isPast() => 'Overdue',
                                                        default => 'Pending',
                                                    };
                                                @endphp
                                                <div class="ld-vtip-item">
                                                    <div class="ld-vtip-copy">
                                                        <strong>{{ $vItem->title ?: 'Site visit #'.($vIdx + 1) }}</strong>
                                                        <small>{{ $vItemIst->format('d M Y, g:i a') }} IST{{ ! empty($vItem->assignee_name) ? ' · '.$vItem->assignee_name : ' · Unassigned' }}</small>
                                                        @if(! empty($vItem->location))
                                                            <small class="ld-vtip-loc">{{ Str::limit($vItem->location, 44) }}</small>
                                                        @endif
                                                    </div>
                                                    <span class="ld-vtip-badge {{ $vStateClass }}">{{ $vStateLabel }}</span>
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>
                                </div>
                                <button
                                    type="button"
                                    class="ld-sched-empty"
                                    data-dialog-open="quick-visit-drawer"
                                    data-quick-visit-lead="{{ $entry->public_id }}"
                                    data-quick-visit-name="{{ $entry->name }}"
                                    data-quick-visit-owner="{{ $entry->assignee_public_id }}"
                                    data-quick-visit-location="{{ $leadDefaultLoc }}"
                                    data-quick-visit-lat="{{ $leadDefaultLat }}"
                                    data-quick-visit-lng="{{ $leadDefaultLng }}"
                                    title="Schedule an additional site visit"
                                >+ Visit</button>
                            @elseif($visitStatus)
                                <span class="ld-visit-tag">{{ $visitStatus }}</span>
                                <button
                                    type="button"
                                    class="ld-sched-empty"
                                    data-dialog-open="quick-visit-drawer"
                                    data-quick-visit-lead="{{ $entry->public_id }}"
                                    data-quick-visit-name="{{ $entry->name }}"
                                    data-quick-visit-owner="{{ $entry->assignee_public_id }}"
                                    data-quick-visit-location="{{ $leadDefaultLoc }}"
                                    data-quick-visit-lat="{{ $leadDefaultLat }}"
                                    data-quick-visit-lng="{{ $leadDefaultLng }}"
                                    title="Schedule a site visit"
                                >+ Visit</button>
                            @else
                                <button
                                    type="button"
                                    class="ld-sched-empty"
                                    data-dialog-open="quick-visit-drawer"
                                    data-quick-visit-lead="{{ $entry->public_id }}"
                                    data-quick-visit-name="{{ $entry->name }}"
                                    data-quick-visit-owner="{{ $entry->assignee_public_id }}"
                                    data-quick-visit-location="{{ $leadDefaultLoc }}"
                                    data-quick-visit-lat="{{ $leadDefaultLat }}"
                                    data-quick-visit-lng="{{ $leadDefaultLng }}"
                                >+ Site visit</button>
                            @endif
                        </div>
                    </td>

                    {{-- 6. Last Worked --}}
                    <td data-lead-col="worked">
                        @if($lastWorkedHuman)
                            <div class="ld-worked-cell" title="{{ DisplayTime::format($lastWorkedAt, 'd M Y, g:i a', true) }}">
                                <strong class="ld-worked-ago">{{ $lastWorkedHuman }}</strong>
                                <small class="muted">{{ DisplayTime::format($lastWorkedAt, 'd M, g:i a') }}</small>
                            </div>
                        @else
                            <span class="ld-awaiting-pill"><span class="ld-stage-dot" aria-hidden="true"></span>Awaiting touch</span>
                        @endif
                    </td>

                    {{-- 7. Last Remark --}}
                    @include('workspace.leads.remark-cell')

                    {{-- 8. Actions --}}
                    @include('workspace.leads.row-actions', ['from' => 'leads', 'returnTo' => $bulkReturnTo])
                </tr>
            @empty
                <tr><td colspan="{{ $canBulkManage ? 9 : 8 }}" data-lead-empty-colspan><div class="client-empty"><strong>No leads match these filters.</strong><p>Change your search/view or add a new enquiry.</p></div></td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <footer class="table-footer" data-lead-ajax-pagination>{{ $leads->links() }}</footer>
</div>
