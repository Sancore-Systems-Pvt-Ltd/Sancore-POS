[CmdletBinding()]
param(
    [string]$Tester = [Environment]::UserName
)

$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot
$started = Get-Date
$runId = [Guid]::NewGuid().ToString('N').Substring(0, 8)
$evidence = Join-Path $repo "storage/logs/at05-$($started.ToString('yyyyMMdd-HHmmss'))-$runId"
$report = Join-Path $evidence 'report.md'
$junit = Join-Path $evidence 'junit.xml'

New-Item -ItemType Directory -Path $evidence | Out-Null
Push-Location $repo
try {
    $commit = git rev-parse HEAD
    if ($LASTEXITCODE -ne 0) { throw 'Unable to determine the Git revision.' }
    $changes = git status --porcelain
    $source = if ($changes) { 'Uncommitted changes present' } else { 'Clean working tree' }
    $previousEnvironment = [Environment]::GetEnvironmentVariable('APP_ENV', 'Process')
    $result = 'BLOCKED'
    $summary = 'Test database preflight did not complete.'
    $testExitCode = 1

    try {
        [Environment]::SetEnvironmentVariable('APP_ENV', 'testing', 'Process')
        $preflight = @'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = $app->make('db')->connection();
$safe = !$app->configurationIsCached()
    && $app->environment('testing')
    && in_array($db->getDriverName(), ['mariadb', 'mysql'], true)
    && $db->getDatabaseName() === 'sancore_pos_test'
    && empty($db->getConfig('url'));
exit($safe ? 0 : 1);
'@
        $preflight | php
        if ($LASTEXITCODE -ne 0) { throw 'Test database preflight failed.' }

        $result = 'FAIL'
        $summary = 'The test suite did not pass.'
        php artisan test --log-junit $junit
        $testExitCode = $LASTEXITCODE
        if ($testExitCode -eq 0 -and (Test-Path -LiteralPath $junit)) {
            [xml]$results = Get-Content -LiteralPath $junit -Raw
            $suite = $results.testsuites.testsuite | Select-Object -First 1
            $summary = "$($suite.tests) tests, $($suite.assertions) assertions."
            $result = 'PASS'
        }
    } finally {
        [Environment]::SetEnvironmentVariable('APP_ENV', $previousEnvironment, 'Process')
        @"
# AT-05 automated acceptance evidence

- Result: $result
- Summary: $summary
- Run date: $($started.ToString('yyyy-MM-ddTHH:mm:sszzz'))
- Tester: $Tester
- Git base commit: $commit
- Source state: $source
- Test target: isolated MariaDB/MySQL schema sancore_pos_test
- Detailed results: junit.xml

The suite covers party/customer/supplier records, duplicate warnings without automatic
merge, effective credit eligibility/limits/holds, separate receivable and payable
ledgers, allocations and as-of statements, named and walk-in sale rules, customer
price eligibility, deactivation/history, IAM and all prior regression coverage.

## Staging sign-off

- [ ] Record staging URL, deployed commit/version, database version, test data, tester and date.
- [ ] Copy and execute the exact AT-05 scenario from the requirements specification.
- [ ] Record expected and actual outcomes for FR-PAR-01 through FR-PAR-08.
- [ ] Review applicable BR-01 through BR-18 rules and cross-module effects.
- [ ] Attach this report, JUnit output, and reviewed manual evidence to the issue or pull request.
"@ | Set-Content -LiteralPath $report -Encoding UTF8
        Write-Host "AT-05 evidence: $report"
    }
} finally {
    Pop-Location
}

exit $testExitCode
