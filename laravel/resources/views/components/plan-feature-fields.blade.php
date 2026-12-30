@props(['version' => null, 'prefix' => null])
@php
    $flags = [
        'unlimited_leads' => 'Unlimited leads',
        'boq_pdf_only' => 'BOQ as PDF only',
        'personal_whatsapp' => 'Personal WhatsApp: linked numbers and quotations',
        'whatsapp_business_api' => 'WhatsApp Business API: chats, templates and campaigns',
        'site_visit' => 'Site visits',
        'conversion_api' => 'Conversion API (Meta / Google)',
        'mobile_app' => 'Mobile app',
        'web_access' => 'Web access',
        'custom_seats' => 'Custom team seats',
        'custom_storage' => 'Custom storage',
    ];
    $defaults = ['unlimited_leads' => true, 'web_access' => true];
    // These lines only describe the plan on its card. Nothing in the app is opened or closed by them.
    $cardOnly = ['mobile_app', 'web_access', 'custom_seats', 'custom_storage'];
    $level = old('automation_level', $version?->automation_level ?? 'none');
@endphp
<div class="field">
    @foreach($flags as $flag => $label)
        <input type="hidden" name="{{ $flag }}" value="0">
        <label><input type="checkbox" name="{{ $flag }}" value="1" @if($prefix) data-qe-flag="{{ $flag }}" @endif @checked(old($flag, $version?->{$flag} ?? ($defaults[$flag] ?? false)))> {{ $label }}@if(in_array($flag, $cardOnly, true)) <small class="muted">(only a line on the plan card)</small>@endif</label>
    @endforeach
    <small class="muted">“Custom” seats and storage only change the words on the card. The numbers above are what counts.</small>
</div>
<label class="field">
    <span>Lead auto-distribution</span>
    <select name="automation_level" @if($prefix) id="{{ $prefix }}-automation" @endif>
        @foreach(['none' => 'Not included', 'standard' => 'Standard', 'advanced' => 'Advanced'] as $value => $label)
            <option value="{{ $value }}" @selected($level === $value)>{{ $label }}</option>
        @endforeach
    </select>
</label>
