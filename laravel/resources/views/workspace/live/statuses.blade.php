@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Lead & site visit statuses', 'description' => 'Add and manage the statuses used for your leads and your site visits.'])
    @slot('pageActions')<x-button type="button" data-dialog-open="add-visit-status">Add site visit status</x-button><x-button type="button" primary data-dialog-open="add-lead-status">Add lead status</x-button>@endslot

    <x-card title="Pipeline statuses" description="Statuses available across your Leads table, filters, and pipeline updates." class="client-directory">
        <div class="table-scroll" role="region" aria-label="Lead statuses" tabindex="0">
            <table>
                <thead><tr><th>Status</th><th>Stage</th><th>Leads</th><th>Actions</th></tr></thead>
                <tbody>
                    @forelse($statuses as $status)
                        @php
                            $stageTone = match ($status->stage) {
                                'qualified' => 'success',
                                'active' => 'info',
                                'closed' => 'danger',
                                default => 'neutral',
                            };
                        @endphp
                        <tr>
                            <th scope="row">{{ $status->name }}</th>
                            <td><x-badge :tone="$stageTone">{{ ucfirst($status->stage) }}</x-badge></td>
                            <td>{{ (int) ($status->leads_count ?? 0) }}</td>
                            <td>
                                <div class="row">
                                    <a class="button" href="{{ route('workspace.leads.index', ['status' => $status->public_id]) }}">View leads</a>
                                    @if((int) ($status->leads_count ?? 0) === 0 && $statuses->count() > 1 && $status->code !== 'new')
                                        <form method="post" action="{{ route('workspace.leads.statuses.destroy', $status->public_id) }}" data-submit-once data-confirm="Delete this lead status?">
                                            @csrf @method('DELETE')
                                            <x-button>Delete</x-button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4">Default statuses are created with your first lead or custom status.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-card>

    <x-card title="Site visit statuses" description="Statuses your team can pick on a site visit. The first three are built in; add your own below them." class="client-directory">
        <x-slot:actions><x-button type="button" data-dialog-open="add-visit-status">Add status</x-button></x-slot:actions>
        <div class="table-scroll" role="region" aria-label="Site visit statuses" tabindex="0">
            <table>
                <thead><tr><th>Status</th><th>Counts as</th><th>Visits</th><th>Actions</th></tr></thead>
                <tbody>
                    @foreach(\App\Domain\Crm\SiteVisitStatuses::STATES as $stateKey => $stateLabel)
                        <tr>
                            <th scope="row">{{ $stateLabel }} <x-badge tone="neutral">Built in</x-badge></th>
                            <td><x-badge :tone="$stateKey === 'complete' ? 'success' : ($stateKey === 'cancelled' ? 'neutral' : 'warning')">{{ $stateLabel }}</x-badge></td>
                            <td>—</td>
                            <td><a class="button" href="{{ route('workspace.site-visits.index', ['state' => $stateKey]) }}">View visits</a></td>
                        </tr>
                    @endforeach
                    @foreach($customVisitStatuses ?? [] as $visitStatus)
                        <tr>
                            <th scope="row">{{ $visitStatus->name }}</th>
                            <td><x-badge :tone="$visitStatus->counts_as === 'complete' ? 'success' : ($visitStatus->counts_as === 'cancelled' ? 'neutral' : 'warning')">{{ \App\Domain\Crm\SiteVisitStatuses::STATES[$visitStatus->counts_as] ?? ucfirst($visitStatus->counts_as) }}</x-badge></td>
                            <td>{{ (int) ($visitStatus->visits_count ?? 0) }}</td>
                            <td>
                                <div class="row">
                                    <a class="button" href="{{ route('workspace.site-visits.index', ['status' => $visitStatus->public_id]) }}">View visits</a>
                                    @if((int) ($visitStatus->visits_count ?? 0) === 0)
                                        <form method="post" action="{{ route('workspace.site-visit-statuses.destroy', $visitStatus->public_id) }}" data-submit-once data-confirm="Delete this site visit status?">
                                            @csrf @method('DELETE')
                                            <x-button>Delete</x-button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                    @if(collect($customVisitStatuses ?? [])->isEmpty())
                        <tr><td colspan="4">No custom site visit status yet. Use <strong>Add status</strong> to create one, for example “Measurement done” or “Client not available”.</td></tr>
                    @endif
                </tbody>
            </table>
        </div>
    </x-card>

    <x-card title="Site visit overview" description="Live breakdown of site visit appointments across your studio." class="client-directory">
        <div class="table-scroll" role="region" aria-label="Site visit overview" tabindex="0">
            <table>
                <thead><tr><th>Status</th><th>State</th><th>Visits</th><th>Actions</th></tr></thead>
                <tbody>
                    @foreach($siteVisitStatuses ?? [] as $visitStatus)
                        <tr>
                            <th scope="row">{{ $visitStatus['label'] }}</th>
                            <td><x-badge :tone="$visitStatus['tone']">{{ $visitStatus['label'] }}</x-badge></td>
                            <td>{{ $visitStatus['count'] }}</td>
                            <td>
                                <a class="button" href="{{ route('workspace.site-visits.index', ['state' => $visitStatus['state']]) }}">View visits</a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-card>

    <x-drawer id="add-visit-status" title="Add site visit status" :initial-open="$errors->has('visit_status_name') || $errors->has('counts_as')">
        <form id="visit-status-form" action="{{ route('workspace.site-visit-statuses.store') }}" method="post" class="stack" data-submit-once>
            @csrf
            <x-input name="visit_status_name" label="Status name" maxlength="64" placeholder="e.g. Measurement done" required />
            <label class="field">Counts as
                <select name="counts_as">
                    @foreach(\App\Domain\Crm\SiteVisitStatuses::STATES as $stateKey => $stateLabel)
                        <option value="{{ $stateKey }}" @selected(old('counts_as', 'complete') === $stateKey)>{{ $stateLabel }}</option>
                    @endforeach
                </select>
            </label>
            <p class="muted">“Counts as” decides how the visit is treated: Scheduled keeps it open on the calendar, Completed and Cancelled close it.</p>
        </form>
        <x-slot:footer><x-button type="button" data-dialog-close>Cancel</x-button><x-button primary form="visit-status-form">Save status</x-button></x-slot:footer>
    </x-drawer>

    <x-drawer id="add-lead-status" title="Add lead status" :initial-open="$errors->has('status_name') || $errors->has('stage')">
        <form id="lead-status-form" action="{{ route('workspace.leads.statuses.store') }}" method="post" class="stack" data-submit-once>
            @csrf<input type="hidden" name="from_statuses" value="1">
            <x-input name="status_name" label="Status name" maxlength="64" required />
            <label class="field">Pipeline stage<select name="stage"><option value="active">Active</option><option value="qualified">Qualified</option><option value="closed">Closed</option></select></label>
        </form>
        <x-slot:footer><x-button type="button" data-dialog-close>Cancel</x-button><x-button primary form="lead-status-form">Save status</x-button></x-slot:footer>
    </x-drawer>
@endcomponent
