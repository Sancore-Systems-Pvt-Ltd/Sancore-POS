[CmdletBinding()]
param(
    [string]$Tester = [Environment]::UserName
)

$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot
$started = Get-Date
$runId = [Guid]::NewGuid().ToString('N').Substring(0, 8)
$evidence = Join-Path $repo "storage/logs/at01-$($started.ToString('yyyyMMdd-HHmmss'))-$runId"
$report = Join-Path $evidence 'report.md'
$junit = Join-Path $evidence 'junit.xml'

New-Item -ItemType Directory -Path $evidence | Out-Null
Push-Location $repo
try {
    $commit = git rev-parse HEAD
    if ($LASTEXITCODE -ne 0) { throw 'Unable to determine the Git revision.' }
    $changes = git status --porcelain
    if ($LASTEXITCODE -ne 0) { throw 'Unable to determine the working tree status.' }
    $source = if ($changes) { 'Uncommitted changes present' } else { 'Clean working tree' }
    $testExitCode = 1
    $result = 'BLOCKED'
    $summary = 'Test database preflight did not complete.'
    $previousEnvironment = [Environment]::GetEnvironmentVariable('APP_ENV', 'Process')

    try {
        [Environment]::SetEnvironmentVariable('APP_ENV', 'testing', 'Process')
        $preflight = @'
<?php
require 'vendor/autoload.php';
try {
    $app = require 'bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $db = $app->make('db')->connection();
    if (!$app->configurationIsCached() && $app->environment('testing')
        && in_array($db->getDriverName(), ['mariadb', 'mysql'], true)
        && $db->getDatabaseName() === 'sancore_pos_test'
        && empty($db->getConfig('url'))
        && $db->selectOne('SELECT DATABASE() AS schema_name')->schema_name === 'sancore_pos_test') {
        exit(0);
    }
} catch (Throwable) {
    fwrite(fopen('php://stderr', 'wb'), "Could not boot or connect using the test database configuration.\n");
    exit(1);
}
fwrite(fopen('php://stderr', 'wb'), "Use uncached testing configuration and the dedicated sancore_pos_test schema.\n");
exit(1);
'@
        $preflight | php
        if ($LASTEXITCODE -ne 0) { throw 'Test database preflight failed.' }

        $result = 'FAIL'
        $summary = 'The test suite did not produce a passing result.'
        php artisan test --log-junit $junit
        $testExitCode = $LASTEXITCODE
        if ($testExitCode -eq 0 -and (Test-Path -LiteralPath $junit)) {
            [xml]$results = Get-Content -LiteralPath $junit -Raw
            $suite = $results.testsuites.testsuite | Select-Object -First 1
            $summary = "$($suite.tests) tests, $($suite.assertions) assertions."
            $result = 'PASS'
        } elseif ($testExitCode -eq 0) {
            $testExitCode = 1
            $summary = 'The test suite returned success without the expected JUnit evidence.'
        }
    } finally {
        [Environment]::SetEnvironmentVariable('APP_ENV', $previousEnvironment, 'Process')
        @"
# AT-01 automated acceptance evidence

- Result: $result
- Summary: $summary
- Run date: $($started.ToString('yyyy-MM-ddTHH:mm:sszzz'))
- Tester: $Tester
- Git base commit: $commit
- Source state: $source
- Test target: isolated MariaDB/MySQL schema sancore_pos_test
- Detailed test results: junit.xml (when the suite produces a report)

The suite exercises settings, setup permissions, register and cashier assignments,
tenders and receipt confirmation, opening stock, protected settings, sale posting,
cash change, reconciliation, retries, and concurrent document numbering.

## Staging sign-off

- [ ] Record the staging URL, deployed commit, tester, and date.
- [ ] Run the acceptance checks on the deployed build and save the actual results.
- [ ] Print a test receipt on the intended printer and confirm its legibility.
- [ ] Review the applicable BR-01 through BR-18 rules and cross-module effects.
- [ ] Attach the reviewed evidence to the issue or pull request before closure.
"@ | Set-Content -LiteralPath $report -Encoding UTF8
        Write-Host "AT-01 evidence: $report"
    }
} finally {
    Pop-Location
}

exit $testExitCode
