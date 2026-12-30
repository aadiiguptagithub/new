@use('App\Domain\WhatsApp\WhatsAppModule')
@use('Carbon\CarbonImmutable')
@use('Illuminate\Support\Str')
@php
    $activeState = $filters['state'] ?? '';
    $stateTabs = [
        '' => 'Not started',
        'unassigned' => 'Unassigned ('.($unassignedCount ?? 0).')',
        'mine' => 'My visits ('.($myVisitsCount ?? 0).')',
        'today' => 'Today ('.$todayCount.')',
        'upcoming' => 'Upcoming ('.$upcomingCount.')',
        'overdue' => 'Overdue ('.$overdueCount.')',
        'requests' => 'Reassign requests ('.($pendingRequestsCount ?? 0).')',
        'rescheduled' => 'Rescheduled ('.($rescheduledCount ?? 0).')',
    ];
    if (! ($canAssignVisit ?? false)) {
        unset($stateTabs['unassigned']);
    }
    if ($listRoute !== 'workspace.site-visits.index') {
        $stateTabs = ['' => 'All', 'mine' => 'My visits'];
    }
    $filterOptions = $stateTabs;
    $canAssign = $canAssignVisit ?? false;
    $defaultVisitIst = CarbonImmutable::now($visitTimezone)->addDay()->setTime(11, 0)->format('Y-m-d\TH:i');
    $iconEyeHtml = view('components.icon', ['name' => 'eye'])->render();
    $iconEditHtml = view('components.icon', ['name' => 'edit'])->render();
    $iconAddHtml = view('components.icon', ['name' => 'add'])->render();
    $iconMoreHtml = view('components.icon', ['name' => 'more'])->render();
    $iconExternalHtml = view('components.icon', ['name' => 'external', 'class' => 'icon-inline'])->render();
    $iconRefreshHtml = view('components.icon', ['name' => 'refresh', 'class' => 'icon-inline'])->render();
    $iconCloseHtml = view('components.icon', ['name' => 'close', 'class' => 'icon-inline'])->render();
    $iconPinHtml = view('components.icon', ['name' => 'pin'])->render();
    $iconCheckHtml = view('components.icon', ['name' => 'check'])->render();
    $iconBanHtml = view('components.icon', ['name' => 'ban'])->render();
@endphp

@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => $listTitle, 'description' => match ($listRoute) { 'workspace.site-visits.active' => 'Started visits awaiting Final Submit.', 'workspace.site-visits.completed' => 'Completed site visits and submitted reports.', 'workspace.site-visits.reviews' => 'Submitted visits awaiting review.', default => 'New and not-started site visits, including upcoming and overdue schedules.' }])
    @slot('pageActions')
        @can('company.manage')<a class="button" href="{{ route('workspace.site-visits.settings') }}"><x-icon name="settings" />Site Visit Settings</a>@endcan
        @if($canAssignVisit)<x-button type="button" primary data-dialog-open="visit-lead-picker"><x-icon name="add" />Schedule visit</x-button>@endif
    @endslot

    <x-kpi-cards :items="$summaryCards" />

    @if(($liveVisits ?? null) !== null)
        @include('workspace.site-visits.live-board', ['liveVisits' => $liveVisits])
    @endif

    <x-card :title="$listTitle" description="Visit details, contact information, files and progress." class="client-directory client-lead-directory visit-directory">
        <x-slot:actions>
            <div class="row lead-toolbar-actions" data-page-toolbar>
                <x-button type="button" data-dialog-open="visit-filters">
                    <x-icon name="filter" />Filters
                    @if(! empty($filters['search']) || ! empty($filters['state']) || ! empty($filters['visitor']))
                        <span class="badge badge-neutral">{{ count(array_filter(\Illuminate\Support\Arr::except($filters, 'page'))) }}</span>
                    @endif
                </x-button>
            </div>
        </x-slot:actions>

        <div class="sv-filter-strip" role="navigation" aria-label="Filter visits by status">
            @foreach($stateTabs as $tabKey => $tabLabel)
                @php
                    $tabParams = array_filter(['state' => $tabKey !== '' ? $tabKey : null, 'search' => $filters['search'] ?? null, 'visitor' => $filters['visitor'] ?? null]);
                @endphp
                <a
                    class="sv-filter-pill {{ $activeState === $tabKey ? 'is-active' : '' }}"
                    href="{{ route($listRoute, $tabParams) }}"
                >{{ $tabLabel }}</a>
            @endforeach
            @if(! empty($filters['search']))
                <a class="chip" href="{{ route($listRoute, array_filter(['state' => $filters['state'] ?? null, 'visitor' => $filters['visitor'] ?? null])) }}" aria-label="Remove search filter">Search · {{ $filters['search'] }} {!! $iconCloseHtml !!}</a>
            @endif
            @if(! empty($filters['visitor']))
                <a class="chip" href="{{ route($listRoute, array_filter(['state' => $filters['state'] ?? null, 'search' => $filters['search'] ?? null])) }}" aria-label="Remove visitor filter">Visitor · {{ $visitorName ?? 'Unknown' }} {!! $iconCloseHtml !!}</a>
            @endif
            @if(! empty($filters['status']))
                <a class="chip" href="{{ route($listRoute) }}" aria-label="Remove status filter">Status · {{ collect($customVisitStatuses ?? [])->firstWhere('public_id', $filters['status'])->name ?? 'Custom status' }} {!! $iconCloseHtml !!}</a>
            @endif
        </div>

        <div class="table-scroll" role="region" aria-label="Visit directory" tabindex="0" data-drag-scroll>
            <table class="client-table ld-pro-table sv-pro-table">
                <thead>
                    <tr>
                        <th scope="col" data-lead-col="lead">Lead &amp; contact</th>
                        <th scope="col">Visit schedule (IST)</th>
                        <th scope="col">Visitor</th>
                        <th scope="col">Purpose</th>
                        <th scope="col">Site address</th>
                        <th scope="col">Status</th>
                        <th scope="col">Notes &amp; files</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($visits as $task)
                        @php
                            $visitDate = CarbonImmutable::parse($task->starts_at, 'UTC')->setTimezone($visitTimezone);
                            $overdueCutoff = $now->subMinutes(\App\Domain\Crm\SiteVisitWorkflow::OVERDUE_GRACE_MINUTES);
                            $visitTone = match (true) {
                                $task->state !== 'open' => $task->state,
                                ! empty($task->visit_started_at) => 'in progress',
                                $visitDate->lt($overdueCutoff) => 'overdue',
                                $visitDate->lt($tomorrow) => 'today',
                                default => 'upcoming',
                            };
                            $pillTone = match ($visitTone) {
                                'complete', 'today' => 'green',
                                'overdue', 'cancelled' => 'red',
                                default => 'amber',
                            };
                            $leadRef = $task->lead_reference ?? $task->lead_public_id;
                            $leadUrl = route('workspace.site-visits.client', $leadRef);
                            $visitModalUrl = route('workspace.site-visits.show', [$leadRef, $task->public_id]);
                            $totalLeadVisits = (int) (($leadVisitTotals ?? collect())->get($task->lead_id ?? 0) ?? 1);
                            $rescheduleCount = (int) ($task->reschedule_count ?? 0);
                            $prevIst = ! empty($task->previous_starts_at)
                                ? CarbonImmutable::parse((string) $task->previous_starts_at, 'UTC')->setTimezone($visitTimezone)
                                : null;
                            $taskFiles = ($visitAttachments ?? collect())->get($task->id, collect());
                            $hasInlineVisitEditor = (($openVisit ?? null) === $task->public_id) || (old('visit_editor') === 'visit-'.$task->public_id && $errors->any());
                            $drawerUrl = route('workspace.site-visits.drawer', [$leadRef, $task->public_id, 'from' => 'visits']);
                            $drawerTitle = ($task->state === 'open' ? 'Edit & reschedule site visit · ' : 'Site visit details · ').$task->lead_name;
                        @endphp
                        <tr class="ld-row">
                            <th scope="row" class="ld-lead-cell">
                                <div class="client-person ld-person-wrap">
                                    <div class="ld-person-body">
                                        <div class="ld-identity-line">
                                            <a class="ld-name-link" href="{{ $visitModalUrl }}" data-sv-modal-open><strong>{{ $task->lead_name }}</strong></a>
                                            <span
                                                class="ld-count-chip {{ $totalLeadVisits > 1 ? 'is-repeat' : '' }}"
                                                title="{{ $totalLeadVisits }} total site {{ Str::plural('visit', $totalLeadVisits) }} for this lead"
                                            >{{ $totalLeadVisits }} {{ Str::plural('visit', $totalLeadVisits) }}</span>
                                        </div>

                                        <div class="ld-contact-line">
                                            @if($task->lead_phone)
                                                <x-icon name="phone" class="ld-line-icon" /><span class="ld-phone-text">{{ $task->lead_phone }}</span>
                                            @endif
                                            @if($task->lead_phone && ! empty($task->lead_email))
                                                <span class="ld-dot-sep" aria-hidden="true">·</span>
                                            @endif
                                            @if(! empty($task->lead_email))
                                                <span class="ld-email-text" title="{{ $task->lead_email }}">{{ $task->lead_email }}</span>
                                            @endif
                                            @if(! $task->lead_phone && empty($task->lead_email))
                                                <span class="muted">Ref {{ substr($task->lead_public_id, -6) }}</span>
                                            @endif
                                        </div>
                                    </div>

                                    <x-lead-quick-actions class="ld-hover-actions" :name="$task->lead_name" :phone="$task->lead_phone" :whatsapp="WhatsAppModule::ofLead($task->lead_phone, $task->lead_whatsapp)"
                                        :lead="$leadAccess->opens($task->lead_assignee_id) ? $leadRef : null" from="visits"
                                        :log="in_array((int) $task->lead_id, $callLeads, true) ? route('workspace.team-calls.show', [$leadRef, 'from' => 'visits']) : null"
                                        :chat="in_array((int) $task->lead_id, $chatLeads, true) ? route('workspace.whatsapp.chats', ['lead' => $leadRef]) : null" />
                                </div>
                            </th>

                            {{-- 2. Visit Schedule (IST) + Rescheduled Badge --}}
                            <td>
                                <div class="sv-date-cell">
                                    <span class="sv-date-tile" aria-hidden="true">
                                        <span>{{ strtoupper($visitDate->format('M')) }}</span>
                                        <strong>{{ $visitDate->format('d') }}</strong>
                                    </span>
                                    <div class="ld-worked-cell">
                                        <strong class="ld-worked-ago">{{ $visitDate->format('D, d M Y') }}</strong>
                                        <small><time datetime="{{ $visitDate->toIso8601String() }}">{{ $visitDate->format('g:i a') }} IST</time></small>
                                        @if(! empty($task->visit_started_at))
                                            <small>Started {{ CarbonImmutable::parse($task->visit_started_at, 'UTC')->setTimezone($visitTimezone)->format('d M, g:i:s a') }}</small>
                                        @endif
                                        @if(! empty($task->visit_submitted_at))
                                            <small>Submitted {{ CarbonImmutable::parse($task->visit_submitted_at, 'UTC')->setTimezone($visitTimezone)->format('d M, g:i:s a') }}</small>
                                            <small>Total {{ intdiv($task->visit_duration_seconds, 3600) }}h {{ intdiv($task->visit_duration_seconds % 3600, 60) }}m {{ $task->visit_duration_seconds % 60 }}s</small>
                                        @elseif(! empty($task->visit_started_at) && $task->state === 'open')
                                            <small>In progress</small>
                                        @endif
                                        @if($rescheduleCount > 0)
                                            <span
                                                class="sv-resched-badge"
                                                title="{{ $prevIst ? 'Previously '.$prevIst->format('d M Y, g:i a').' IST' : 'Rescheduled' }}{{ ! empty($task->reschedule_reason) ? ' · '.$task->reschedule_reason : '' }}"
                                            >{!! $iconRefreshHtml !!} Rescheduled {{ $rescheduleCount }}×</span>
                                        @endif
                                    </div>
                                </div>
                            </td>

                            {{-- 3. Visitor & Behalf / Request Status --}}
                            <td>
                                <div class="sv-visitor-stack">
                                    @if(! empty($task->assignee))
                                        <span class="sv-visitor-pill">{{ $task->assignee }}</span>
                                    @else
                                        <span class="sv-visitor-pill sv-visitor-pill-unassigned">Unassigned</span>
                                    @endif
                                    @php $leadOwnerLabel = $task->lead_owner_name ?? $task->on_behalf_name ?? null; @endphp
                                    @if(! empty($leadOwnerLabel))
                                        <span class="sv-behalf-badge" title="Lead owner (Sales) — contact {{ $leadOwnerLabel }} if any CRM details need correction">Lead owner: {{ $leadOwnerLabel }}</span>
                                    @endif
                                    @if(($task->reassign_request_state ?? null) === 'pending')
                                        <span class="sv-req-badge" title="{{ $task->reassign_request_reason }}">Reassign requested{{ ! empty($task->reassign_requested_to_name) ? ' → '.$task->reassign_requested_to_name : '' }}</span>
                                    @endif
                                </div>
                            </td>

                            {{-- 4. Purpose --}}
                            <td>
                                @if(! empty($task->title))
                                    <strong class="sv-visit-purpose">{{ $task->title }}</strong>
                                @else
                                    <span class="muted">—</span>
                                @endif
                            </td>

                            {{-- 5. Site address --}}
                            <td>
                                <div class="sv-location-cell">
                                    <span class="sv-location-line">
                                        {!! $iconPinHtml !!}
                                        <span>{{ $task->location ?? '—' }}</span>
                                    </span>
                                </div>
                            </td>

                            {{-- 5. Status --}}
                            <td>
                                @if($task->state === 'open' && empty($task->visit_started_at) && empty($task->visit_submitted_at))
                                    <span class="badge">New</span>
                                @endif
                                <span class="ld-stage-select-wrap ld-tone-{{ $pillTone }}">
                                    <span class="ld-stage-dot" aria-hidden="true"></span>
                                    <span>{{ ! empty($task->visit_status_name) ? $task->visit_status_name : match ($visitTone) { 'complete' => 'Completed', 'cancelled' => 'Cancelled', default => ucfirst($visitTone) } }}</span>
                                </span>
                                @if(! empty($task->visit_review_state))
                                    <small>{{ match ($task->visit_review_state) { 'approved' => 'Approved', 'needs_follow_up' => 'Needs follow-up', default => 'Pending review' } }}</small>
                                @endif
                                @if(($rowReachCheck = \App\Domain\Crm\SiteVisitWorkflow::reachCheck($task)) !== null && $rowReachCheck['far'])
                                    <small class="sv-reach-far-text" data-visit-far title="Visitor's reason: {{ $rowReachCheck['reason'] ?: 'not given' }}">Reached {{ $rowReachCheck['label'] }} from site</small>
                                @endif
                            </td>

                            {{-- 6. Notes & Files --}}
                            <td class="ld-remark-cell">
                                @if(! empty($task->notes))
                                    <p class="ld-remark-snippet" title="{{ $task->notes }}">{{ Str::limit($task->notes, 70) }}</p>
                                @elseif(! empty($task->reschedule_reason))
                                    <p class="ld-remark-snippet muted" title="{{ $task->reschedule_reason }}">{!! $iconRefreshHtml !!} {{ Str::limit($task->reschedule_reason, 60) }}</p>
                                @else
                                    <span class="muted">—</span>
                                @endif
                                @if($taskFiles->isNotEmpty())
                                    <span class="ld-alt-pill" title="{{ $taskFiles->pluck('original_name')->implode(' · ') }}">{{ $taskFiles->count() }} {{ Str::plural('file', $taskFiles->count()) }}</span>
                                @endif
                            </td>

                            {{-- 7. Actions --}}
                            <td>
                                <div class="ld-actions-cell">
                                    <x-site-visit-controls :task="$task" :can-work="app(\App\Domain\Crm\SiteVisitWorkflow::class)->canHandleVisit(request()->attributes->get('membership'), $task)" compact id-prefix="table-" :modal-url="$visitModalUrl" />
                                    <a class="button ld-view-btn" href="{{ $visitModalUrl }}" data-sv-modal-open>View</a>
                                    @if($canAssignVisit && $task->state === 'open' && empty($task->visit_started_at))
                                        <button type="button" class="button {{ empty($task->assignee) ? 'button-primary' : 'ld-view-btn' }}" data-dialog-open="shared-visit-editor" data-drawer-url="{{ $drawerUrl }}" data-drawer-title="{{ empty($task->assignee) ? 'Assign Site Visitor' : 'Schedule / Assign site visit' }}">{{ empty($task->assignee) ? 'Assign visitor' : 'Schedule / Assign' }}</button>
                                    @endif

                                    @if($canAssignVisit)
                                    <button
                                        type="button"
                                        class="button ld-view-btn sv-add-visit-btn"
                                        data-dialog-open="visit-lead-picker"
                                        data-schedule-visit-lead="{{ $task->lead_public_id }}"
                                        data-schedule-visit-location="{{ $task->location ?? '' }}"
                                        data-schedule-visit-lat="{{ $task->location_lat ?? '' }}"
                                        data-schedule-visit-lng="{{ $task->location_lng ?? '' }}"
                                        title="Schedule another site visit for {{ $task->lead_name }}"
                                    >{!! $iconAddHtml !!}<span>Visit</span></button>
                                    @endif

                                    <details class="ld-more-menu">
                                        <summary class="button button-icon ld-more-trigger" title="More actions" aria-label="More actions for {{ $task->lead_name }}">{!! $iconMoreHtml !!}</summary>
                                        <div class="ld-more-popover">
                                            {{-- Only whoever assigns visits may cancel one: the server refuses everybody else. --}}
                                            @if($canAssignVisit && $task->state === 'open')
                                                @if(empty($task->visit_started_at))
                                                <form method="post" action="{{ route('workspace.site-visits.update', [$task->lead_public_id, $task->public_id]) }}" data-submit-once data-confirm="Cancel this site visit for {{ $task->lead_name }}? A cancelled visit cannot be reopened.">
                                                    @csrf @method('PATCH')
                                                    <input type="hidden" name="starts_at" value="{{ $visitDate->format('Y-m-d\TH:i') }}">
                                                    <input type="hidden" name="location" value="{{ $task->location }}">
                                                    <input type="hidden" name="notes" value="{{ $task->notes }}">
                                                    <input type="hidden" name="state" value="cancelled">
                                                    <button type="submit" class="ld-more-item">{!! $iconBanHtml !!}Cancel visit</button>
                                                </form>
                                                @endif
                                            @endif
                                            <a class="ld-more-item" href="{{ $visitModalUrl }}" data-sv-modal-open>{!! $iconEyeHtml !!}View workspace</a>
                                        </div>
                                    </details>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8">
                                <x-empty-state title="No visits match these filters">Schedule a first or follow-up site visit using Schedule visit above.</x-empty-state>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <footer class="table-footer"><span>Appointments linked to leads · Multiple visits &amp; rescheduling enabled</span>{{ $visits->links() }}</footer>
    </x-card>

    <x-filter-drawer id="visit-filters" title="Filter Site visits" :action="route($listRoute)" :filters="$filters" :hidden-inputs="array_filter(['visitor' => $filters['visitor'] ?? null])"
        :groups="[['label' => 'Visit status', 'name' => 'state', 'options' => $filterOptions]]">
        <x-input id="visit-search" name="search" label="Search site visits" type="search" :value="$filters['search'] ?? ''" placeholder="Lead, phone, location or label…" maxlength="80" />
    </x-filter-drawer>

    @if($canAssignVisit)
    {{-- A refused booking comes back with this drawer open, the reason on top and what was typed still in place. --}}
    @php $pickerRefused = $errors->any() && old('visit_editor') === null && is_string(old('lead')); @endphp
    <x-drawer id="visit-lead-picker" title="Schedule site visit" description="Schedule a first or additional follow-up site visit for any lead." :initial-open="! empty($filters['lead']) || $pickerRefused" class="lead-form-drawer visit-editor">
        @if($visitLeads->isNotEmpty())
            <form id="visit-lead-form" method="post" action="{{ route('workspace.site-visits.store') }}" class="stack" data-submit-once data-visit-schedule-form>
                @csrf
                @if($pickerRefused)<p class="field-error" role="alert" data-visit-picker-error>{{ $errors->first() }}</p>@endif
                <input type="hidden" name="request_key" value="{{ (string) Str::uuid() }}">
                <input type="hidden" name="return_to" value="visits">

                <div class="field">
                    <label for="visit-lead">Select lead <span aria-hidden="true">*</span></label>
                    <select id="visit-lead" name="lead" data-visit-lead-select required>
                        @foreach($visitLeads as $leadOption)
                            @php
                                $optIntake = json_decode((string) ($leadOption->intake ?? '{}'), true) ?: [];
                                $optLoc = trim((string) ($optIntake['property_address'] ?? $optIntake['city'] ?? ''));
                            @endphp
                            <option
                                value="{{ $leadOption->public_id }}"
                                data-default-location="{{ $optLoc }}"
                                data-default-lat="{{ $optIntake['property_lat'] ?? '' }}"
                                data-default-lng="{{ $optIntake['property_lng'] ?? '' }}"
                                data-owner-public-id="{{ $leadOption->owner_public_id ?? '' }}"
                                @selected(($pickerRefused ? old('lead') : ($filters['lead'] ?? null)) === $leadOption->public_id)
                            >
                                {{ $leadOption->name }}{{ $leadOption->phone ? ' · '.$leadOption->phone : '' }}{{ ! empty($leadOption->owner_name) ? ' (Owner: '.$leadOption->owner_name.')' : '' }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="field">
                    <label for="new-visit-time">Visit date &amp; time (IST) <span aria-hidden="true">*</span></label>
                    <div class="sv-preset-row" aria-label="Quick date presets">
                        <button type="button" class="sv-preset-chip" data-visit-preset="tomorrow">Tomorrow 11 AM</button>
                        <button type="button" class="sv-preset-chip" data-visit-preset="plus2">+2 Days</button>
                        <button type="button" class="sv-preset-chip" data-visit-preset="saturday">This Saturday</button>
                        <button type="button" class="sv-preset-chip" data-visit-preset="nextweek">Next Week</button>
                    </div>
                    <input id="new-visit-time" name="starts_at" type="datetime-local" value="{{ $pickerRefused ? old('starts_at', $defaultVisitIst) : $defaultVisitIst }}" data-visit-datetime data-dtp-earliest="today" required>
                </div>

                <div class="form-grid">
                    <div class="field">
                        <label for="new-visit-title">Visit label / purpose</label>
                        <input id="new-visit-title" name="title" maxlength="150" value="{{ $pickerRefused ? old('title') : '' }}" placeholder="Auto-numbered (e.g. Site visit #2 · Measurement)">
                    </div>
                    @if($canAssign)
                        @if(($assignees ?? collect())->isNotEmpty())
                            <x-lead-select id="new-visit-assignee" name="assignee" label="Assign Site Visitor (optional)">
                                <option value="">Leave Unassigned (assign later)</option>
                                @foreach($assignees as $member)
                                    <option value="{{ $member->public_id }}" @selected($pickerRefused && old('assignee') === $member->public_id)>{{ $member->name }}</option>
                                @endforeach
                            </x-lead-select>
                        @else
                            <div class="field">
                                <label>Assign Site Visitor</label>
                                <input type="text" value="No Site Visitor members yet — add one in Team & Roles" disabled>
                            </div>
                        @endif
                    @endif
                </div>

                @if(! $canAssign && ($assignees ?? collect())->isNotEmpty())
                    <details class="v61-prev-calls">
                        <summary class="v61-prev-calls-summary">
                            <span>Unavailable on visit day? Request Admin to assign someone else</span>
                        </summary>
                        <div class="stack v61-prev-calls-list">
                            <x-lead-select id="new-visit-req-assignee" name="requested_assignee" label="Suggested substitute (optional)">
                                <option value="">Any available team member</option>
                                @foreach($assignees as $member)
                                    <option value="{{ $member->public_id }}">{{ $member->name }}</option>
                                @endforeach
                            </x-lead-select>
                            <div class="field">
                                <label for="new-visit-req-reason">Reason for Admin</label>
                                <input id="new-visit-req-reason" name="reassign_reason" maxlength="255" placeholder="e.g. Out on another site visit — please assign substitute on my behalf">
                            </div>
                        </div>
                    </details>
                @endif

                <div class="field">
                    <label for="new-visit-location">Site address</label>
                    <input id="new-visit-location" name="location" type="text" maxlength="255" value="{{ $pickerRefused ? old('location') : '' }}" placeholder="Enter site address, apartment, or locality…" data-visit-location>
                    @include('workspace.leads.site-pin-hint')
                </div>

                <div class="field">
                    <label for="new-visit-notes">Visit brief / notes</label>
                    <textarea id="new-visit-notes" name="notes" rows="3" maxlength="4000" placeholder="e.g. Laser measurement, electrical layout check or material sample review…">{{ $pickerRefused ? old('notes') : '' }}</textarea>
                </div>
            </form>
        @else
            <p class="muted">Add or reopen a lead before scheduling a site visit.</p>
        @endif
        <x-slot:footer>
            <x-button type="button" data-dialog-close>Cancel</x-button>
            @if($visitLeads->isNotEmpty())<x-button form="visit-lead-form" primary>Schedule site visit</x-button>@endif
        </x-slot:footer>
    </x-drawer>
    @endif

    @if($canAssignVisit)
    <x-drawer id="shared-visit-editor" title="Schedule / Assign site visit" description="Update the appointment time and assigned visitor." class="lead-form-drawer visit-editor">
        <div class="stack" data-drawer-fragment>
            <p class="muted" role="status">Loading site visit…</p>
        </div>
    </x-drawer>
    {{-- A refused reschedule comes back with the visit's own drawer open and the reason next to the field. --}}
    @foreach($visits as $task)
        @if(old('visit_editor') === 'visit-'.$task->public_id && $errors->any())
            @include('workspace.leads.visit-editor', ['task' => $task])
        @endif
    @endforeach
    @endif

    @include('workspace.leads.call-drawer')

    <dialog id="sv-workspace-modal" class="sv-sm-dialog" aria-label="Site Visit Workspace" closedby="any">
        <div class="sv-sm-dialog-mount" data-sv-modal-mount></div>
    </dialog>

@endcomponent
