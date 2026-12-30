@props(['href', 'accent'])
<table role="presentation" cellspacing="0" cellpadding="0" style="margin:6px 0 22px;"><tr><td style="border-radius:8px;background:{{ $accent }};"><a href="{{ $href }}" style="display:inline-block;padding:13px 26px;font-size:15px;line-height:1.2;font-weight:600;color:#ffffff;text-decoration:none;border-radius:8px;">{{ $slot }}</a></td></tr></table>
