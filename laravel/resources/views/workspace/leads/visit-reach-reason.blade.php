@use('App\Domain\Crm\SiteVisitWorkflow')
{{-- Reached Site far from the site pin asks the visitor why. The pin travels with the form so the phone can check before sending. --}}
<input
    type="hidden"
    name="reach_reason"
    value=""
    data-sv-reach-reason
    @if(is_numeric($task->location_lat ?? null) && is_numeric($task->location_lng ?? null))
        data-site-lat="{{ $task->location_lat }}"
        data-site-lng="{{ $task->location_lng }}"
    @endif
    data-far-limit="{{ SiteVisitWorkflow::FAR_FROM_SITE_METERS }}"
    data-far-allowance="{{ SiteVisitWorkflow::GPS_ERROR_ALLOWANCE_METERS }}"
    data-rough-limit="{{ SiteVisitWorkflow::ROUGH_GPS_METERS }}"
    @if($errors->has('reach_reason')) data-ask="1" @endif
>
