@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Workspace access', 'description' => 'Your identity is verified and this account is protected.'])
    <div class="grid"><x-card title="Account protection"><div><span class="badge">Verified access</span></div><p>Your account has passed email verification and the required authentication checks.</p><a class="button" href="{{ route('platform.security') }}">Manage account security</a></x-card>
    {{-- This page is the home of staff without the company or subscription lists (Support): it points to their own work. --}}
    @can('support.manage')
        <x-card title="Your work"><p>Customer support tickets from every company are answered here.</p><a class="button button-primary" href="{{ route('platform.tickets.index') }}">Open support tickets</a></x-card>
    @else
        <x-card title="Your work"><x-empty-state title="No module is assigned to your role yet">Ask the SaaS owner to give your account access to the work you need.</x-empty-state></x-card>
    @endcan
    </div>
@endcomponent
