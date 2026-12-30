$ErrorActionPreference = 'Stop'
$taskRoot = Split-Path $PSScriptRoot -Parent
$binary = Join-Path $taskRoot '.tools/mailpit/mailpit.exe'
if (!(Test-Path -LiteralPath $binary)) { throw 'Install the verified official Mailpit release first.' }
if (!(Get-NetTCPConnection -LocalPort 1025 -State Listen -ErrorAction SilentlyContinue)) {
    $mailProcess = Start-Process -FilePath $binary -WindowStyle Hidden -PassThru -ArgumentList @('--listen', '127.0.0.1:8025', '--smtp', '127.0.0.1:1025', '--allowed-hosts', '127.0.0.1,localhost', '--disable-version-check', '--max', '100', '--database', (Join-Path $taskRoot '.tools/mailpit/mail.db'))
    Set-Content (Join-Path $taskRoot '.tools/mailpit.pid') $mailProcess.Id
}
$envPath = Join-Path $taskRoot 'laravel/.env'
$configuration = Get-Content -LiteralPath $envPath -Raw
foreach ($setting in @(@('MAIL_MAILER','smtp'),@('MAIL_HOST','127.0.0.1'),@('MAIL_PORT','1025'))) {
    $configuration = [regex]::Replace($configuration, '(?m)^' + $setting[0] + '=.*$', $setting[0] + '=' + $setting[1])
}
Set-Content -LiteralPath $envPath -Value $configuration -Encoding ASCII
Write-Output 'Local SMTP configured on 127.0.0.1:1025; mailbox UI on 127.0.0.1:8025. Run the notifications queue worker for delivery.'
