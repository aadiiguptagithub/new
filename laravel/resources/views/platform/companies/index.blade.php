@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Companies', 'description' => 'Create and manage customer studio workspaces that subscribe to your BOQ SaaS.', 'heroScreen' => 'tenants'])
    @slot('pageActions')
        <div class="row">
            @can('manage', App\Domain\Tenancy\Models\Tenant::class)
                <a class="button" href="{{ route('platform.companies.export', array_intersect_key($filters, array_flip(['search', 'status']))) }}"><x-icon name="download" />Export CSV</a>
                <x-button :primary="true" type="button" data-dialog-open="new-company"><x-icon name="add" />Add company</x-button>
            @endcan
        </div>
    @endslot

    @php
        $paidOrActiveCount = max(0, (int) $metrics->enabled - (int) $metrics->trials);
    @endphp
    <x-kpi-cards aria-label="Company directory metrics" :items="[
        ['label' => 'Total companies', 'value' => number_format((int) $metrics->total), 'note' => 'All registered workspaces', 'icon' => 'building'],
        ['label' => 'Active', 'value' => number_format($paidOrActiveCount), 'note' => 'Enabled customer accounts', 'icon' => 'shield'],
        ['label' => 'Trial', 'value' => number_format((int) $metrics->trials), 'note' => 'Active trial workspaces', 'icon' => 'calendar'],
        ['label' => 'Suspended', 'value' => number_format((int) $metrics->suspended), 'note' => 'Access restricted', 'icon' => 'close', 'tone' => (int) $metrics->suspended > 0 ? 'danger' : null],
    ]" />

    <section class="card">
        <header class="table-toolbar">
            <div>
                <h2>Company directory</h2>
                <p class="muted">Company owner, active plan, account status, and renewal dates.</p>
            </div>
        </header>
        <div class="preview-table-toolbar">
            <form class="company-directory-filter" method="get" action="{{ route('platform.companies.index') }}">
                <input type="search" name="search" value="{{ $filters['search'] ?? '' }}" maxlength="80" aria-label="Search company, owner or email" placeholder="Search company, owner, email…">
                <select name="status" aria-label="Company status">
                    @foreach(['' => 'All statuses', 'active' => 'Active', 'trial' => 'Trial', 'suspended' => 'Suspended'] as $value => $label)
                        <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <x-button>Search</x-button>
                <a class="button" href="{{ route('platform.companies.index') }}">Clear</a>
            </form>
        </div>
        @include('platform.companies.directory-table', ['tableLabel' => 'Company directory', 'emptyMessage' => 'Change your filters or add a new company workspace.'])
        <footer class="table-footer">{{ $companies->links('components.directory-pagination') }}</footer>
    </section>

    @can('manage', App\Domain\Tenancy\Models\Tenant::class)
        @include('platform.companies.onboarding')
    @endcan
@endcomponent
