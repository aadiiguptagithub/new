@use('App\Domain\Crm\LeadSource')
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Dashboard', 'description' => 'Track enquiries, quotation approvals and confirmed client projects.'])
    @slot('pageActions')
        <a class="button" href="{{ route('workspace.leads.index') }}"><x-icon name="group" />Open leads</a>
        <a class="button button-primary" href="{{ route('workspace.leads.index', ['create' => 1]) }}"><x-icon name="add" />New lead</a>
    @endslot
    <section class="dashboard-work-banner" aria-labelledby="dashboard-work-title">
        <div><h2 id="dashboard-work-title">Tasks to attend</h2><p class="muted">Follow-ups and site visits across the workspace.</p></div>
        <a class="button button-primary" href="#tasks-to-attend"><x-icon name="clock" />Today's Work</a>
    </section>
    <section aria-label="Pipeline totals">
        <x-kpi-cards :items="[
            ['label' => 'All leads', 'value' => (int) $totals->total, 'note' => 'All enquiry sources', 'icon' => 'group'],
            ['label' => 'New enquiries', 'value' => (int) $totals->new_count, 'note' => 'New leads in your pipeline', 'icon' => 'user'],
            ['label' => 'Callbacks due', 'value' => (int) $totals->callback_due, 'note' => 'Follow up with your leads', 'icon' => 'clock'],
            ['label' => 'Follow-up overdue', 'value' => (int) $totals->overdue_count, 'note' => 'The planned time has passed', 'icon' => 'bell', 'tone' => $totals->overdue_count > 0 ? 'danger' : null],
        ]" />
    </section>
    <x-card title="Recent enquiries" description="Open a lead to review requirements and follow up." class="client-directory">
        <x-slot:actions><a class="button" href="{{ route('workspace.leads.index') }}">View all</a></x-slot:actions>
        <div class="table-scroll" role="region" aria-label="Recent enquiries" tabindex="0"><table><thead><tr><th scope="col">Name</th><th scope="col">Source</th><th scope="col">Status</th><th scope="col">Next step</th></tr></thead><tbody>
            @forelse($recent as $lead)
                <tr><th scope="row"><a href="{{ route('workspace.leads.show', $lead->url_reference ?? $lead->public_id) }}">{{ $lead->name }}</a></th><td>{{ LeadSource::from($lead->source)->label() }}</td><td><x-badge tone="neutral">{{ $lead->status }}</x-badge></td><td><a class="button" href="{{ route('workspace.leads.show', $lead->url_reference ?? $lead->public_id) }}">Open</a></td></tr>
            @empty
                <tr><td colspan="4"><div class="client-empty"><strong>No enquiries received yet.</strong><p>Add a lead manually or publish a lead form to get started.</p></div></td></tr>
            @endforelse
        </tbody></table></div>
    </x-card>
    <x-card id="tasks-to-attend" title="Follow-ups & site visits" description="Review assigned work and keep your schedule up to date." class="client-directory">
        <form method="get" action="{{ route('workspace.crm.dashboard') }}" class="row client-work-filters">
            <label class="field">Schedule<select name="due">
                @foreach(['today' => 'Today', 'overdue' => 'Before today', 'upcoming' => 'After today', 'all' => 'All dates'] as $key => $label)
                    <option value="{{ $key }}" @selected($filter['due'] === $key)>{{ $label }}</option>
                @endforeach
            </select></label>
            <label class="field">Assignee<select name="scope"><option value="all">All assignees</option><option value="mine" @selected(($filter['scope'] ?? null) === 'mine')>Assigned to me</option></select></label>
            <label class="field">Work type<select name="kind">
                <option value="">All work</option>
                <option value="follow_up" @selected(($filter['kind'] ?? null) === 'follow_up')>Follow-ups</option>
                <option value="site_visit" @selected(($filter['kind'] ?? null) === 'site_visit')>Site visits</option>
            </select></label><x-button>Apply filters</x-button>
        </form>
        @include('workspace.leads.task-table', ['rows' => $tasks, 'empty' => 'No open tasks match these filters.'])
    </x-card>
@endcomponent
