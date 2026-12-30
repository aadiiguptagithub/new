{{-- Empty until a card or a table line is opened: loadDrawerFragment() brings in the rows of that one. --}}
<x-drawer id="dashboard-popup" title="Details" description=" " class="wd wd-popup"><div class="wd-popup-fragment" data-drawer-fragment></div></x-drawer>
{{-- Opens over a popup, from the call icon of a line. --}}
@include('workspace.leads.call-drawer')
@if($access->seesAllVisits())
    <x-drawer id="dashboard-visits" title="Site Visits — Full Live Control Panel" description="Filter by team member and status to inspect live Check-in, Reached, Check-out timings, and Report submissions." class="wd wd-popup wd-popup-wide"><div class="wd-popup-fragment" data-drawer-fragment></div></x-drawer>
@endif
