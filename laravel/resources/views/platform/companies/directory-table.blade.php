<div class="table-scroll" role="region" aria-label="{{ $tableLabel }}" tabindex="0">
    <table class="directory-table company-directory-table">
        <thead>
            <tr>
                <th scope="col">Company / owner</th>
                <th scope="col">Email</th>
                <th scope="col">Plan</th>
                <th scope="col">Status</th>
                <th scope="col">Renewal / expiry</th>
                <th scope="col">Actions</th>
            </tr>
        </thead>
        <tbody>
            @php
                $canEditCompany = Gate::allows('manage', App\Domain\Tenancy\Models\Tenant::class);
            @endphp
            @forelse($companies as $company)
                @php
                    $state = $company->status === 'active' && $company->subscription_status === 'trial' && $company->ends_at && now()->lessThan($company->ends_at) ? 'trial' : $company->status;
                    $friendlyCompany = \App\Support\FriendlyUrl::ref($company->url_reference ?? null, $company->public_id, $company->name);
                    $initials = mb_strtoupper(collect(preg_split('/\s+/u', (string) $company->name, 3))->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode(''));
                @endphp
                <tr>
                    <th scope="row">
                        <div class="company-directory-identity">
                            <span class="avatar" aria-hidden="true">{{ $initials ?: 'CO' }}</span>
                            <div>
                                <strong>{{ $company->name }}</strong>
                                <small class="muted">{{ $company->contact_name ?? '—' }}</small>
                            </div>
                        </div>
                    </th>
                    <td><span class="company-email-cell">{{ $company->contact_email ?? '—' }}</span></td>
                    <td>{{ $company->plan_name ?? 'Unassigned' }}</td>
                    <td>
                        <x-badge :class="'company-status company-status-'.$state" :tone="$state === 'active' ? 'success' : 'neutral'">{{ ucfirst($state) }}</x-badge>
                    </td>
                    <td>{{ $company->ends_at ? \App\Support\DisplayTime::format($company->ends_at, 'd M Y') : '—' }}</td>
                    <td>
                        <div class="row company-directory-actions">
                            <a class="button" href="{{ route('platform.companies.show', $friendlyCompany) }}"><x-icon name="eye" />Open</a>
                            @if($canEditCompany)
                                <a class="button" href="{{ route('platform.companies.show', [$friendlyCompany, 'edit' => 1]) }}"><x-icon name="edit" />Edit</a>
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="6"><x-empty-state title="No companies found">{{ $emptyMessage }}</x-empty-state></td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
