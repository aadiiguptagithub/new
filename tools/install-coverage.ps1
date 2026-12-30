$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
$taskRoot = Split-Path $PSScriptRoot -Parent
$dll = Join-Path $taskRoot '.tools/php/ext/php_xdebug-3.5.3-8.4-nts-vs17-x86_64.dll'
& 'C:/Program Files/nodejs/node.exe' (Join-Path $PSScriptRoot 'download-coverage.cjs')
if ($LASTEXITCODE -ne 0) { throw 'Official Xdebug download failed' }
$iniPath = Join-Path $taskRoot '.tools/php/php.ini'
if (!(Select-String -LiteralPath $iniPath -Pattern 'zend_extension=.*xdebug' -Quiet)) {
    Add-Content -LiteralPath $iniPath -Encoding ASCII -Value ("`nzend_extension=`"" + $dll.Replace('\','/') + "`"`nxdebug.mode=off`n")
}
& (Join-Path $taskRoot '.tools/php/php.exe') --ri xdebug
Write-Output ('Official HTTPS download SHA256: ' + (Get-FileHash -LiteralPath $dll -Algorithm SHA256).Hash)
