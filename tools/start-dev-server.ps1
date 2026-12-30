$ErrorActionPreference = 'Stop'
$repoRoot = Split-Path $PSScriptRoot -Parent
$laravelRoot = Join-Path $repoRoot 'laravel'
$phpExe = Join-Path $repoRoot '.tools\php\php.exe'
$opcacheDir = Join-Path $laravelRoot 'storage\framework\opcache'

if (!(Test-Path $opcacheDir)) {
    New-Item -ItemType Directory -Path $opcacheDir -Force | Out-Null
}

& powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $PSScriptRoot 'start-database.ps1')
if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }

Set-Location $laravelRoot
& $phpExe artisan config:cache | Out-Null
& $phpExe artisan route:cache | Out-Null

Set-Location (Join-Path $laravelRoot 'public')
$routerScript = Join-Path $laravelRoot 'vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php'

Start-Job -ScriptBlock {
    for ($i = 0; $i -lt 20; $i++) {
        Start-Sleep -Milliseconds 500
        try {
            $ping = Invoke-WebRequest -Uri 'http://127.0.0.1:8000/up' -UseBasicParsing -TimeoutSec 5
            if ($ping.StatusCode -eq 200) {
                Invoke-WebRequest -Uri 'http://127.0.0.1:8000/up?warm=1' -UseBasicParsing -TimeoutSec 180 | Out-Null
                break
            }
        } catch {
            continue
        }
    }
} | Out-Null

& $phpExe `
    -d opcache.enable=1 `
    -d opcache.memory_consumption=256 `
    -d opcache.interned_strings_buffer=32 `
    -d opcache.max_accelerated_files=20000 `
    -d opcache.revalidate_freq=60 `
    -d opcache.file_cache="$opcacheDir" `
    -d realpath_cache_size=4096K `
    -d realpath_cache_ttl=600 `
    -S 127.0.0.1:8000 `
    $routerScript
