@use('App\Domain\Crm\LeadJourney')
@use('App\Domain\Crm\LeadSource')
@use('App\Domain\Identity\Permission')
@use('App\Support\DisplayTime')
@use('Carbon\CarbonImmutable')
@use('Illuminate\Support\Str')
@php
    $labels = ['campaign_id' => 'Campaign', 'ad_set_id' => 'Ad set', 'ad_group_id' => 'Ad group', 'ad_id' => 'Ad', 'form_id' => 'Form'];
    $sourceLabels = collect($sources)->mapWithKeys(fn ($source) => [$source->value => $source->label()])->all();
    $assigneeOptions = ['' => 'Any co-worker', 'unassigned' => 'Unassigned'];
    foreach ($intakeAssignees as $member) {
        $assigneeOptions[$member->public_id] = $member->name.(($currentMemberPublicId ?? null) === $member->public_id ? ' (Me)' : '');
    }
    $groups = [
        ['name' => 'source', 'label' => 'Lead source / platform', 'options' => ['' => 'Any source'] + $sourceLabels],
        ['name' => 'status', 'label' => 'Status', 'options' => ['' => 'Any status'] + $statuses->pluck('name', 'public_id')->all()],
        ['name' => 'assignee', 'label' => 'Co-worker', 'options' => $assigneeOptions],
        ['name' => 'traffic', 'label' => 'Traffic type', 'options' => ['' => 'All traffic', 'paid' => 'Paid', 'organic' => 'Organic', 'unknown' => 'Unknown']],
    ];
    if (! $canViewAllLeads) {
        $groups = array_filter($groups, fn ($group) => $group['name'] !== 'assignee');
    }
    $advancedCount = count(array_filter(\Illuminate\Support\Arr::except($filters, ['view', 'page', 'search']), fn ($value) => filled($value)));
    foreach ($labels as $key => $label) {
        $values = $options[$key] ?? [];
        $groups[] = ['name' => $key, 'label' => $label, 'options' => $values === [] ? [] : ['' => 'Any '.$label] + array_combine($values, $values), 'remote' => true];
    }
    $statusStageByPublicId = $statuses->pluck('stage', 'public_id')->all();
    $activeView = (string) ($filters['view'] ?? 'all');
    $savedViews = [
        'all' => ['label' => 'All Leads', 'count' => (int) $totals->total],
        'active' => ['label' => 'All Active', 'count' => (int) ($totals->active_count ?? $totals->total)],
        'my' => ['label' => 'My Leads', 'count' => (int) ($totals->my_count ?? 0)],
        'unassigned' => ['label' => 'Unassigned Pool', 'count' => (int) ($totals->unassigned_count ?? 0)],
        'visit_scheduled' => ['label' => 'Site Visit Scheduled', 'count' => (int) ($totals->visit_scheduled_count ?? 0)],
        'overdue' => ['label' => 'Follow-up Overdue', 'count' => (int) ($totals->overdue_count ?? 0)],
        'proposal_sent' => ['label' => 'Proposal Sent', 'count' => (int) ($totals->proposal_sent_count ?? 0)],
        'closed' => ['label' => 'Closed / Lost', 'count' => (int) ($totals->closed_count ?? 0)],
        'archived' => ['label' => 'Archived', 'count' => (int) ($totals->archived_count ?? 0)],
    ];
    $activeViewMeta = $savedViews[$activeView] ?? $savedViews['all'];
    $movableLeadColumns = [
        ['key' => 'owner', 'label' => 'Owner', 'group' => 'TEAM'],
        ['key' => 'stage', 'label' => 'Stage / status', 'group' => 'PIPELINE'],
        ['key' => 'followup', 'label' => 'Follow-up', 'group' => 'SCHEDULE'],
        ['key' => 'visit', 'label' => 'Site visit', 'group' => 'SCHEDULE'],
        ['key' => 'worked', 'label' => 'Last worked', 'group' => 'ACTIVITY'],
        ['key' => 'remark', 'label' => 'Last remark', 'group' => 'ACTIVITY'],
    ];
@endphp

@php
    $isArchiveScreen = request()->routeIs('workspace.archive.*') || $activeView === 'archived';
@endphp
@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => $isArchiveScreen ? 'Archive' : 'Leads',
    'breadcrumbTitle' => $isArchiveScreen ? 'Archive' : 'Leads',
    'description' => $isArchiveScreen
        ? 'Archived leads are hidden from your active pipeline. Restore any lead back to active whenever needed.'
        : 'Capture enquiries, assign owners, log call attempts, and schedule follow-ups & site visits.',
])
    @slot('pageActions')
        @can(Permission::ManageCompany->value)<x-button type="button" data-dialog-open="lead-status-settings"><x-icon name="layers" />Manage statuses</x-button>@endcan
        <x-button type="button" primary data-dialog-open="new-lead"><x-icon name="add" />Add New Lead</x-button>
    @endslot
    @can(Permission::EditLeads->value)
        <button type="button" class="mobile-fab mobile-only-item" data-dialog-open="new-lead" aria-label="Add new lead"><x-icon name="add" /></button>
    @endcan
    <x-kpi-cards :items="[
        ['label' => 'All leads', 'value' => number_format((int) $totals->total), 'note' => 'Total captured enquiries', 'icon' => 'group'],
        ['label' => 'New leads', 'value' => number_format((int) $totals->new_count), 'note' => 'Awaiting first touch', 'icon' => 'user'],
        ['label' => 'Follow-up overdue', 'value' => number_format((int) $totals->overdue_count), 'note' => 'Planned time has passed', 'icon' => 'clock', 'href' => $isArchiveScreen ? null : route('workspace.leads.index', ['view' => 'overdue'])],
        ['label' => 'Ready to convert', 'value' => number_format($readyToConvert), 'note' => 'Approved final quotations', 'icon' => 'check'],
    ]" />
    <x-drawer id="lead-colour-guide" title="Lead colour guide" description="Read the four dots from left to right. Hover over a dot for the recorded result.">
        <div class="journey-guide">
            @foreach(\App\Domain\Crm\LeadJourney::INDICATORS as $stage => $items)
                <section>
                    <h3>{{ $stage }} · {{ \App\Domain\Crm\LeadJourney::STAGES[$stage] }}</h3>
                    <div>
                        @foreach($items as [$tone, $label])
                            <span><i class="lead-progress-dot journey-{{ $tone }}" aria-hidden="true"></i>{{ $label }}</span>
                        @endforeach
                    </div>
                </section>
            @endforeach
            <section>
                <h3>Lead source</h3>
                <div>
                    @foreach(\App\Domain\Crm\LeadSource::cases() as $sourceOption)
                        <span class="ld-source-badge ld-src-{{ str_replace('_', '-', $sourceOption->value) }}">{{ $sourceOption->label() }}</span>
                    @endforeach
                </div>
            </section>
        </div>
    </x-drawer>
    <x-card title="Lead directory" :description="Gate::allows('leads.export') ? 'Filter by saved views, search contacts, update stages, or export your current view to CSV.' : 'Filter by saved views, search contacts and update stages.'" class="client-directory client-lead-directory">
        @php
            $isArchiveRoute = ($activeView ?? '') === 'archived' && request()->routeIs('workspace.archive.*');
        @endphp
        <x-slot:actions>
            <x-button type="button" data-dialog-open="lead-colour-guide"><x-icon name="info" />Colour guide</x-button>
        </x-slot:actions>
        <div
            class="ltb-bar"
            role="toolbar"
            aria-label="Lead directory controls"
            data-lead-ajax-toolbar
            data-base-url="{{ $isArchiveRoute ? route('workspace.archive.index') : route('workspace.leads.index') }}"
            @can('leads.export') data-export-url="{{ route('workspace.leads.export') }}" @endcan
        >
            <div class="ltb-left">
                <form method="get" action="{{ $isArchiveRoute ? route('workspace.archive.index') : route('workspace.leads.index') }}" class="ltb-search" role="search" data-lead-ajax-search-form data-no-soft-nav>
                    <input type="hidden" name="view" value="{{ $activeView !== 'all' ? $activeView : '' }}" data-lead-view-input @disabled($activeView === 'all')>
                    <x-icon name="search" />
                    <input
                        type="search"
                        name="search"
                        value="{{ $filters['search'] ?? '' }}"
                        placeholder="Search leads... ( / )"
                        aria-label="Search leads"
                        autocomplete="off"
                        data-lead-quick-search
                    >
                    <a
                        class="ltb-search-clear"
                        href="{{ $isArchiveRoute ? route('workspace.archive.index', \Illuminate\Support\Arr::except($filters, ['search', 'page', 'view'])) : route('workspace.leads.index', \Illuminate\Support\Arr::except($filters, ['search', 'page'])) }}"
                        title="Clear search"
                        aria-label="Clear search"
                        data-lead-search-clear
                        data-no-soft-nav
                        @if(empty($filters['search'])) hidden @endif
                    ><x-icon name="close" class="icon-inline" /></a>
                </form>

                {{-- Saved Views Dropdown --}}
                <details class="ltb-dropdown" data-ltb-menu>
                    <summary class="ltb-pill-btn ltb-view-trigger {{ ! in_array($activeView, ['all', 'archived'], true) ? 'is-active' : '' }}" data-lead-view-trigger>
                        <x-icon name="bookmark" />
                        <span data-lead-view-label>{{ $activeViewMeta['label'] }}</span>
                        <span class="ltb-count-badge" data-lead-view-count>{{ $activeViewMeta['count'] }}</span>
                        <x-icon name="chevron" />
                    </summary>
                    <div class="ltb-popover ltb-views-popover" role="menu" aria-label="Saved Views">
                        <div class="ltb-pop-head">Saved Views</div>
                        @foreach($savedViews as $viewKey => $viewItem)
                            @php
                                $isCurrentView = $activeView === $viewKey;
                                $viewParams = \Illuminate\Support\Arr::except($filters, ['page', 'view']);
                                if ($viewKey !== 'all') {
                                    $viewParams['view'] = $viewKey;
                                }
                            @endphp
                            <a
                                class="ltb-menu-item {{ $isCurrentView ? 'is-selected' : '' }}"
                                href="{{ route('workspace.leads.index', $viewParams) }}"
                                role="menuitemradio"
                                aria-checked="{{ $isCurrentView ? 'true' : 'false' }}"
                                data-lead-view-item="{{ $viewKey }}"
                                data-lead-view-item-label="{{ $viewItem['label'] }}"
                                data-no-soft-nav
                            >
                                <span class="ltb-menu-label">{{ $viewItem['label'] }}</span>
                                <span class="ltb-menu-meta">
                                    <span class="ltb-item-count" data-lead-view-item-count="{{ $viewKey }}">{{ $viewItem['count'] }}</span>
                                    <span class="ltb-check-mark" aria-hidden="true" data-lead-view-check @if(! $isCurrentView) hidden @endif><x-icon name="check" /></span>
                                </span>
                            </a>
                        @endforeach
                    </div>
                </details>
            </div>

            <div class="ltb-right">
                <button type="button" class="ltb-pill-btn" data-dialog-open="lead-filters" aria-haspopup="dialog">
                    <x-icon name="filter" /> Advanced filters
                    <span class="ltb-item-count" data-advanced-count @if(!$advancedCount) hidden @endif>{{ $advancedCount }}</span>
                </button>
                {{-- Export Dropdown --}}
                @if($canExportLeads ?? false)
                <details class="ltb-dropdown" data-ltb-menu>
                    <summary class="ltb-pill-btn">
                        <x-icon name="download" />
                        <span>Export</span>
                        <x-icon name="chevron" />
                    </summary>
                    <div class="ltb-popover ltb-export-popover" role="menu" aria-label="Export leads">
                        <div class="ltb-pop-head">Export Leads (CSV)</div>
                        <a class="ltb-menu-item" href="{{ route('workspace.leads.export', \Illuminate\Support\Arr::except($filters, 'page')) }}" data-lead-export-current data-no-soft-nav>
                            <span class="ltb-menu-label"><x-icon name="download" />Export current view</span>
                            <span class="ltb-item-count" data-lead-export-current-count>{{ $leads->total() }}</span>
                        </a>
                        <a class="ltb-menu-item" href="{{ route('workspace.leads.export', ['view' => 'active']) }}" data-no-soft-nav>
                            <span class="ltb-menu-label"><x-icon name="file" />Export all active</span>
                            <span class="ltb-item-count" data-lead-export-active-count>{{ (int) ($totals->active_count ?? $totals->total) }}</span>
                        </a>
                        <a class="ltb-menu-item" href="{{ route('workspace.leads.export') }}" data-no-soft-nav>
                            <span class="ltb-menu-label"><x-icon name="layers" />Export all leads</span>
                            <span class="ltb-item-count" data-lead-export-all-count>{{ (int) $totals->total }}</span>
                        </a>
                    </div>
                </details>
                @endif

                {{-- Toggle & Reorder Columns Dropdown --}}
                <details class="ltb-dropdown ltb-cols-dropdown" data-ltb-menu data-lead-cols-menu>
                    <summary class="ltb-pill-btn">
                        <x-icon name="columns" />
                        <span>Columns</span>
                        <span class="ltb-count-badge" data-lead-cols-badge>8/8</span>
                    </summary>
                    <div class="ltb-popover ltb-cols-popover" aria-label="Toggle and reorder columns">
                        <div class="ltb-cols-head">
                            <strong>Toggle &amp; Reorder Columns</strong>
                            <span class="ltb-count-badge" data-lead-cols-badge>8/8</span>
                        </div>
                        <div class="ltb-cols-search">
                            <x-icon name="search" />
                            <input
                                type="search"
                                placeholder="Filter columns..."
                                aria-label="Filter columns"
                                autocomplete="off"
                                data-lead-cols-filter
                            >
                        </div>
                        <div class="ltb-cols-hint">
                            <x-icon name="grip" />
                            <span>Drag rows to reorder columns</span>
                        </div>
                        <div class="ltb-cols-body">
                            <div class="ltb-col-group">LEAD DETAILS</div>
                            <div class="ltb-col-row is-fixed" data-col-filter-text="lead & contact lead details">
                                <label class="ltb-col-label">
                                    <input type="checkbox" checked disabled>
                                    <span>Lead &amp; contact</span>
                                </label>
                                <span class="ltb-fixed-tag">FIXED</span>
                            </div>

                            <div class="ltb-col-group">TABLE COLUMNS</div>
                            <div class="ltb-cols-sortable" data-lead-cols-sortable>
                                @foreach($movableLeadColumns as $colDef)
                                    <div
                                        class="ltb-col-row"
                                        draggable="true"
                                        data-lead-col-item="{{ $colDef['key'] }}"
                                        data-col-filter-text="{{ strtolower($colDef['label'].' '.$colDef['group']) }}"
                                    >
                                        <span class="ltb-col-grip" aria-hidden="true"><x-icon name="grip" /></span>
                                        <label class="ltb-col-label">
                                            <input type="checkbox" value="{{ $colDef['key'] }}" checked data-lead-col-toggle="{{ $colDef['key'] }}">
                                            <span>{{ $colDef['label'] }}</span>
                                        </label>
                                        <span class="ltb-col-section-tag">{{ $colDef['group'] }}</span>
                                    </div>
                                @endforeach
                            </div>

                            <div class="ltb-col-group">ROW ACTIONS</div>
                            <div class="ltb-col-row is-fixed" data-col-filter-text="actions view row actions">
                                <label class="ltb-col-label">
                                    <input type="checkbox" checked disabled>
                                    <span>Actions</span>
                                </label>
                                <span class="ltb-fixed-tag">FIXED</span>
                            </div>
                        </div>
                        <div class="ltb-cols-foot">
                            <button type="button" class="ltb-foot-btn" data-lead-cols-reset>
                                <x-icon name="refresh" /><span>Reset</span>
                            </button>
                            <div class="ltb-foot-right">
                                <button type="button" class="ltb-foot-btn" data-lead-cols-all>
                                    <x-icon name="check" /><span>All</span>
                                </button>
                                <button type="button" class="ltb-foot-btn" data-lead-cols-clear>
                                    <x-icon name="close" /><span>Clear</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </details>

                <a
                    class="ltb-icon-btn"
                    href="{{ request()->routeIs('workspace.archive.index') ? route('workspace.archive.index', \Illuminate\Support\Arr::except($filters, ['view'])) : route('workspace.leads.index', $filters) }}"
                    title="Refresh leads"
                    aria-label="Refresh leads"
                    data-lead-ajax-refresh
                    data-no-soft-nav
                ><x-icon name="refresh" /></a>
            </div>
        </div>

        @include('workspace.leads.directory-results')
    </x-card>

    @can(Permission::ManageCompany->value)
        <x-drawer id="lead-status-settings" title="Lead status settings">
            <form method="post" action="{{ route('workspace.leads.statuses.store') }}" class="row">@csrf
                @if(request()->routeIs('workspace.archive.*'))<input type="hidden" name="from_archive" value="1">@endif
                <x-input name="status_name" label="New status name" maxlength="64" required />
                <label class="field">Stage<select name="stage"><option value="active">Active</option><option value="qualified">Qualified</option><option value="closed">Closed</option></select></label>
                <x-button>Add status</x-button>
            </form>
        </x-drawer>
    @endcan

    <x-filter-drawer id="lead-filters" title="Advanced filters" :action="route('workspace.leads.index')" :groups="[]" :filters="$filters"
        :options-url="route('workspace.api.leads.attribution', absolute: false)">
        @include('workspace.leads.advanced-filters')
    </x-filter-drawer>

    @include('workspace.leads.quick-remark-drawer')

    <x-drawer id="new-lead" title="Add New Lead" description="Quickly add a new enquiry. Complete property & budget profile anytime on the lead detail page." class="sales-form-drawer" :initial-open="$openCreate || $errors->hasAny(['name', 'email', 'phone', 'source', 'requirements', 'intake.whatsapp'])">
        <form id="new-lead-form" method="post" action="{{ route('workspace.leads.store') }}" class="stack" data-submit-once>
            @csrf
            <input type="hidden" name="request_key" value="{{ old('request_key', $requestKey) }}">
            <x-ai-autofill
                context="lead_create"
                placeholder="e.g. Rohit 7894561330, email rohit@gmail.com, Facebook, WhatsApp 9519253748, unassigned…"
            />
            <div class="form-grid">
                <x-input id="new-lead-name" name="name" label="Full name *" maxlength="120" placeholder="Client full name" required />
                <x-input id="new-lead-phone" name="phone" type="tel" label="Mobile number" maxlength="24" placeholder="e.g. 9876543210" />
                <x-input id="new-intake-whatsapp" name="intake[whatsapp]" error-key="intake.whatsapp" :value="old('intake.whatsapp')" label="WhatsApp number (optional)" type="tel" maxlength="24" placeholder="If different from mobile" />
                <x-input id="new-lead-email" name="email" type="email" label="Email address (optional)" maxlength="254" placeholder="client@email.com" />
                <x-lead-select id="new-lead-source" name="source" label="Lead source" required>
                    @foreach($sources as $source)<option value="{{ $source->value }}" @selected(old('source', 'manual') === $source->value)>{{ $source->label() }}</option>@endforeach
                </x-lead-select>
                @php
                    $autoDistActive = (bool) ($hasAutoDistribution ?? false);
                @endphp
                @if(! ($canViewAllLeads ?? false))
                    <div class="field">
                        <span>Assign to (Co-worker)</span>
                        <input type="text" value="{{ $autoDistActive ? 'Auto-assigned via Distribution rules' : 'Assigned to me' }}" disabled>
                    </div>
                @else
                    <x-lead-select id="new-lead-assignee" name="assignee" label="Assign to (Co-worker)">
                        <option value="">{{ $autoDistActive ? 'Auto-assign via Distribution' : 'Unassigned' }}</option>
                        @foreach($ownerChoices as $member)
                            <option value="{{ $member->public_id }}" @selected(old('assignee', $autoDistActive ? '' : ($currentMemberPublicId ?? '')) === $member->public_id)>{{ $member->name }}{{ ($currentMemberPublicId ?? null) === $member->public_id ? ' (Me)' : '' }}</option>
                        @endforeach
                    </x-lead-select>
                @endif
            </div>
            <div class="field">
                <label for="requirements">Quick note / requirement (optional)</label>
                <textarea id="requirements" name="requirements" maxlength="8000" rows="2" placeholder="e.g. 3BHK interior consultation…">{{ old('requirements') }}</textarea>
            </div>
            <small class="muted">Property type, area, budget, city, site address &amp; campaign attribution can be filled anytime on the Lead Profile page.</small>
        </form>
        <x-slot:footer><x-button type="button" data-dialog-close>Cancel</x-button><x-button form="new-lead-form" primary>Save lead</x-button></x-slot:footer>
    </x-drawer>
    <x-drawer id="quick-visit-drawer" title="Schedule site visit" description="Schedule a first or additional follow-up site visit." class="lead-form-drawer visit-editor" icon-close>
        <form id="quick-visit-form" method="post" action="{{ route('workspace.site-visits.store') }}" class="stack" data-submit-once data-visit-schedule-form>
            @csrf
            <input type="hidden" name="request_key" value="{{ (string) Str::uuid() }}" data-quick-visit-key>
            <input type="hidden" name="lead" value="" data-quick-visit-lead-input>
            <input type="hidden" name="return_to" value="leads">
            <p class="muted" data-quick-visit-lead-label></p>

            <div class="field">
                <label for="quick-visit-time">Visit date &amp; time (IST) <span aria-hidden="true">*</span></label>
                <div class="sv-preset-row" aria-label="Quick date presets">
                    <button type="button" class="sv-preset-chip" data-visit-preset="tomorrow">Tomorrow 11 AM</button>
                    <button type="button" class="sv-preset-chip" data-visit-preset="plus2">+2 Days</button>
                    <button type="button" class="sv-preset-chip" data-visit-preset="saturday">This Saturday</button>
                    <button type="button" class="sv-preset-chip" data-visit-preset="nextweek">Next Week</button>
                </div>
                <input id="quick-visit-time" name="starts_at" type="datetime-local" value="{{ CarbonImmutable::now('Asia/Kolkata')->addDay()->setTime(11, 0)->format('Y-m-d\TH:i') }}" data-visit-datetime data-dtp-earliest="today" required>
            </div>

            <div class="field">
                <label for="quick-visit-title">Visit label / purpose</label>
                <input id="quick-visit-title" name="title" maxlength="150" placeholder="Auto-numbered (e.g. Site visit #2 · Measurement)">
            </div>
            <p class="muted sv-unassigned-note">Site visit will be scheduled as <strong>Unassigned</strong>. Assignment to a Site Visitor happens only in the Site Visits table.</p>

            <x-location-map-picker
                id="quick-visit-location"
                name="location"
                label="Site address"
                input-attr="data-quick-visit-location-input"
            />

            <div class="field">
                <label for="quick-visit-notes">Visit notes &amp; brief</label>
                <textarea id="quick-visit-notes" name="notes" rows="3" maxlength="4000" placeholder="e.g. Laser measurement, site verification or sample presentation…"></textarea>
            </div>
        </form>
        <x-slot:footer>
            <x-button type="button" data-dialog-close>Cancel</x-button>
            <x-button form="quick-visit-form" primary>Schedule site visit</x-button>
        </x-slot:footer>
    </x-drawer>

    <x-drawer id="shared-visit-editor" title="Edit & reschedule site visit" description="WORKSPACE EDITOR · Reschedule appointment, reassign visitor or manage site files" class="lead-form-drawer visit-editor">
        <div class="stack" data-drawer-fragment>
            <p class="muted" role="status">Loading site visit…</p>
        </div>
    </x-drawer>

    <x-drawer id="lead-follow-up-drawer" title="Follow-up" description="Plan the next call or message, or change the planned one." class="lead-form-drawer" icon-close>
        <div class="stack" data-drawer-fragment>
            <p class="muted" role="status">Loading follow-ups…</p>
        </div>
    </x-drawer>

    <x-drawer id="log-call-drawer" title="Log call" description="Record call status, next follow-up, and remark." class="call-outcome-drawer lead-form-drawer">
        <div class="stack" data-drawer-fragment>
            <p class="muted" role="status">Loading call workspace…</p>
        </div>
    </x-drawer>
@endcomponent
