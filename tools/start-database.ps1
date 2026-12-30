$ErrorActionPreference = 'Stop'
$taskRoot = Split-Path $PSScriptRoot -Parent
$dbRoot = Join-Path $taskRoot '.tools/mysql-8.4.13.1-winx64'
$dataRoot = Join-Path $taskRoot '.tools/mysql-data'
if (!(Test-Path (Join-Path $dataRoot 'auto.cnf'))) {
    & "$dbRoot/bin/mysqld.exe" --initialize-insecure "--basedir=$dbRoot" "--datadir=$dataRoot" --console
    if ($LASTEXITCODE -ne 0) { throw 'MySQL initialization failed' }
}
$existing = Get-NetTCPConnection -LocalPort 3307 -State Listen -ErrorAction SilentlyContinue
if (!$existing) {
    $dbProcess = Start-Process "$dbRoot/bin/mysqld.exe" -ArgumentList @("--basedir=$dbRoot", "--datadir=$dataRoot", '--bind-address=127.0.0.1', '--port=3307', '--skip-name-resolve', '--mysqlx=OFF', '--default-time-zone=+00:00', '--log-error=mysql-error.log') -WindowStyle Hidden -PassThru
    Set-Content (Join-Path $taskRoot '.tools/mysql.pid') $dbProcess.Id
}
Write-Output 'Project MySQL is bound only to 127.0.0.1:3307. Initial access is immediately secured by bootstrap-database.php.'
Start-Sleep -Seconds 3
& (Join-Path $taskRoot '.tools/php/php.exe') (Join-Path $PSScriptRoot 'bootstrap-database.php')
if ($LASTEXITCODE -ne 0) { throw 'Database bootstrap failed' }
