@php
    $plans = $plans ?? collect();
    $announcementKpis = $announcementKpis ?? ['total' => $announcements->total(), 'live' => 0, 'drafts' => 0, 'scheduled' => 0];
    $announcementKpiItems = [
        ['label' => 'All announcements', 'value' => number_format((int) $announcementKpis['total']), 'note' => 'Customer notices & schedules', 'icon' => 'bell'],
        ['label' => 'Currently live', 'value' => number_format((int) $announcementKpis['live']), 'note' => 'Active notices visible in workspaces', 'icon' => 'check'],
        ['label' => 'Scheduled', 'value' => number_format((int) $announcementKpis['scheduled']), 'note' => 'Published, start on a later date', 'icon' => 'calendar'],
        ['label' => 'Drafts', 'value' => number_format((int) $announcementKpis['drafts']), 'note' => 'Unpublished customer notices', 'icon' => 'file'],
    ];
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Announcements', 'description' => 'Publish dated notices for selected company workspaces.'])
    @slot('pageActions')
        <x-button :primary="true" type="button" data-dialog-open="announcement-new">New announcement</x-button>
    @endslot
    <x-kpi-cards aria-label="Announcements summary" :items="$announcementKpiItems" />
    @if($errors->has('admin_password') && in_array(old('form'), ['announcement-change', 'announcement-delete'], true))
        <div class="notice notice-error" role="alert">{{ $errors->first('admin_password') }}</div>
    @endif
    <section class="card">
        <header class="table-toolbar"><div><h2>Platform announcements</h2><p class="muted">Service updates, product notices and customer messages.</p></div></header>
        <div class="table-scroll" role="region" aria-label="Platform announcements" tabindex="0">
            <table class="directory-table announcement-table">
                <thead><tr><th scope="col">Title</th><th scope="col">Audience</th><th scope="col">Dates (UTC)</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
                <tbody>
                    @forelse($announcements as $notice)
                        @php
                            $status = match (true) {
                                $notice->withdrawn_at !== null => 'Withdrawn',
                                $notice->published_at === null => 'Draft',
                                now()->greaterThanOrEqualTo($notice->ends_at) => 'Expired',
                                now()->lessThan($notice->starts_at) => 'Scheduled',
                                default => 'Published',
                            };
                            $audienceParts = [];
                            $audienceParts[] = $notice->company ?? 'All companies';
                            if (! empty($notice->plan_name) || ! empty($notice->plan_code)) {
                                $audienceParts[] = 'Plan: '.($notice->plan_name ?? $notice->plan_code);
                            }
                            if (! empty($notice->target_subscription_status)) {
                                $audienceParts[] = 'Status: '.ucfirst((string) $notice->target_subscription_status);
                            }
                        @endphp
                        <tr>
                            <th scope="row"><details><summary>{{ $notice->title }}</summary><p class="muted">{{ $notice->message }}</p></details></th>
                            <td>{{ implode(' · ', $audienceParts) }}</td>
                            <td>{{ \Illuminate\Support\Carbon::parse($notice->starts_at)->format('d M Y') }} to {{ \Illuminate\Support\Carbon::parse($notice->ends_at)->format('d M Y') }}</td>
                            <td><x-badge :tone="$status === 'Published' ? 'success' : 'neutral'">{{ $status }}</x-badge></td>
                            <td>
                                <div class="notice-actions">
                                    @if(!$notice->withdrawn_at && ($notice->published_at || now()->lessThan($notice->ends_at)))
                                        <details class="notice-confirm"><summary class="button">{{ $notice->published_at ? 'Withdraw' : 'Publish' }}</summary>
                                        <form method="post" class="stack" action="{{ route('platform.announcements.change', $notice->public_id) }}" data-submit-once>
                                            <x-plan-mutation-fields form="announcement-change" />
                                            <input type="hidden" name="action" value="{{ $notice->published_at ? 'withdraw' : 'publish' }}">
                                            @if(app(\App\Domain\Platform\Actions\PlatformSettings::class)->requiresPlatformPassword() && (int) session('password_confirmed_at') < now()->subMinutes(5)->timestamp)
                                                <label>Admin password to {{ $notice->published_at ? 'withdraw' : 'publish' }}<input type="password" name="admin_password" autocomplete="current-password" required></label>
                                            @endif
                                            <x-button>Confirm {{ $notice->published_at ? 'Withdraw' : 'Publish' }}</x-button>
                                        </form></details>
                                    @endif
                                    @if($status === 'Draft')
                                        <x-button type="button" data-dialog-open="announcement-edit-{{ $notice->public_id }}">Edit</x-button>
                                        <details class="notice-confirm notice-danger"><summary class="button">Delete</summary>
                                        <form method="post" action="{{ route('platform.announcements.destroy', $notice->public_id) }}" data-submit-once data-confirm="Delete this announcement draft? This cannot be undone.">
                                            @method('DELETE')
                                            <x-plan-mutation-fields form="announcement-delete" />
                                            @if(app(\App\Domain\Platform\Actions\PlatformSettings::class)->requiresPlatformPassword() && (int) session('password_confirmed_at') < now()->subMinutes(5)->timestamp)
                                                <label>Admin password to delete<input type="password" name="admin_password" autocomplete="current-password" required></label>
                                            @endif
                                            <x-button>Confirm Delete</x-button>
                                        </form></details>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5"><x-empty-state title="No announcements">Create a draft to share a notice with company workspaces.</x-empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <footer class="table-footer">{{ $announcements->links('components.directory-pagination') }}</footer>
    </section>
    @foreach($announcements as $notice)
        @if($notice->published_at === null && $notice->withdrawn_at === null)
            @php
                $editFormId = 'announcement-edit-form-'.$notice->public_id;
                $editHasErrors = $errors->any() && old('form') === $editFormId;
            @endphp
            <x-drawer :id="'announcement-edit-'.$notice->public_id" :title="'Edit draft: '.$notice->title" :initial-open="$editHasErrors" icon-close>
                <form id="{{ $editFormId }}" method="post" class="stack" action="{{ route('platform.announcements.update', $notice->public_id) }}" data-submit-once>
                    @method('PATCH')
                    <x-plan-mutation-fields :form="$editFormId" />
                    @if($editHasErrors)
                        <div class="notice notice-error" role="alert">{{ $errors->first() }}</div>
                    @endif
                    <x-input :id="'announcement-edit-title-'.$notice->public_id" name="title" label="Title" :value="$editHasErrors ? old('title', $notice->title) : $notice->title" required maxlength="140" />
                    <label class="field">Message<textarea name="message" required maxlength="4000">{{ $editHasErrors ? old('message', $notice->message) : $notice->message }}</textarea></label>
                    <label class="field">Company audience
                        <select name="tenant">
                            <option value="">All active companies</option>
                            @foreach($companies as $company)
                                <option value="{{ $company->public_id }}" @selected(($notice->company_public_id ?? '') === $company->public_id)>{{ $company->name }}</option>
                            @endforeach
                            {{-- The list above is only the first companies: keep this draft's own company selected. --}}
                            @if(! empty($notice->company_public_id) && ! $companies->contains('public_id', $notice->company_public_id))
                                <option value="{{ $notice->company_public_id }}" selected>{{ $notice->company }}</option>
                            @endif
                        </select>
                    </label>
                    <div class="form-grid">
                        <label class="field">Target plan (optional)
                            <select name="plan">
                                <option value="">All subscription plans</option>
                                @foreach($plans as $planOption)
                                    <option value="{{ $planOption->public_id }}" @selected(($notice->plan_public_id ?? '') === $planOption->public_id)>{{ $planOption->name ?? $planOption->code }}</option>
                                @endforeach
                                @if(! empty($notice->plan_public_id) && ! $plans->contains('public_id', $notice->plan_public_id))
                                    <option value="{{ $notice->plan_public_id }}" selected>{{ $notice->plan_name ?? $notice->plan_code }}</option>
                                @endif
                            </select>
                        </label>
                        <label class="field">Subscription status (optional)
                            <select name="subscription_status">
                                <option value="">Any status</option>
                                @foreach(['trial' => 'Trial only', 'active' => 'Active paid only', 'grace' => 'Grace period only'] as $stVal => $stLabel)
                                    <option value="{{ $stVal }}" @selected(($notice->target_subscription_status ?? '') === $stVal)>{{ $stLabel }}</option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                    <div class="form-grid">
                        <x-input name="starts_on" label="Start date (UTC)" type="date" :value="\Illuminate\Support\Carbon::parse($notice->starts_at)->toDateString()" required />
                        <x-input name="ends_on" label="First hidden date (UTC)" type="date" :value="\Illuminate\Support\Carbon::parse($notice->ends_at)->toDateString()" required />
                    </div>
                    <x-admin-password-confirm :id="'announcement-edit-pass-'.$notice->public_id" compact />
                </form>
                <x-slot:footer><x-button type="button" data-dialog-close>Cancel</x-button><x-button primary :form="$editFormId">Update draft</x-button></x-slot:footer>
            </x-drawer>
        @endif
    @endforeach
    <x-drawer id="announcement-new" title="New announcement" :initial-open="$errors->any() && old('form') === 'announcement-new'" icon-close>
        <form id="platform-announcement-form" method="post" class="stack" action="{{ route('platform.announcements.store') }}" data-submit-once>
            <x-plan-mutation-fields form="announcement-new" />
            @if($errors->any() && old('form') === 'announcement-new')
                <div class="notice notice-error" role="alert">{{ $errors->first() }}</div>
            @endif
            <x-input name="title" label="Title" required maxlength="140" />
            <label class="field">Message<textarea name="message" required maxlength="4000">{{ old('message') }}</textarea></label>
            <div class="field">
                <label for="announcement-tenant-select">Company audience</label>
                <input type="search" aria-label="Search audience company" placeholder="Search active company…" data-company-picker-input data-picker-url="{{ route('platform.api.companies.picker', ['scope' => 'all']) }}" data-picker-target="announcement-tenant-select" autocomplete="off">
                <select id="announcement-tenant-select" name="tenant"><option value="">All active companies</option>@foreach($companies as $company)<option value="{{ $company->public_id }}" @selected(old('tenant') === $company->public_id)>{{ $company->name }}</option>@endforeach</select>
            </div>
            <div class="form-grid">
                <label class="field">Target plan (optional)
                    <select name="plan">
                        <option value="">All subscription plans</option>
                        @foreach($plans as $planOption)
                            <option value="{{ $planOption->public_id }}" @selected(old('plan') === $planOption->public_id)>{{ $planOption->name ?? $planOption->code }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="field">Subscription status (optional)
                    <select name="subscription_status">
                        <option value="">Any status</option>
                        @foreach(['trial' => 'Trial only', 'active' => 'Active paid only', 'grace' => 'Grace period only'] as $stVal => $stLabel)
                            <option value="{{ $stVal }}" @selected(old('subscription_status') === $stVal)>{{ $stLabel }}</option>
                        @endforeach
                    </select>
                </label>
            </div>
            <div class="form-grid"><x-input name="starts_on" label="Start date (UTC)" type="date" required /><x-input name="ends_on" label="First hidden date (UTC)" type="date" required /></div>
            <x-admin-password-confirm id="announcement-new-admin-password" compact />
        </form>
        <x-slot:footer><x-button type="button" data-dialog-close>Cancel</x-button><x-button primary form="platform-announcement-form">Save draft</x-button></x-slot:footer>
    </x-drawer>
@endcomponent
