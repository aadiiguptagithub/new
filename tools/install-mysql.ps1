$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$toolRoot = Join-Path (Split-Path $PSScriptRoot -Parent) '.tools'
New-Item -ItemType Directory -Force $toolRoot | Out-Null
$filename = 'mysql-8.4.13.1-winx64.zip'
$archive = Join-Path $toolRoot $filename
Invoke-WebRequest -UseBasicParsing ('https://cdn.mysql.com/Downloads/MySQL-8.4/' + $filename) -OutFile $archive
$expected = 'd05e97a33b1bb0f49d88f09447bc3f9c'
if ((Get-FileHash $archive -Algorithm MD5).Hash.ToLowerInvariant() -ne $expected) { throw 'MySQL published checksum mismatch' }
Expand-Archive -LiteralPath $archive -DestinationPath $toolRoot -Force
& (Join-Path $toolRoot 'mysql-8.4.13.1-winx64/bin/mysqld.exe') --version
