@use('App\Support\DisplayTime')
@php
    $customFieldsCount = count($customFields);
    $rulesPayload = json_encode($rulesJson, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
    $suggestionsPayload = json_encode($suggestions, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
    $operatorsPayload = json_encode($operators, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
    $fieldGroupsPayload = json_encode($fieldGroups, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
    $customFieldsPayload = json_encode($customFields, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
    $kpiItems = [
        ['label' => 'Active rules', 'value' => $kpis['active_rules'].' / '.$kpis['total_rules'], 'note' => 'Checked from top to bottom', 'icon' => 'filter'],
        ['label' => 'Auto-assigned today', 'value' => $kpis['assigned_today'], 'note' => 'Routed automatically across all sources', 'icon' => 'sparkle'],
        ['label' => 'Reps in distribution', 'value' => $kpis['active_reps'], 'note' => 'Active members receiving auto-routed leads', 'icon' => 'group'],
        ['label' => 'FIFS queue · Avg close', 'value' => $kpis['queued_fifo'].' · '.$kpis['avg_handling_label'], 'note' => 'Waiting in FIFS queue & average handling time', 'icon' => 'clock'],
    ];
@endphp

@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => $canManage ? 'Auto Distribution' : 'My Completions',
    'breadcrumbTitle' => $canManage ? 'Auto Distribution' : 'My Completions',
    'description' => $canManage
        ? 'Route incoming Meta, Google Ads, Website, WordPress, Widget, and manual leads automatically by field, form, campaign, UTM, or custom field.'
        : 'Track your lead handling duration, closing status, and delay notes.',
])
    @if($canManage)
        @slot('pageActions')
            <x-button type="button" data-dialog-open="dist-sim-modal"><x-icon name="search" />Test a sample lead</x-button>
            <x-button primary type="button" data-dist-new-rule><x-icon name="add" />New auto-assign rule</x-button>
        @endslot
    @endif

    <div
        class="dist-root stack"
        data-dist-root
        data-store-url="{{ $storeUrl }}"
        data-simulate-url="{{ $simulateUrl }}"
        data-rules="{{ $rulesPayload }}"
        data-suggestions="{{ $suggestionsPayload }}"
        data-operators="{{ $operatorsPayload }}"
        data-field-groups="{{ $fieldGroupsPayload }}"
        data-custom-fields="{{ $customFieldsPayload }}"
    >
        @if($canManage)
            <x-kpi-cards :items="$kpiItems" />

            @if($manualOnlyMembers->isNotEmpty() && $kpis['active_rules'] > 0)
                <div class="dist-notice dist-notice-info" role="status">
                    <x-icon name="user" />
                    <div>
                        <strong>{{ $manualOnlyMembers->count() }} {{ $manualOnlyMembers->count() === 1 ? 'member is' : 'members are' }} not yet in any active Auto Distribution rule:</strong>
                        {{ $manualOnlyMembers->pluck('name')->implode(', ') }}.
                        {{ $manualOnlyMembers->count() === 1 ? 'This member gets' : 'These members get' }} a lead only when Owner/Admin or a Manager assigns it by hand.
                    </div>
                </div>
            @elseif($kpis['active_rules'] === 0)
                <div class="dist-notice dist-notice-warn" role="status">
                    <x-icon name="warning" />
                    <div>
                        <strong>No active auto-assign rules yet.</strong>
                        Create your first rule (plus a Catch-All Fallback rule) so every Meta, Google, Website, WordPress, and Widget lead routes automatically.
                    </div>
                </div>
            @endif
        @endif

        <nav class="dist-tabs" role="tablist" aria-label="Auto distribution views">
            @if($canManage)
                <a href="{{ route('workspace.distribution.index', ['tab' => 'rules']) }}" @class(['dist-tab', 'is-active' => $activeTab === 'rules']) data-dist-tab="rules">
                    Rules <span class="dist-tab-badge">{{ $rules->count() }}</span>
                </a>
                <a href="{{ route('workspace.distribution.index', ['tab' => 'queue']) }}" @class(['dist-tab', 'is-active' => $activeTab === 'queue']) data-dist-tab="queue">
                    FIFS Queue <span class="dist-tab-badge">{{ $fifoQueue->count() }}</span>
                </a>
                <a href="{{ route('workspace.distribution.index', ['tab' => 'logs']) }}" @class(['dist-tab', 'is-active' => $activeTab === 'logs']) data-dist-tab="logs">
                    Distribution Log <span class="dist-tab-badge">{{ $logs->count() }}</span>
                </a>
            @endif
            <a href="{{ route('workspace.distribution.index', ['tab' => 'completions']) }}" @class(['dist-tab', 'is-active' => $activeTab === 'completions']) data-dist-tab="completions">
                {{ $canManage ? 'Completions & Time' : 'My Completions & Time' }} <span class="dist-tab-badge">{{ $completions->count() }}</span>
            </a>
        </nav>

        {{-- TAB 1: RULES --}}
        @if($canManage)
            <section data-dist-panel="rules" @if($activeTab !== 'rules') hidden @endif>
                <x-card
                    title="Auto-assign rules"
                    description="Rules are checked from top to bottom. One team member can be ticked in multiple rules and sources."
                >
                    @if($rules->isEmpty())
                        <div class="dist-empty">
                            <p class="muted">No auto-assign rules configured yet.</p>
                            <x-button primary type="button" data-dist-new-rule><x-icon name="add" />Create first auto-assign rule</x-button>
                        </div>
                    @else
                        <div class="dist-rule-list">
                            @foreach($rules as $rule)
                                <article @class(['dist-rule-card', 'is-paused' => ! $rule->is_active, 'is-fallback' => $rule->is_fallback])>
                                    <div class="dist-rule-main">
                                        <div class="dist-rule-top">
                                            <span class="dist-priority-pill">{{ $rule->is_fallback ? 'Fallback' : '#'.$loop->iteration }}</span>
                                            <h3 class="dist-rule-name">{{ $rule->name }}</h3>
                                            <span @class(['dist-status-pill', 'is-on' => $rule->is_active, 'is-off' => ! $rule->is_active])>
                                                {{ $rule->is_active ? 'Active' : 'Paused' }}
                                            </span>
                                            <span class="dist-method-pill">{{ $methodShortLabels[$rule->method] ?? $rule->method }}</span>
                                            @if($rule->method === 'fifo')
                                                <span class="dist-meta-pill">Max {{ (int) $rule->fifo_max_active }} active/rep</span>
                                            @endif
                                            @if($rule->sla_minutes)
                                                <span class="dist-meta-pill">SLA {{ \App\Domain\Crm\LeadDistributor::formatDuration((int) $rule->sla_minutes * 60) }}</span>
                                            @endif
                                            @if($rule->send_email_notification)
                                                <span class="dist-meta-pill">Email alert</span>
                                            @endif
                                        </div>

                                        <div class="dist-rule-conditions">
                                            @if($rule->is_fallback || $rule->conditions->isEmpty())
                                                <span class="dist-cond-chip is-fallback-chip">Matches all remaining leads (Catch-All)</span>
                                            @else
                                                @foreach($rule->conditions as $cIdx => $cond)
                                                    @if($cIdx > 0)
                                                        <span class="dist-cond-join">{{ strtoupper((string) $rule->match_mode) === 'ANY' ? 'OR' : 'AND' }}</span>
                                                    @endif
                                                    @php
                                                        $cFieldLabel = $customFields[$cond->field_key] ?? ($cond->custom_key ? $cond->field_key.'.'.$cond->custom_key : $cond->field_key);
                                                        $cOpLabel = $operators[$cond->operator] ?? $cond->operator;
                                                    @endphp
                                                    <span class="dist-cond-chip">
                                                        <strong>{{ $cFieldLabel }}</strong>
                                                        <span>{{ $cOpLabel }}</span>
                                                        @if(! in_array($cond->operator, ['is_empty', 'is_not_empty'], true))
                                                            <code>{{ $cond->value }}</code>
                                                        @endif
                                                    </span>
                                                @endforeach
                                            @endif
                                        </div>

                                        <div class="dist-rule-reps">
                                            @foreach($rule->targets as $target)
                                                <span @class(['dist-rep-chip', 'is-rep-paused' => ! $target->is_active || $target->member_status !== 'active'])>
                                                    <span class="dist-rep-name">{{ $target->member_name }}</span>
                                                    @if($rule->method === 'percentage')
                                                        <span class="dist-rep-share">{{ (int) $target->weight }}%</span>
                                                    @endif
                                                    @if($target->daily_cap || $target->monthly_cap)
                                                        <span class="dist-rep-cap">
                                                            @if($target->daily_cap) {{ $target->today_count }}/{{ $target->daily_cap }}d @endif
                                                            @if($target->monthly_cap) {{ $target->month_count }}/{{ $target->monthly_cap }}m @endif
                                                        </span>
                                                    @endif
                                                    @if(! $target->is_active)
                                                        <span class="dist-rep-cap">Paused</span>
                                                    @endif
                                                </span>
                                            @endforeach
                                            <span class="dist-rule-count muted">· {{ (int) $rule->total_assigned }} routed total</span>
                                        </div>
                                    </div>

                                    <div class="dist-rule-actions">
                                        <x-button type="button" data-dist-edit-rule="{{ $rule->public_id }}"><x-icon name="edit" />Edit</x-button>
                                        <form method="post" action="{{ route('workspace.distribution.rules.toggle', $rule->public_id) }}" data-submit-once>
                                            @csrf
                                            @method('PATCH')
                                            <x-button type="submit">{{ $rule->is_active ? 'Pause' : 'Resume' }}</x-button>
                                        </form>
                                        <form method="post" action="{{ route('workspace.distribution.rules.duplicate', $rule->public_id) }}" data-submit-once>
                                            @csrf
                                            <x-button type="submit" class="button-icon" title="Duplicate rule" aria-label="Duplicate rule"><x-icon name="copy" /></x-button>
                                        </form>
                                        <form method="post" action="{{ route('workspace.distribution.rules.destroy', $rule->public_id) }}" data-submit-once data-confirm="Delete the auto-assign rule &quot;{{ $rule->name }}&quot;? New leads will no longer be routed by it. Leads it already assigned stay with their handlers.">
                                            @csrf
                                            @method('DELETE')
                                            <x-button type="submit" class="button-icon dist-btn-danger" title="Delete rule" aria-label="Delete rule"><x-icon name="trash" /></x-button>
                                        </form>
                                    </div>
                                </article>
                            @endforeach
                        </div>
                    @endif
                </x-card>
            </section>

            {{-- TAB 2: FIFS QUEUE --}}
            <section data-dist-panel="queue" @if($activeTab !== 'queue') hidden @endif>
                <x-card
                    title="FIFS waiting queue"
                    description="Leads waiting for the next free team member. As soon as a rep completes their active lead, the oldest lead here is auto-assigned immediately."
                >
                    @if($fifoQueue->isEmpty())
                        <div class="dist-empty">
                            <p class="muted">No leads are currently waiting in the FIFS queue.</p>
                        </div>
                    @else
                        <div class="table-scroll" role="region" aria-label="FIFS waiting queue" tabindex="0">
                            <table>
                                <thead>
                                    <tr>
                                        <th>#</th>
                                        <th>Lead</th>
                                        <th>Source</th>
                                        <th>Rule</th>
                                        <th>Queued at</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($fifoQueue as $qIdx => $qLead)
                                        <tr>
                                            <td>{{ $qIdx + 1 }}</td>
                                            <td>
                                                <a href="{{ route('workspace.leads.show', $qLead->url_reference ?? $qLead->public_id) }}">{{ $qLead->name }}</a>
                                                <div class="muted">{{ $qLead->phone ?: ($qLead->email ?: '—') }}</div>
                                            </td>
                                            <td>{{ ucfirst(str_replace('_', ' ', (string) $qLead->source)) }}</td>
                                            <td>{{ $qLead->rule_name ?: '—' }}</td>
                                            <td>{{ DisplayTime::format($qLead->distribution_queued_at) }}</td>
                                            <td>
                                                <a class="button" href="{{ route('workspace.leads.show', $qLead->url_reference ?? $qLead->public_id) }}">Open lead</a>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </x-card>
            </section>

            {{-- TAB 3: DISTRIBUTION LOG --}}
            <section data-dist-panel="logs" @if($activeTab !== 'logs') hidden @endif>
                <x-card
                    title="Recent auto-distribution log"
                    description="Last 100 automatic routing events across all channels."
                >
                    @if($logs->isEmpty())
                        <div class="dist-empty">
                            <p class="muted">No auto-distribution events recorded yet.</p>
                        </div>
                    @else
                        <div class="table-scroll" role="region" aria-label="Distribution log" tabindex="0">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Time</th>
                                        <th>Lead</th>
                                        <th>Source</th>
                                        <th>Rule</th>
                                        <th>Method</th>
                                        <th>Assigned to</th>
                                        <th>Outcome</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($logs as $log)
                                        <tr>
                                            <td>{{ DisplayTime::format($log->created_at) }}</td>
                                            <td>
                                                @if($log->lead_public_id)
                                                    <a href="{{ route('workspace.leads.show', $log->lead_url_reference ?? $log->lead_public_id) }}">{{ $log->lead_name }}</a>
                                                @else
                                                    <span class="muted">Deleted lead</span>
                                                @endif
                                            </td>
                                            <td>{{ $log->lead_source ? ucfirst(str_replace('_', ' ', (string) $log->lead_source)) : '—' }}</td>
                                            <td>{{ $log->rule_name ?: '—' }}</td>
                                            <td>{{ $methodShortLabels[$log->method] ?? ($log->method ?: '—') }}</td>
                                            <td>{{ $log->member_name ?: '—' }}</td>
                                            <td>
                                                <span @class([
                                                    'dist-outcome-pill',
                                                    'is-assigned' => $log->outcome === 'assigned',
                                                    'is-queued' => $log->outcome === 'queued_fifo',
                                                    'is-skipped' => $log->outcome === 'skipped_cap',
                                                ])>
                                                    {{ match ($log->outcome) {
                                                        'assigned' => 'Assigned',
                                                        'queued_fifo' => 'Queued (FIFS)',
                                                        'skipped_cap' => 'Skipped (Cap)',
                                                        default => ucfirst((string) $log->outcome),
                                                    } }}
                                                </span>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </x-card>
            </section>
        @endif

        {{-- TAB 4: COMPLETIONS & HANDLING TIME (Admin sees all, Team member sees own) --}}
        <section data-dist-panel="completions" @if($activeTab !== 'completions') hidden @endif>
            <x-card
                :title="$canManage ? 'Lead completions, closing time & delay notes' : 'My completed leads & closing time'"
                description="Shows how long each lead took from assignment to completion, SLA status, and closing / delay experience notes."
            >
                @if($completions->isEmpty())
                    <div class="dist-empty">
                        <p class="muted">No completed leads recorded yet. Open any lead and click "Complete / Close lead" to record handling time &amp; experience notes.</p>
                    </div>
                @else
                    <div class="table-scroll" role="region" aria-label="Lead completion times" tabindex="0">
                        <table>
                            <thead>
                                <tr>
                                    <th>Lead</th>
                                    @if($canManage)
                                        <th>Team member</th>
                                    @endif
                                    <th>Assigned → Completed</th>
                                    <th>Total time</th>
                                    <th>SLA</th>
                                    <th>Delay reason &amp; experience notes</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($completions as $row)
                                    <tr>
                                        <td>
                                            <a href="{{ route('workspace.leads.show', $row->url_reference ?? $row->public_id) }}">{{ $row->name }}</a>
                                            <div class="muted">{{ ucfirst(str_replace('_', ' ', (string) $row->source)) }} · {{ $row->status_name ?: 'Closed' }}</div>
                                        </td>
                                        @if($canManage)
                                            <td>{{ $row->member_name ?: 'Unassigned' }}</td>
                                        @endif
                                        <td>
                                            <div>{{ DisplayTime::format($row->assigned_at ?? $row->created_at) }}</div>
                                            <div class="muted">→ {{ DisplayTime::format($row->completed_at) }}</div>
                                        </td>
                                        <td><strong>{{ $row->handling_label }}</strong></td>
                                        <td>
                                            @if($row->sla_delayed)
                                                <span class="dist-sla-pill is-delayed">Delayed +{{ $row->sla_over_label }}</span>
                                            @elseif($row->sla_minutes)
                                                <span class="dist-sla-pill is-ontime">On time</span>
                                            @else
                                                <span class="muted">—</span>
                                            @endif
                                        </td>
                                        <td>
                                            @if($row->delay_reason_label)
                                                <div class="dist-delay-reason">{{ $row->delay_reason_label }}</div>
                                            @endif
                                            @if($row->closing_notes)
                                                <div class="dist-delay-note">{{ $row->closing_notes }}</div>
                                            @elseif(! $row->delay_reason_label)
                                                <span class="muted">No closing note recorded</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-card>
        </section>
    </div>

    @if($canManage)
        {{-- SCREENSHOT-MATCHED MODAL: NEW / EDIT AUTO-ASSIGN RULE --}}
        <dialog class="drawer dist-modal" id="dist-rule-modal" aria-labelledby="dist-rule-modal-title" closedby="any">
            <div class="drawer-content dist-modal-content">
                <header class="drawer-heading">
                    <div>
                        <h2 id="dist-rule-modal-title" data-dist-modal-title>New auto-assign rule</h2>
                    </div>
                    <x-button type="button" class="button-icon" data-dialog-close aria-label="Close modal">
                        <x-icon name="close" />
                    </x-button>
                </header>

                <form method="post" action="{{ $storeUrl }}" id="dist-rule-form" class="drawer-body dist-modal-form" data-dist-form>
                    @csrf
                    <input type="hidden" name="_method" value="POST" data-dist-form-method>

                    <div class="dist-form-alert" data-dist-form-error hidden></div>

                    <div class="dist-grid-2">
                        <label class="field">
                            <span>Rule name *</span>
                            <input type="text" name="name" required maxlength="120" placeholder="e.g. Facebook Digital Marketing Form" data-dist-name>
                        </label>
                        <div class="field">
                            <span>Primary Field</span>
                            <select data-dist-primary-field aria-label="Primary field">
                                @foreach($fieldGroups as $groupLabel => $groupFields)
                                    <optgroup label="{{ $groupLabel }}">
                                        @foreach($groupFields as $fKey => $fLabel)
                                            <option value="{{ $fKey }}">{{ $fLabel }}</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                                @if($customFieldsCount > 0)
                                    <optgroup label="Discovered Custom Fields">
                                        @foreach($customFields as $cfKey => $cfLabel)
                                            <option value="{{ $cfKey }}">{{ $cfLabel }}</option>
                                        @endforeach
                                    </optgroup>
                                @endif
                            </select>
                            <small class="dist-help">
                                {{ $customFieldsCount }} custom {{ $customFieldsCount === 1 ? 'field' : 'fields' }} available — they appear at the bottom of the list.
                            </small>
                        </div>
                    </div>

                    {{-- CONDITIONS CONTAINER (row 0 mirrors screenshot Row 2 directly; extra conditions stack cleanly) --}}
                    <div class="dist-conditions-wrap" data-dist-conditions-wrap>
                        <div class="dist-match-bar" data-dist-match-bar hidden>
                            <span class="dist-help">When multiple conditions are added:</span>
                            <select name="match_mode" data-dist-match-mode aria-label="Condition match mode">
                                <option value="all">Match ALL conditions (AND)</option>
                                <option value="any">Match ANY condition (OR)</option>
                            </select>
                        </div>

                        <div class="dist-conditions-list" data-dist-conditions-list></div>

                        <div class="dist-cond-toolbar">
                            <button type="button" class="dist-link-btn" data-dist-add-condition>
                                <x-icon name="add" /> Add another condition
                            </button>
                            <label class="dist-inline-check">
                                <input type="checkbox" name="is_fallback" value="1" data-dist-fallback>
                                <span>Catch-All Fallback rule (no conditions — catches all remaining leads)</span>
                            </label>
                        </div>
                    </div>

                    <datalist id="dist-value-suggestions" data-dist-datalist></datalist>

                    <label class="field" data-dist-fifo-wrap hidden>
                        <span>Max active leads / rep</span>
                        <input type="number" name="fifo_max_active" min="1" max="50" value="1" data-dist-fifo-max>
                    </label>

                    <div class="field">
                        <span>When several reps are ticked, share leads by</span>
                        <select name="method" data-dist-method>
                            @foreach($methods as $mKey => $mLabel)
                                <option value="{{ $mKey }}">{{ $mLabel }}</option>
                            @endforeach
                        </select>
                        <div class="dist-method-hint-row">
                            <small class="dist-help" data-dist-method-hint>Only one rep ticked — every matching lead goes to them.</small>
                            <div class="dist-pct-controls" data-dist-pct-controls hidden>
                                <span class="dist-pct-meter" data-dist-pct-meter>Total: 0%</span>
                                <button type="button" class="dist-link-btn" data-dist-split-equal>Split equally</button>
                            </div>
                        </div>
                    </div>

                    <div class="field dist-assign-block">
                        <span>Assign to (tick everyone who should receive these leads)</span>
                        <div class="dist-user-search">
                            <x-icon name="search" />
                            <input type="search" placeholder="Search user — name, role, email or phone" data-dist-user-search autocomplete="off">
                        </div>
                        <div class="dist-user-counter" data-dist-user-counter>{{ $members->count() }} users · 0 ticked</div>

                        <div class="dist-user-grid" data-dist-user-grid>
                            @foreach($members as $mIdx => $member)
                                @php
                                    $memberRoleText = (string) ($member->role_label ?? $member->role ?? 'member');
                                    $searchHaystack = strtolower($member->name.' '.$memberRoleText.' '.($member->email ?? ''));
                                @endphp
                                <div class="dist-user-item" data-dist-user-item data-member-id="{{ $member->public_id }}" data-search="{{ $searchHaystack }}">
                                    <label class="dist-user-check">
                                        <input type="checkbox" value="{{ $member->public_id }}" data-dist-user-checkbox>
                                        <span class="dist-user-label">
                                            <strong>{{ $member->name }}</strong>
                                            <span class="dist-user-role">({{ $memberRoleText }})</span>
                                        </span>
                                    </label>
                                    <div class="dist-user-pct" data-dist-user-pct hidden>
                                        <input type="number" min="0" max="100" value="0" aria-label="Percentage for {{ $member->name }}" data-dist-user-weight>
                                        <span>%</span>
                                    </div>
                                </div>
                            @endforeach
                        </div>

                        <details class="dist-caps-details">
                            <summary>Optional: Daily / monthly lead cap &amp; pause per rep</summary>
                            <div class="dist-caps-table" data-dist-caps-list>
                                <p class="dist-help">Tick reps above to set optional daily/monthly caps or temporarily pause a rep.</p>
                            </div>
                        </details>

                        <small class="dist-help">
                            Reps who are paused, deactivated or at their daily / monthly lead cap are skipped automatically. The cap counts only automatically routed leads — leads assigned by hand never use it up.
                        </small>
                    </div>

                    <div class="dist-notify-block">
                        <label class="dist-notify-check">
                            <input type="checkbox" name="send_email_notification" value="1" data-dist-email-notify>
                            <span>
                                <strong>Email the lead details to whoever this rule assigns it to</strong>
                                <small class="dist-help">Sent from your configured SMTP account as soon as the rule routes the lead — including leads that arrive from Facebook, Google, Website, WordPress, or Widget while nobody is looking at the CRM.</small>
                            </span>
                        </label>
                    </div>

                    <div data-dist-hidden-targets></div>
                </form>

                <footer class="drawer-footer dist-modal-footer">
                    <x-button type="button" data-dialog-close>Cancel</x-button>
                    <x-button primary type="submit" form="dist-rule-form" data-dist-save-btn>Save</x-button>
                </footer>
            </div>
        </dialog>

        {{-- DRY-RUN SIMULATOR MODAL --}}
        <dialog class="drawer dist-modal" id="dist-sim-modal" aria-labelledby="dist-sim-title" closedby="any">
            <div class="drawer-content dist-modal-content">
                <header class="drawer-heading">
                    <div>
                        <h2 id="dist-sim-title">Test a sample lead</h2>
                        <p class="muted">Check which auto-assign rule and team member would receive a lead (no lead is created and no counters change).</p>
                    </div>
                    <x-button type="button" class="button-icon" data-dialog-close aria-label="Close simulator">
                        <x-icon name="close" />
                    </x-button>
                </header>
                <form class="drawer-body dist-modal-form" id="dist-sim-form" data-dist-sim-form>
                    @csrf
                    <div class="dist-grid-2">
                        <label class="field">
                            <span>Source platform</span>
                            <select name="source_platform">
                                <option value="META">META (Facebook / Instagram)</option>
                                <option value="GOOGLE">GOOGLE (Google Ads)</option>
                                <option value="WEBSITE">WEBSITE</option>
                                <option value="WORDPRESS">WORDPRESS</option>
                                <option value="WIDGET">WIDGET</option>
                                <option value="MANUAL">MANUAL</option>
                            </select>
                        </label>
                        <label class="field">
                            <span>Source</span>
                            <select name="source">
                                <option value="facebook">facebook</option>
                                <option value="instagram">instagram</option>
                                <option value="meta">meta</option>
                                <option value="google_ads">google_ads</option>
                                <option value="organic_website">organic_website</option>
                                <option value="manual">manual</option>
                            </select>
                        </label>
                    </div>
                    <div class="dist-grid-2">
                        <label class="field"><span>Form name</span><input type="text" name="form_name" placeholder="e.g. 3BHK Interior Enquiry Form"></label>
                        <label class="field"><span>Form / Widget ID</span><input type="text" name="form_id" placeholder="e.g. 1293386316184621"></label>
                    </div>
                    <div class="dist-grid-2">
                        <label class="field"><span>Ad name</span><input type="text" name="ad_name" placeholder="e.g. modular_kitchen_ad_1"></label>
                        <label class="field"><span>Campaign name / ID</span><input type="text" name="campaign_id" placeholder="e.g. 120251363128150388"></label>
                    </div>
                    <label class="field">
                        <span>Paste landing / ad URL (auto-parses UTMs, domain &amp; custom params)</span>
                        <input type="url" name="page_url" placeholder="https://example.com/?utm_source=instagram&utm_campaign=modular-kitchen&city=delhi">
                    </label>
                    <div class="dist-grid-2">
                        <label class="field"><span>City</span><input type="text" name="city" placeholder="e.g. Delhi"></label>
                        <label class="field"><span>Custom field (key = value)</span>
                            <div class="dist-grid-2-tight">
                                <input type="text" name="custom_field_key" placeholder="key (e.g. bhk_type)">
                                <input type="text" name="custom_field_value" placeholder="value">
                            </div>
                        </label>
                    </div>
                    <div class="dist-sim-result" data-dist-sim-result hidden></div>
                </form>
                <footer class="drawer-footer dist-modal-footer">
                    <x-button type="button" data-dialog-close>Close</x-button>
                    <x-button primary type="submit" form="dist-sim-form">Test match</x-button>
                </footer>
            </div>
        </dialog>
    @endif
@endcomponent
