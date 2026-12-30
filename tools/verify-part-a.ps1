param(
    [string]$ReportDirectory = 'artifacts/test-reports/day-02/part-a',
    [ValidateSet('D2-A', 'D2-B', 'D2-GATE')][string]$Part = 'D2-A'
)
$ErrorActionPreference = 'Stop'
$taskRoot = Split-Path $PSScriptRoot -Parent
if ($ReportDirectory -notmatch '^artifacts/test-reports/[a-zA-Z0-9/_-]+$') { throw 'Invalid report directory.' }
$reports = Join-Path $taskRoot $ReportDirectory
New-Item -ItemType Directory -Path $reports -Force | Out-Null
$php = Join-Path $taskRoot '.tools/php/php.exe'
$node = 'C:/Program Files/nodejs/node.exe'
$npm = 'C:/Program Files/nodejs/npm.cmd'
$git = 'C:/Program Files/Git/cmd/git.exe'
$env:PATH = 'C:/Program Files/nodejs;C:/Program Files/Git/cmd;' + $env:PATH
$env:GIT_CONFIG_COUNT = '1'
$env:GIT_CONFIG_KEY_0 = 'safe.directory'
$env:GIT_CONFIG_VALUE_0 = $taskRoot.Replace('\','/')
$env:ATELIER_REPORT_DIR = $ReportDirectory
$env:XDEBUG_MODE = 'off'
$results = [System.Collections.Generic.List[object]]::new()
function Invoke-PartCheck([string]$Name, [string]$Executable, [string[]]$Arguments) {
    $started = [DateTime]::UtcNow
    $log = Join-Path $reports ($Name + '.log')
    $savedPreference = $ErrorActionPreference
    try {
        $ErrorActionPreference = 'Continue'
        & $Executable @Arguments > $log 2>&1
        $status = $LASTEXITCODE
    } finally { $ErrorActionPreference = $savedPreference }
    $results.Add([ordered]@{ name=$Name; command=(@($Executable)+$Arguments) -join ' '; exitCode=$status; startedAtUtc=$started.ToString('o'); durationSeconds=[Math]::Round(([DateTime]::UtcNow-$started).TotalSeconds,3); report=$ReportDirectory+'/'+$Name+'.log' })
    Write-Output "$Name exit=$status"
}
Push-Location (Join-Path $taskRoot 'laravel')
try {
    Invoke-PartCheck 'pint' $php @('vendor/bin/pint','--test','--format','agent')
    Invoke-PartCheck 'static-analysis' $php @('vendor/bin/phpstan','analyse','--no-progress')
    Invoke-PartCheck 'frontend-lint' $npm @('run','lint')
    Invoke-PartCheck 'contract' $npm @('run','contract')
    Invoke-PartCheck 'build' $npm @('run','build')
    Invoke-PartCheck 'bundle-budgets' $npm @('run','budgets')
    Invoke-PartCheck 'duplication' $npm @('run','duplicates')
    Invoke-PartCheck 'composer-validate' $php @('C:/ProgramData/ComposerSetup/bin/composer.phar','validate','--strict')
    Invoke-PartCheck 'composer-audit' $php @('C:/ProgramData/ComposerSetup/bin/composer.phar','audit','--locked','--format=json')
    Invoke-PartCheck 'npm-audit' $npm @('audit','--json')
    $env:XDEBUG_MODE = 'coverage'
    $testArguments = @('vendor/bin/pest','tests/Unit','tests/Feature','tests/Api','tests/Security','tests/Architecture','tests/Database/PlanVersionDatabaseTest.php','tests/Database/TenantInfrastructureTest.php','tests/Console/FoundationTest.php')
    if ($Part -in @('D2-B', 'D2-GATE')) {
        $testArguments += @('tests/Database/EntitlementConstraintsTest.php','tests/Database/EntitlementConcurrencyTest.php','tests/Console/SubscriptionsTest.php')
    }
    if ($Part -eq 'D2-GATE') {
        $testArguments += @('tests/Console/CompanyInvitationDeliveryTest.php','tests/Console/PlatformSmtpQueueTest.php')
    }
    $testArguments += @('--log-junit',('../'+$ReportDirectory+'/pest.xml'),'--coverage-clover',('../'+$ReportDirectory+'/coverage.xml'))
    Invoke-PartCheck 'regression' $php $testArguments
    $env:XDEBUG_MODE = 'off'
    Invoke-PartCheck 'gitleaks' (Join-Path $taskRoot '.tools/gitleaks/gitleaks.exe') @('git',$taskRoot,'--log-opts','HEAD^..HEAD','--redact','--no-banner','--report-format','json','--report-path',(Join-Path $reports 'gitleaks.json'))
    $commit = (& $git -c "safe.directory=$($taskRoot.Replace('\','/'))" rev-parse HEAD).Trim()
    $summary = [ordered]@{ part=$Part; sourceCommit=$commit; recordedAtUtc=[DateTime]::UtcNow.ToString('o'); checks=$results; browser='Full assessment reserved for D2-GATE; see separate targeted UI reports'; security='See docs/security-verification.md for the separate day-close assessment'; sentry='Runtime review is separate from this runner'; database='Real isolated MySQL; no schema-reset suite'; }
    $summary | ConvertTo-Json -Depth 6 | Set-Content -LiteralPath (Join-Path $reports 'checks.json') -Encoding UTF8
} finally { Pop-Location; $env:XDEBUG_MODE = 'off' }
if (@($results | Where-Object { $_.exitCode -ne 0 }).Count -gt 0) { exit 1 }
