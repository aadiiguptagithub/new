{{-- Shown when the running plan has no WhatsApp: which paid plans have it, and the way to them. --}}
@php($plans = App\Domain\WhatsApp\WhatsAppModule::plansOnSale())
<div class="wa-warning wa-plan-notice">
    <x-icon name="shield" />
    <div>
        <strong>WhatsApp is not in your plan</strong>
        <p>@if($plans !== [])Included in {{ Arr::join($plans, ', ', ' and ') }}. @endif Saved chats and reports stay readable.@cannot(App\Domain\Identity\Permission::ManageCompany->value) Ask the owner of your workspace to upgrade.@endcannot</p>
    </div>
    @can(App\Domain\Identity\Permission::ManageCompany->value)
        <x-wa.button variant="primary" size="sm" :href="route('workspace.account.billing')">See plans</x-wa.button>
    @endcan
</div>
