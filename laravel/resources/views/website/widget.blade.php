<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $form->title }} · {{ $studioName }}</title>
    <link rel="icon" href="{{ asset('favicon.png') }}">
    @unless(app(Illuminate\Foundation\Vite::class)->isRunningHot())
        <link rel="preload" href="{{ Vite::asset('node_modules/@fontsource-variable/outfit/files/outfit-latin-wght-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
    @endunless
    @vite(['resources/css/widget.css', 'resources/js/widget.js'])
    @if($hasCustomPalette)
        <link rel="stylesheet" href="{{ route('public.widget.palette-css', $friendlyForm) }}">
    @endif
</head>
<body class="pw-page-body">
    <x-widget-shell
        :$widget
        tag="main"
        data-widget-type="{{ $widget['steps'] === [] ? 'single' : 'wizard' }}"
        data-widget-theme="{{ $form->theme }}"
        data-widget-accent="{{ $appearance['accent'] ?? 'orange' }}"
        data-widget-layout="{{ $appearance['layout'] ?? 'card' }}"
    >
        @if(request()->query('submitted') === '1')
            <div class="pw-thanks" role="status" tabindex="-1">
                <span class="pw-thanks-mark" aria-hidden="true"></span>
                <p class="pw-success-note">{{ $appearance['success'] ?? 'Thank you. Your enquiry has been received.' }}</p>
                <a href="{{ route('public.widget.show', $friendlyForm) }}">Send another enquiry</a>
            </div>
        @else
            @if(($formErrors ?? []) !== [])
                <div class="pw-error-note" role="alert" tabindex="-1" data-widget-errors>
                    <strong>Your enquiry was not sent. Please correct this and submit again:</strong>
                    <ul>@foreach($formErrors as $formError)<li>{{ $formError }}</li>@endforeach</ul>
                </div>
            @endif

            <x-widget-fields :$widget :typed="$typed ?? []" :refused="$refused ?? []" method="post" action="{{ route('public.widget.submit', $form->public_id) }}" data-widget-hosted-form>
                <input type="hidden" name="request_key" value="{{ $requestKey }}">
                <input type="hidden" name="page_url" value="{{ request()->query('page_url', '') }}" data-widget-page-url>
                <input type="hidden" name="page_title" value="" data-widget-page-title>
                <input type="hidden" name="landing_page" value="" data-widget-landing-page>
                <input type="hidden" name="referrer" value="" data-widget-referrer>
                @foreach(['utm_source', 'utm_medium', 'utm_campaign', 'utm_id', 'utm_term', 'utm_content', 'gclid', 'gbraid', 'wbraid', 'dclid', 'msclkid', 'ttclid', 'li_fat_id', 'gad_source', 'gad_campaignid', 'campaign_id', 'campaignid', 'campaign_name', 'ad_group_id', 'adgroupid', 'adgroupname', 'ad_set_id', 'adset_id', 'adsetid', 'ad_set_name', 'adset_name', 'ad_id', 'ad_name', 'creative', 'keyword', 'term', 'matchtype', 'network', 'device', 'devicemodel', 'target', 'placement', 'site_source_name', 'extension', 'fbclid', 'fbc', 'fbp'] as $attrKey)
                    <input type="hidden" name="attribution[{{ $attrKey }}]" value="{{ request()->query($attrKey, '') }}" data-widget-attr="{{ $attrKey }}">
                @endforeach
                <input type="text" name="website_url" value="" tabindex="-1" autocomplete="off" aria-hidden="true" hidden>
            </x-widget-fields>
        @endif
    </x-widget-shell>
</body>
</html>
