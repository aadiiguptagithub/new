@use('App\Support\DisplayTime')
@php
    $kpiItems = [
        ['label' => 'Total enquiries', 'value' => number_format($kpis['total']), 'note' => 'Sent from the website forms', 'icon' => 'globe'],
        ['label' => 'New', 'value' => number_format($kpis['new']), 'note' => 'Waiting for the first call', 'icon' => 'bell'],
        ['label' => 'Contacted', 'value' => number_format($kpis['contacted']), 'note' => 'Follow-up in progress', 'icon' => 'phone'],
        ['label' => 'Last 7 days', 'value' => number_format($kpis['recent']), 'note' => 'Enquiries this week', 'icon' => 'calendar'],
    ];
    $sources = ['demo' => 'Demo / contact form', 'quote' => 'Quote form'];
    // Saving a status brings the admin back to the same search, filter and page.
    $returnTo = array_filter([
        'q' => $filters['q'] ?? null,
        'status' => $filters['status'] ?? null,
        'page' => $leads->currentPage() > 1 ? $leads->currentPage() : null,
    ], fn ($value) => filled($value));
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Website leads', 'description' => 'People who filled the contact or quote form on the public website.'])
    @slot('pageActions')
        <a class="button" href="{{ route('website.home') }}" target="_blank" rel="noopener noreferrer"><x-icon name="external" />Open website</a>
    @endslot

    <x-kpi-cards aria-label="Website lead summary" :items="$kpiItems" />

    <section class="card">
        <header class="table-toolbar">
            <div>
                <h2>Enquiries</h2>
                <p class="muted">Newest first. Change the status after you call the person.</p>
            </div>
        </header>

        <form class="preview-table-toolbar platform-filter-fields" method="get" action="{{ route('platform.website-leads.index') }}">
            <x-input name="q" label="Search" placeholder="Name, phone or email…" :value="$filters['q'] ?? ''" maxlength="80" />
            <label class="field">
                <span>Status</span>
                <select name="status">
                    <option value="">All statuses</option>
                    @foreach($statuses as $value => $label)
                        <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <x-button>Filter leads</x-button>
            <a class="button" href="{{ route('platform.website-leads.index') }}">Clear</a>
        </form>

        <div class="table-scroll" role="region" aria-label="Website leads" tabindex="0">
            <table class="directory-table table-wide">
                <thead>
                    <tr>
                        <th scope="col">Name</th>
                        <th scope="col">Contact</th>
                        <th scope="col">Interested in / business</th>
                        <th scope="col">Came from</th>
                        <th scope="col">Received</th>
                        <th scope="col">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($leads as $lead)
                        @php
                            $tone = match ($lead->status) {
                                'new' => 'warning',
                                'contacted' => 'success',
                                default => 'neutral',
                            };
                        @endphp
                        <tr>
                            <th scope="row"><strong>{{ $lead->name }}</strong></th>
                            <td>
                                <a href="tel:{{ preg_replace('/[^0-9+]/', '', $lead->phone) }}">{{ $lead->phone }}</a>
                                @if($lead->email)<div class="muted"><a href="mailto:{{ $lead->email }}">{{ $lead->email }}</a></div>@endif
                            </td>
                            <td>
                                @if($lead->interest)<strong>{{ $lead->interest }}</strong><div class="muted">{{ $lead->industry ?: '—' }}</div>@else{{ $lead->industry ?: '—' }}@endif
                                @if($lead->team_size)<div class="muted">{{ $lead->team_size }}</div>@endif
                            </td>
                            <td>
                                {{ $sources[$lead->source] ?? ucfirst($lead->source) }}
                                @if($lead->page)<div class="muted">{{ ucfirst($lead->page) }} page</div>@endif
                            </td>
                            <td>{{ DisplayTime::format($lead->created_at, 'd M Y, g:i a', true) }}</td>
                            <td>
                                <form method="post" class="row website-lead-status" action="{{ route('platform.website-leads.update', $lead->public_id) }}" data-submit-once>
                                    @csrf
                                    @method('PATCH')
                                    @foreach($returnTo as $key => $value)
                                        <input type="hidden" name="return_{{ $key }}" value="{{ $value }}">
                                    @endforeach
                                    <x-badge :tone="$tone">{{ $statuses[$lead->status] ?? ucfirst($lead->status) }}</x-badge>
                                    <select name="status" aria-label="Change status for {{ $lead->name }}">
                                        @foreach($statuses as $value => $label)
                                            <option value="{{ $value }}" @selected($lead->status === $value)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    <x-button>Save</x-button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6"><x-empty-state :title="filled($filters['q'] ?? null) || filled($filters['status'] ?? null) ? 'No leads match your filters' : 'No website leads yet'">Enquiries appear here as soon as someone submits the contact or quote form on the website.</x-empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <footer class="table-footer">{{ $leads->links('components.directory-pagination') }}</footer>
    </section>
@endcomponent
