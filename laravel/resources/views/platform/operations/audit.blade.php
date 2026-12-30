@use('App\Support\AuditLabel')
@use('App\Support\DisplayTime')
@use('App\Support\ReadableId')
@use('Illuminate\Support\Str')
@php
    $auditKpis = $auditKpis ?? ['total' => $events->total(), 'last_24h' => 0, 'last_7d' => 0, 'actors' => 0];
    $kpiItems = [
        ['label' => 'Recorded events', 'value' => number_format((int) $auditKpis['total']), 'note' => 'Immutable platform audit trail', 'icon' => 'shield'],
        ['label' => 'Last 24 hours', 'value' => number_format((int) $auditKpis['last_24h']), 'note' => 'Recent configuration & billing changes', 'icon' => 'clock'],
        ['label' => 'Last 7 days', 'value' => number_format((int) $auditKpis['last_7d']), 'note' => 'Changes recorded this week', 'icon' => 'calendar'],
        ['label' => 'Active staff actors', 'value' => number_format((int) $auditKpis['actors']), 'note' => 'Distinct platform team members logged', 'icon' => 'users'],
    ];
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Audit logs', 'description' => 'Review recorded platform changes by action, staff actor and company.'])
    @slot('pageActions')
        <a class="button" href="{{ route('platform.audit.export', Illuminate\Support\Arr::except($filters, ['page'])) }}">Export CSV</a>
    @endslot
    <x-kpi-cards aria-label="Audit summary" :items="$kpiItems" />
    <section class="card">
        <header class="table-toolbar"><div><h2>Activity history</h2><p class="muted">Recorded changes to platform settings, companies and billing.</p></div></header>
        <form class="preview-table-toolbar platform-filter-fields" method="get" action="{{ route('platform.audit.index') }}">
            <x-input name="q" label="Search" placeholder="Action, subject, company or staff…" :value="$filters['q'] ?? ''" maxlength="80" />
            <x-input name="action" label="Action" placeholder="e.g. subscription.changed" :value="$filters['action'] ?? ''" maxlength="64" />
            <x-input name="actor" label="Staff actor" placeholder="Name or email…" :value="$filters['actor'] ?? ''" maxlength="80" />
            <x-input name="company" label="Company" placeholder="Studio name or ID…" :value="$filters['company'] ?? ''" maxlength="80" />
            <x-input name="from" type="date" label="From" :value="$filters['from'] ?? ''" />
            <x-input name="to" type="date" label="To" :value="$filters['to'] ?? ''" />
            <x-button>Filter events</x-button>
            <a class="button" href="{{ route('platform.audit.index') }}">Clear</a>
        </form>
        @php
            $auditRows = [];
            foreach ($events as $event) {
                $subjectText = (string) ($event->subject ?? '');
                $changes = is_string($event->changes) && $event->changes !== '' ? json_decode($event->changes, true) : null;
                $auditRows[] = [
                    'event' => $event,
                    'label' => AuditLabel::for($event->action),
                    'subject' => $event->subject_label ?? $event->company_name ?? null,
                    'reference' => $subjectText === '' ? null : (Str::isUlid($subjectText) ? ReadableId::make('REF', $subjectText) : $subjectText),
                    'changes' => is_array($changes) ? $changes : [],
                    'when' => DisplayTime::format($event->created_at, 'd M Y, g:i a', true),
                ];
            }
        @endphp
        <div class="table-scroll" role="region" aria-label="Audit events" tabindex="0">
            <table class="directory-table audit-table">
                <thead><tr><th>What happened</th><th>Subject</th><th>Staff</th><th>Company</th><th>Recorded</th><th>Details</th></tr></thead>
                <tbody>
                    @forelse($auditRows as $row)
                        <tr>
                            <td><strong>{{ $row['label'] }}</strong></td>
                            <td>
                                @if($row['subject'])<strong>{{ $row['subject'] }}</strong>@endif
                                @if($row['reference'])<small class="muted audit-meta">{{ $row['reference'] }}</small>@elseif(! $row['subject'])—@endif
                            </td>
                            <td>{{ $row['event']->actor_name ?: (empty($row['event']->actor) ? 'System' : 'Staff '.ReadableId::make('STF', (string) $row['event']->actor)) }}</td>
                            <td>{{ $row['event']->company_name ?: (empty($row['event']->company) ? 'Platform' : ReadableId::company((string) $row['event']->company)) }}</td>
                            <td>{{ $row['when'] }}</td>
                            <td><x-button type="button" class="button-small" data-dialog-open="audit-event-{{ $loop->index }}">View details{{ $row['changes'] === [] ? '' : ' ('.count($row['changes']).')' }}</x-button></td>
                        </tr>
                    @empty
                        <tr><td colspan="6"><x-empty-state title="No events">No events match these filters.</x-empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <footer class="table-footer">{{ $events->links('components.directory-pagination') }}</footer>
    </section>

    <section class="card">
        <header class="table-toolbar"><div><h2>Admin sign-in alerts</h2><p class="muted">Wrong passwords on the admin sign-in and password checks, last 30 days (latest 25).</p></div></header>
        <div class="table-scroll" role="region" aria-label="Admin sign-in alerts" tabindex="0">
            <table class="directory-table">
                <thead><tr><th>What happened</th><th>Account</th><th>IP address</th><th>Browser</th><th>When</th></tr></thead>
                <tbody>
                    @forelse(($signInAlerts ?? []) as $alert)
                        <tr>
                            <td>{{ ['login.failed' => 'Wrong sign-in password', 'password.confirm.failed' => 'Wrong password on a confirmation', 'password.confirm.lockout' => 'Signed out after 10 wrong passwords'][$alert->action] ?? $alert->action }}</td>
                            <td>
                                @if($alert->account_email)
                                    <strong>{{ $alert->account_name }}</strong> <span class="muted">· {{ $alert->account_email }}</span>
                                @else
                                    <span class="muted">Email not registered as staff</span>
                                @endif
                            </td>
                            <td>{{ $alert->ip ?: '—' }}</td>
                            <td>{{ $alert->user_agent ? Str::limit($alert->user_agent, 60) : '—' }}</td>
                            <td>{{ DisplayTime::format($alert->created_at, 'd M Y, g:i a', true) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5"><x-empty-state title="No sign-in alerts">No wrong admin passwords were recorded in the last 30 days.</x-empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @foreach($auditRows as $row)
        <x-drawer :id="'audit-event-'.$loop->index" :title="$row['label']" :description="'Recorded '.$row['when']" class="audit-drawer">
            <section class="audit-detail-block" aria-label="Event">
                <h3>Event</h3>
                <dl class="audit-detail">
                    <dt>Action code</dt><dd><code>{{ $row['event']->action }}</code></dd>
                    @if($row['subject'])<dt>Subject</dt><dd>{{ $row['subject'] }}</dd>@endif
                    @if($row['reference'])<dt>Reference</dt><dd>{{ $row['reference'] }}</dd>@endif
                    <dt>Staff</dt>
                    <dd>{{ $row['event']->actor_name ?: 'System' }}@if(! empty($row['event']->actor)) <span class="muted">· {{ ReadableId::make('STF', (string) $row['event']->actor) }}</span>@endif</dd>
                    <dt>Company</dt>
                    <dd>{{ $row['event']->company_name ?: 'Platform' }}@if(! empty($row['event']->company)) <span class="muted">· {{ ReadableId::company((string) $row['event']->company) }}</span>@endif</dd>
                    <dt>Recorded</dt><dd>{{ $row['when'] }}</dd>
                </dl>
            </section>
            <section class="audit-detail-block" aria-label="What changed">
                <h3>What changed</h3>
                @if($row['changes'] === [])
                    <p class="muted flush">No field values were recorded for this event.</p>
                @else
                    <dl class="audit-detail">
                        @foreach($row['changes'] as $k => $v)
                            <dt>{{ Str::headline((string) $k) }}</dt>
                            <dd>{{ is_scalar($v) || $v === null ? (is_bool($v) ? ($v ? 'Yes' : 'No') : ((string) ($v ?? '') === '' ? '—' : (string) $v)) : json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</dd>
                        @endforeach
                    </dl>
                @endif
            </section>
            <x-slot:footer><x-button type="button" data-dialog-close>Close</x-button></x-slot:footer>
        </x-drawer>
    @endforeach
@endcomponent
