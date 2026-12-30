@props(['activeWorkspace' => null])
{{-- The plan of the studio has ended, is about to end or is on hold: said on every page, to everyone it concerns. --}}
@if($activeWorkspace !== null && request()->attributes->get('membership') !== null)
    @php
        // Only the owner can open Plan & Billing (MembershipPolicy::purchaseSubscription).
        $canRenewPlan = ($activeWorkspace->role ?? '') === 'owner';
        $planNotice = app(App\Domain\Billing\PlanNotice::class)->current($canRenewPlan);
    @endphp
    @if($planNotice !== null)
        <div @class(['plan-notice', 'is-'.$planNotice['tone']]) role="status" data-plan-notice>
            <x-icon name="warning" />
            <p><strong>{{ $planNotice['title'] }}.</strong> <span>{{ $planNotice['text'] }}</span></p>
            @if($canRenewPlan && ! request()->routeIs('workspace.account.billing', 'workspace.billing.index'))
                <a class="button" href="{{ route('workspace.account.billing') }}">Plan &amp; Billing</a>
            @endif
        </div>
    @endif
@endif
