@props(['member', 'query'])
{{-- A co-worker's name in a table. The whole line opens what they did in the period. --}}
@if($member === null)
    {{ $slot }}
@else
    <button type="button" class="wd-open" data-dialog-open="dashboard-popup" data-drawer-title="{{ trim((string) $slot) }} — Individual Activity"
        data-drawer-note="Recent calls, site visits, and follow-up actions of this team member." data-drawer-url="{{ route('workspace.dashboard.member', ['member' => $member] + $query) }}">{{ $slot }}<x-icon name="forward" /></button>
@endif
