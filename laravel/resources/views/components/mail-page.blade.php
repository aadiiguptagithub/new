{{-- The page of every email. Mail programs read only tables with styles written on them, and no pictures inside the page. --}}
@props(['title', 'brand' => null, 'preheader' => null])
@php($brand ??= \App\Support\MailPage::brand())
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>{{ $title }}</title>
</head>
<body style="margin:0;padding:0;background:#eef1f5;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;color:#0f172a;">
@if($preheader)<div data-preheader style="display:none;max-height:0;overflow:hidden;opacity:0;">{{ \Illuminate\Support\Str::limit($preheader, 110) }}</div>@endif
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#eef1f5;">
    <tr>
        <td align="center" style="padding:28px 12px;">
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:580px;background:#ffffff;border-radius:10px;overflow:hidden;">
                <tr>
                    <td style="padding:22px 32px 20px;border-top:5px solid {{ $brand['accent'] }};border-bottom:1px solid #e8ebf0;font-size:19px;line-height:1.3;font-weight:700;color:#0f172a;">
                        @if($brand['logo'])<img src="{{ $brand['logo'] }}" alt="{{ $brand['name'] }}" height="42" style="display:block;height:42px;width:auto;max-width:240px;border:0;font-size:19px;font-weight:700;color:#0f172a;">@else{{ $brand['name'] }}@endif
                    </td>
                </tr>
                <tr>
                    <td style="padding:28px 32px 30px;font-size:15px;line-height:1.65;color:#475467;">
                        <h1 style="margin:0 0 14px;font-size:22px;line-height:1.35;font-weight:700;color:#0f172a;">{{ $title }}</h1>
                        {{ $slot }}
                    </td>
                </tr>
                <tr>
                    <td style="padding:20px 32px 22px;background:{{ $brand['deep'] }};font-size:12px;line-height:1.7;color:#dbe1ea;">
                        <strong style="font-size:13px;color:#ffffff;">{{ $brand['name'] }}</strong>
                        @foreach($brand['lines'] as $line)<br>{{ $line }}@endforeach
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
