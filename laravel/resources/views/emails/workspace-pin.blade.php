<x-mail-page :title="$changed ? 'Your workspace PIN has changed' : 'Your workspace PIN'" :brand="$brand" :preheader="'For signing in to '.$brand['name']">
    <p style="margin:0 0 18px;">
        @if($changed)
            The PIN for {{ $brand['name'] }} was changed. The old PIN no longer works. Use this one the next time you are asked for it:
        @else
            Sign in to {{ $brand['name'] }} with your email and password. When the page asks for the workspace PIN, enter this one:
        @endif
    </p>
    <p style="margin:0 0 20px;padding:16px;background:#f6f7fa;border:1px solid #e2e8f0;border-top:3px solid {{ $brand['accent'] }};border-radius:10px;text-align:center;font-size:32px;font-weight:700;letter-spacing:0.3em;color:{{ $brand['accent'] }};font-family:'SFMono-Regular',Consolas,Menlo,monospace;">{{ $workspacePin }}</p>
    <x-mail-button :href="$loginUrl" :accent="$brand['accent']">Sign in to workspace</x-mail-button>
    <p style="margin:0;font-size:13px;color:#667085;">You are asked for this PIN once on every new device, and signing in there signs out your previous device. Do not share it with anyone outside your company.</p>
</x-mail-page>
