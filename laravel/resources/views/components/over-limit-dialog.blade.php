@props(['activeWorkspace' => null])
{{-- Only the owner can choose a plan, so only the owner is asked. When it opens is decided by the server, once a day. --}}
@if($activeWorkspace !== null && request()->attributes->get('membership') !== null && ($activeWorkspace->role ?? '') === 'owner' && ($overLimit = app(App\Domain\Retention\FreeLimitCountdown::class)->current()) !== null)
    <dialog class="confirm-dialog confirm-dialog-wide" data-over-limit="{{ route('workspace.billing.over-limit') }}" aria-labelledby="over-limit-title">
        <div class="drawer-heading">
            <h2 id="over-limit-title">{{ $overLimit->deletes_on === null ? 'Choose a plan to go on' : 'Old data will be deleted on '.$overLimit->deletes_on }}</h2>
            <x-button type="button" class="button-icon" data-dialog-close aria-label="Close"><x-icon name="close" /></x-button>
        </div>
        <div class="drawer-body stack">
            <p>Your studio has no paid plan now and keeps more than the Free plan allows: <strong>{{ $overLimit->data }}</strong>.</p>
            @if($overLimit->deletes_on === null)
                <p>Nothing is deleted. Choose a plan to add new work again.</p>
            @else
                <p>On {{ $overLimit->deletes_on }} this will be deleted and cannot be brought back: {{ $overLimit->to_delete }}. Choose a plan before that day to keep everything.</p>
            @endif
        </div>
        <div class="drawer-footer">
            <x-button type="button" data-dialog-close>Later</x-button>
            <a class="button" data-no-soft-nav href="{{ route('workspace.billing.data') }}">Download my data</a>
            <a class="button button-primary" data-no-soft-nav href="{{ route('workspace.account.billing') }}">Choose a plan</a>
        </div>
    </dialog>
@endif
