$ErrorActionPreference = 'Stop'
$taskRoot = Split-Path $PSScriptRoot -Parent
$toolRoot = Join-Path $taskRoot '.tools'
New-Item -ItemType Directory -Force $toolRoot | Out-Null
$ProgressPreference = 'SilentlyContinue'
$releases = Invoke-RestMethod 'https://windows.php.net/downloads/releases/releases.json'
$release = $releases.'8.4'
$package = $release.'nts-vs17-x64'.zip
$archive = Join-Path $toolRoot $package.path
Invoke-WebRequest -UseBasicParsing ('https://windows.php.net/downloads/releases/' + $package.path) -OutFile $archive
if ((Get-FileHash $archive -Algorithm SHA256).Hash.ToLowerInvariant() -ne $package.sha256) { throw 'PHP checksum mismatch' }
$phpRoot = Join-Path $toolRoot 'php'
Expand-Archive -LiteralPath $archive -DestinationPath $phpRoot -Force
$ini = @'
extension_dir="ext"
extension=curl
extension=fileinfo
extension=intl
extension=mbstring
extension=openssl
extension=pdo_mysql
extension=pdo_sqlite
extension=sqlite3
extension=zip
extension=sodium
extension=sockets
memory_limit=512M
date.timezone=UTC
expose_php=Off
'@
Set-Content -LiteralPath (Join-Path $phpRoot 'php.ini') -Value $ini -Encoding ASCII
& (Join-Path $phpRoot 'php.exe') -v
& (Join-Path $phpRoot 'php.exe') -m
Write-Output ('Verified official PHP SHA256: ' + $package.sha256)
