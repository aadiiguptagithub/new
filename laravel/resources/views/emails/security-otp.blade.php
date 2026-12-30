<x-mail-page :title="$heading" :brand="$brand" :preheader="'Your code expires in '.$minutes.' minutes.'">
    <p style="margin:0 0 16px;">Hi {{ $name }},</p>
    <p style="margin:0 0 20px;">Use the 6-digit verification code below to continue. This code expires in <strong>{{ $minutes }} minutes</strong> and can only be used once.</p>
    <div style="margin:0 0 22px;padding:18px;background:#f6f7fa;border:1px solid #e2e8f0;border-top:3px solid {{ $brand['accent'] }};border-radius:10px;text-align:center;">
        <span style="font-size:32px;font-weight:700;letter-spacing:10px;color:{{ $brand['accent'] }};font-family:'SFMono-Regular',Consolas,'Liberation Mono',Menlo,monospace;">{{ $code }}</span>
    </div>
    <p style="margin:0;font-size:13px;color:#667085;">If you did not request this code, please ignore this email and consider changing your password.</p>
</x-mail-page>
