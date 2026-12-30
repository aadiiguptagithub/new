{{-- The call panel of a page: empty until a call icon is pressed. Whoever works on leads logs the call of the lead there, the BOQ team
     and the site visit team their own short one. --}}
@if(Gate::allows(\App\Domain\Identity\Permission::EditLeads->value) || app(\App\Domain\Crm\TeamCalls::class)->has(request()->attributes->get('membership')))
    <x-drawer id="log-call-drawer" title="Log call" description="Record call status, next follow-up, and remark." class="call-outcome-drawer lead-form-drawer">
        <div class="stack" data-drawer-fragment><p class="muted" role="status">Loading call workspace…</p></div>
    </x-drawer>
@endif
