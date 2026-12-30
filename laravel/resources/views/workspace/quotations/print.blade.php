{{-- The quotation alone: for the Chromium PDF with everything inside the page, or as a page to print when no PDF can be made. --}}
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $snapshot['number'] }}</title>
@if($inlineStyles ?? true)
<style>
@if(! empty($fontData))
@font-face{font-family:'Outfit Variable';src:url(data:font/woff2;base64,{{ $fontData }}) format('woff2');font-weight:100 900;font-style:normal}
@endif
@if($colors['custom'] ?? null):root{--theme-custom:{{ $colors['custom'] }}}@endif

@foreach(['paper-colors', 'quotation-a4', 'quotation-book', 'quotation-print'] as $sheet)
{!! preg_replace('/^@import .*$/m', '', \Illuminate\Support\Facades\File::get(resource_path('css/'.$sheet.'.css'))) !!}
@endforeach
</style>
@else
@vite('resources/css/quotation-print.css')
@if($colors['custom'] ?? null)<link rel="stylesheet" href="{{ route('workspace.appearance.theme-css', substr($colors['custom'], 1)) }}">@endif
@endif
</head>
<body data-panel="workspace">
@include('workspace.quotations.document')
</body>
</html>
