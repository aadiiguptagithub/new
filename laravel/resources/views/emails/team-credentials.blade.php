<x-mail-page :title="'Welcome to '.$brand['name']" :brand="$brand" preheader="Your workspace account is ready.">
    <p style="margin:0 0 16px;">Hi {{ $memberName }},</p>
    <p style="margin:0 0 18px;">Your workspace account is ready. Use the login URL, credentials, and private workspace token below to sign in on your device:</p>
    <x-mail-rows :rows="[['Login URL', $loginUrl], ['Email ID', $email], ['Password', $password], ['Workspace PIN', $workspaceToken]]" />
    <x-mail-button :href="$loginUrl" :accent="$brand['accent']">Sign in to workspace</x-mail-button>
    <p style="margin:0;font-size:13px;color:#667085;">Security note: Signing in on a new device requires your 4-digit Workspace PIN and automatically logs out your previous device session. Keep these credentials private.</p>
</x-mail-page>
