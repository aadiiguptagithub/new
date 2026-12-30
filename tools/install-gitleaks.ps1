$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$toolRoot = Join-Path (Split-Path $PSScriptRoot -Parent) '.tools/gitleaks'
New-Item -ItemType Directory -Force $toolRoot | Out-Null
$release = Invoke-RestMethod 'https://api.github.com/repos/gitleaks/gitleaks/releases/latest' -Headers @{'User-Agent'='Atelier-BOQ-setup'}
$asset = $release.assets | Where-Object name -Match '_windows_x64.zip$' | Select-Object -First 1
$checksums = $release.assets | Where-Object name -Match 'checksums.txt$' | Select-Object -First 1
if (!$asset -or !$checksums) { throw 'Official Windows release assets missing' }
$archive = Join-Path $toolRoot $asset.name
Invoke-WebRequest -UseBasicParsing $asset.browser_download_url -OutFile $archive
$manifest = (Invoke-WebRequest -UseBasicParsing $checksums.browser_download_url).Content
if ($manifest -is [byte[]]) { $manifest = [System.Text.Encoding]::UTF8.GetString($manifest) }
$line = ($manifest -split "`n") | Where-Object { $_.Trim().EndsWith($asset.name) } | Select-Object -First 1
$expected = ($line -split '\s+')[0]
if (!$expected -or (Get-FileHash $archive -Algorithm SHA256).Hash.ToLowerInvariant() -ne $expected) { throw 'Gitleaks checksum mismatch' }
Expand-Archive -LiteralPath $archive -DestinationPath $toolRoot -Force
& (Join-Path $toolRoot 'gitleaks.exe') version
Write-Output ('Verified official SHA256: ' + $expected)
