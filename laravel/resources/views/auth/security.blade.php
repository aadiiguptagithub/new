@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => 'Account security',
    'description' => 'Review your signed-in account and manage active browser sessions.',
])
    @slot('pageActions')
        @if($panel->value === 'workspace' && session('onboarding_active'))
            @php($onboardingPlan = session()->pull('onboarding_plan'))
            @php(session()->forget('onboarding_active'))
            <a class="button button-primary" href="{{ route('workspace.profile.show', array_filter(['welcome' => 1, 'plan' => is_string($onboardingPlan) ? $onboardingPlan : null])) }}">Continue to studio profile</a>
        @else
            <a class="button button-primary" href="{{ $panel->value === 'workspace' && is_string(session('website_checkout_plan')) ? route('workspace.billing.index', ['from' => 'website', 'plan' => session('website_checkout_plan')]) : route($panel->value.'.home') }}">{{ $panel->value === 'platform' ? 'Back to dashboard' : 'Continue to workspace' }}</a>
        @endif
    @endslot

    <x-card title="Account & active sessions" description="Review your sign-in identity and manage browser sessions.">
        <div class="stack">
            <div class="ab-account-summary">
                <span class="avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($account->name, 0, 1)) }}</span>
                <div>
                    <strong>{{ $account->name }}</strong>
                    <small class="muted">{{ $account->email }}</small>
                </div>
                <x-badge tone="success">Active</x-badge>
            </div>

            @if($panel->value === 'platform')
                <div class="admin-device-title">
                    <strong>Active sessions</strong>
                    <span>{{ $devices->count() }} of {{ \App\Domain\Identity\Actions\PlatformSessions::LIMIT }} in use</span>
                </div>
                @include('auth.devices', ['choosing' => false])
                <p class="muted">Sessions expire after {{ $panel->idleTimeoutMinutes() }} minutes of inactivity or 8 hours from sign-in.</p>
            @endif

            <div class="ab-session-box">
                <strong>Sign out all active devices</strong>
                <p class="muted">Revoking sessions signs this account out on every browser and device connected to {{ $panel->label() }}.</p>
                <form method="post" action="{{ \App\Http\PanelResolver::path(request(), '/security/sessions') }}" class="stack" data-submit-once>
                    @csrf
                    @method('DELETE')
                    @if($panel->value === 'platform' && (int) session('password_confirmed_at') < now()->subMinutes(5)->timestamp)
                        <a class="button" href="{{ route('platform.password.confirm') }}">Confirm password to revoke sessions</a>
                    @elseif($panel->value === 'platform')
                        <div>
                            <x-session-confirm id="revoke-all-sessions" action="Revoke all sessions" title="Sign out everywhere?" confirm="Confirm sign out">
                                You will be signed out on every device, including this one. You’ll need to sign in again to access SaaS Admin.
                            </x-session-confirm>
                        </div>
                    @else
                        <x-admin-password-confirm id="revoke-sessions-password" label="Current password to revoke all sessions" compact />
                        <div>
                            <x-button type="submit">Revoke all sessions</x-button>
                        </div>
                    @endif
                </form>
            </div>
        </div>
    </x-card>
@endcomponent
