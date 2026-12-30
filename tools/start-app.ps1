param([ValidateRange(1024,65535)][int]$Port = 8000, [switch]$WithoutOpcache)
$ErrorActionPreference = 'Stop'
$taskRoot = Split-Path $PSScriptRoot -Parent
$php = Join-Path $taskRoot '.tools/php/php.exe'
$publicPath = Join-Path $taskRoot 'laravel/public'
$router = Join-Path $taskRoot 'tools/dev-router.php'
$opcache = Join-Path $taskRoot '.tools/php/ext/php_opcache.dll'
if (Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue) {
    throw "Port $Port is already running. Keep that server, or stop it with Ctrl+C before using this command."
}
$phpArguments = @()
if (!$WithoutOpcache -and (Test-Path -LiteralPath $opcache)) {
    $phpArguments += @('-d', "zend_extension=$opcache", '-d', 'opcache.enable_cli=1', '-d', 'opcache.validate_timestamps=1', '-d', 'opcache.revalidate_freq=2', '-d', 'opcache.memory_consumption=128', '-d', 'opcache.interned_strings_buffer=16', '-d', 'opcache.max_accelerated_files=20000')
}
$phpArguments += @('-S', "127.0.0.1:$Port", '-t', $publicPath, $router)
Push-Location $publicPath
try { & $php @phpArguments } finally { Pop-Location }
exit $LASTEXITCODE
