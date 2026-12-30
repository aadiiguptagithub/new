{{-- The invoice paper as one self-contained file for Chromium. Servers without it print pdf-portable. --}}
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{{ $paper['number'] }} · {{ $paper['brand']['name'] }}</title>
<style>
@if($fontData !== '')
@font-face{font-family:'Outfit Variable';src:url(data:font/woff2;base64,{{ $fontData }}) format('woff2');font-weight:100 900;font-style:normal}
@endif
{!! \Illuminate\Support\Facades\File::get(resource_path('css/paper-colors.css')) !!}
{!! \Illuminate\Support\Facades\File::get(resource_path('css/saas-invoice.css')) !!}
@page{size:A4 portrait;margin:0}
body{margin:0;background:#fff}
</style>
</head>
<body>
@include('platform.saas-invoices.paper')
</body>
</html>
