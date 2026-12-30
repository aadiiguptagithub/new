$ErrorActionPreference = 'Stop'
$taskRoot = Split-Path $PSScriptRoot -Parent
$php = Join-Path $taskRoot '.tools/php/php.exe'
$git = 'C:/Program Files/Git/cmd/git.exe'
$npm = 'C:/Program Files/nodejs/npm.cmd'
$node = 'C:/Program Files/nodejs/node.exe'
$reports = Join-Path $taskRoot 'artifacts/test-reports/day-01'
$env:GIT_CONFIG_COUNT = '1'
$env:GIT_CONFIG_KEY_0 = 'safe.directory'
$env:GIT_CONFIG_VALUE_0 = $taskRoot.Replace('\', '/')
$env:ATELIER_PHP = $php
$env:PLAYWRIGHT_BROWSERS_PATH = Join-Path $taskRoot '.tools/browsers'
$source = (& $git -C $taskRoot rev-parse HEAD).Trim()
$checks = [System.Collections.Generic.List[object]]::new()
function Invoke-Check([string]$Name, [string]$Executable, [string[]]$Arguments) {
    $started = [DateTime]::UtcNow
    $log = Join-Path $reports ('v61-' + $Name + '.txt')
    $previousPreference = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        & $Executable @Arguments 2>&1 | Out-File -LiteralPath $log -Encoding utf8
        $code = $LASTEXITCODE
    } finally { $ErrorActionPreference = $previousPreference }
    $checks.Add(@{name=$Name; executable=$Executable; arguments=$Arguments; exitCode=$code; startedAt=$started.ToString('o'); seconds=([DateTime]::UtcNow-$started).TotalSeconds; log=('artifacts/test-reports/day-01/v61-' + $Name + '.txt')})
    Write-Output "$Name exit=$code"
    if ($code -ne 0) { throw "$Name failed; inspect $log" }
}
Push-Location (Join-Path $taskRoot 'laravel')
try {
    Invoke-Check 'composer-validate' $php @('C:/ProgramData/ComposerSetup/bin/composer.phar','validate','--strict')
    Invoke-Check 'composer-audit' $php @('C:/ProgramData/ComposerSetup/bin/composer.phar','audit','--locked','--format=json')
    Invoke-Check 'npm-audit' $npm @('audit','--json')
    Invoke-Check 'lint' $npm @('run','lint')
    Invoke-Check 'contract' $npm @('run','contract')
    Invoke-Check 'build' $npm @('run','build')
    Invoke-Check 'budgets' $npm @('run','budgets')
    Invoke-Check 'duplicates' $npm @('run','duplicates')
    Invoke-Check 'pint' $php @('vendor/bin/pint','--test','--format','agent')
    Invoke-Check 'phpstan' $php @('vendor/bin/phpstan','analyse','--no-progress')
    $env:XDEBUG_MODE = 'coverage'
    Invoke-Check 'pest' $php @('vendor/bin/pest','--coverage-clover','../artifacts/test-reports/day-01/v61-coverage.xml','--log-junit','../artifacts/test-reports/day-01/v61-final.xml')
    Remove-Item Env:XDEBUG_MODE
    Invoke-Check 'browser' $npm @('run','test:browser')
    Invoke-Check 'gitleaks' (Join-Path $taskRoot '.tools/gitleaks/gitleaks.exe') @('git',$taskRoot,'--redact','--no-banner','--report-format','json','--report-path',(Join-Path $reports 'v61-gitleaks.json'))
} finally {
    Remove-Item Env:XDEBUG_MODE -ErrorAction SilentlyContinue
    Pop-Location
    @{schema=1; sourceCommit=$source; completedAt=[DateTime]::UtcNow.ToString('o'); environment='Windows x64; PHP 8.4.28; Xdebug 3.5.3; MySQL 8.4.13.1; Node 24.18.0; Chromium; database cache/session/queue; local Mailpit 1.34.0'; checks=$checks; remoteCI='not run'; releaseScope='Day 1 only; later days and production certification not run'} | ConvertTo-Json -Depth 6 | Out-File -LiteralPath (Join-Path $reports 'v61-verification.json') -Encoding utf8
}
