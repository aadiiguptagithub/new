$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$taskRoot = Split-Path $PSScriptRoot -Parent
$mailRoot = Join-Path $taskRoot '.tools/mailpit'
New-Item -ItemType Directory -Force $mailRoot | Out-Null
$release = Invoke-RestMethod 'https://api.github.com/repos/axllent/mailpit/releases/latest' -Headers @{'User-Agent'='Atelier-BOQ-setup'}
$asset = $release.assets | Where-Object name -eq 'mailpit-windows-amd64.zip' | Select-Object -First 1
if (!$asset -or $asset.digest -notmatch '^sha256:[a-f0-9]{64}$') { throw 'Official Mailpit asset digest unavailable' }
$archive = Join-Path $mailRoot $asset.name
Invoke-WebRequest -UseBasicParsing $asset.browser_download_url -OutFile $archive
$expected = $asset.digest.Substring(7)
if (!$expected -or (Get-FileHash $archive -Algorithm SHA256).Hash.ToLowerInvariant() -ne $expected) { throw 'Mailpit checksum mismatch' }
Expand-Archive -LiteralPath $archive -DestinationPath $mailRoot -Force
& (Join-Path $mailRoot 'mailpit.exe') version
Write-Output ('Verified official SHA256: ' + $expected)
