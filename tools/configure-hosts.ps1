$ErrorActionPreference = 'Stop'
$hostsPath = 'C:\Windows\System32\drivers\etc\hosts'
$domains = @('admin.atelier.test', 'app.atelier.test', 'forms.atelier.test', 'www.atelier.test')
$content = Get-Content -LiteralPath $hostsPath -Raw
$missing = @()
foreach ($domain in $domains) {
    $matching = ($content -split "`r?`n") | Where-Object { ($_ -split '#')[0] -match ('(^|\s)' + [regex]::Escape($domain) + '(\s|$)') }
    if (!$matching) { $missing += ('127.0.0.1 ' + $domain) }
}
if ($missing.Count -gt 0) {
    Add-Content -LiteralPath $hostsPath -Value ("`r`n# Atelier BOQ local development`r`n" + ($missing -join "`r`n")) -Encoding ASCII
}
ipconfig /flushdns
foreach ($domain in $domains) {
    Write-Output ($domain + ' = ' + (([System.Net.Dns]::GetHostAddresses($domain) | ForEach-Object IPAddressToString) -join ', '))
}
