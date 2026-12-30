@props(['earliest' => 'now'])
@inject('workspaceSettings', 'App\Domain\Crm\WorkspaceSettings')
{{-- A date and time field shown as a calendar with the studio's office-time slots (resources/js/modules/date-time-picker.js).
     earliest: "now" = no time that has passed, "today" = no day that has passed. Without JavaScript it stays a normal field. --}}
@php
    $office = $workspaceSettings->officeHours();
@endphp
<input type="datetime-local" data-dtp-earliest="{{ $earliest }}"
    data-dtp-opens="{{ $office->opens }}" data-dtp-closes="{{ $office->closes }}" {{ $attributes }}>
