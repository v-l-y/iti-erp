# Cycle 2 Core/Auth probe runner (isolated clone iti_erp_test_qa2212zcore, APIs 8131 + 18331, helper 8191).
#   powershell -File docs/qa/_source/cycle2_core_run.ps1
#   powershell -File docs/qa/_source/cycle2_core_run.ps1 -NoReset -Out .qa_work/core_try.json
param(
    [string]$DbName = 'iti_erp_test_qa2212zcore',
    [int]$ApiPort = 8131,
    [int]$ApiPort2 = 18331,
    [int]$HelperPort = 8191,
    [switch]$NoReset,
    [string]$Out = 'ITI_ERP_QA_v1.0/execution_evidence/cycle2_core_run1.json'
)
$ErrorActionPreference = 'Stop'
if ($DbName -notmatch '^iti_erp_test_qa[a-z0-9]+$') { throw "Refusing non-QA database $DbName" }
$root = (Resolve-Path (Join-Path $PSScriptRoot '..\..\..')).Path
Set-Location $root
$pw = (Get-Content backend\.env | Where-Object { $_ -match '^DB_PASSWORD=' }) -replace '^DB_PASSWORD=', ''
$env:MYSQL_PWD = $pw
$mysql = 'C:\xampp\mysql\bin\mysql.exe'
$php = 'C:\xampp\php\php.exe'
$node = (Get-Command node -ErrorAction Stop).Source

if (-not $NoReset) {
    & $mysql --host=127.0.0.1 --port=3307 --user=root -e "DROP DATABASE IF EXISTS $DbName; CREATE DATABASE $DbName CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    if ($LASTEXITCODE -ne 0) { throw 'Could not recreate QA database' }
    & $mysql --host=127.0.0.1 --port=3307 --user=root --default-character-set=utf8mb4 $DbName -e "source .qa_work/base-z.sql"
    if ($LASTEXITCODE -ne 0) { throw 'Could not import base-z.sql' }
}

function Test-Api([int]$port) {
    try {
        $h = Invoke-RestMethod -Uri "http://127.0.0.1:$port/api/health" -TimeoutSec 3
        return ($h.test_database -eq $DbName)
    } catch { return $false }
}

$started = @()
foreach ($port in @($ApiPort, $ApiPort2)) {
    if (-not (Test-Api $port)) {
        $env:APP_ENV = 'testing'; $env:DB_NAME = $DbName; $env:SMTP_HOST = 'smtp.test.local'; $env:SMTP_USERNAME = 'test@test.local'; $env:SMTP_PASSWORD = 'dummy'
        $p = Start-Process -FilePath $php -ArgumentList @('-S', "127.0.0.1:$port", '-t', 'backend/public') -WorkingDirectory $root -WindowStyle Hidden -PassThru -RedirectStandardOutput ".qa_work/php-api-core-$port.out.log" -RedirectStandardError ".qa_work/php-api-core-$port.err.log"
        $started += $p
    }
}
for ($i = 0; $i -lt 40 -and (-not (Test-Api $ApiPort) -or -not (Test-Api $ApiPort2)); $i++) { Start-Sleep -Milliseconds 250 }
if (-not (Test-Api $ApiPort) -or -not (Test-Api $ApiPort2)) { foreach ($p in $started) { try { Stop-Process -Id $p.Id -Force } catch {} }; throw 'API servers are not healthy on the QA clone' }

$env:APP_ENV = 'testing'; $env:DB_NAME = $DbName
$helper = Start-Process -FilePath $php -ArgumentList @('-S', "127.0.0.1:$HelperPort", 'docs/qa/_source/cycle2_core_helper.php') -WorkingDirectory $root -WindowStyle Hidden -PassThru -RedirectStandardOutput ".qa_work/core-helper-$HelperPort.out.log" -RedirectStandardError ".qa_work/core-helper-$HelperPort.err.log"
Start-Sleep -Milliseconds 900

$env:QA_API_BASE = "http://127.0.0.1:$ApiPort"
$env:QA_API_BASE2 = "http://127.0.0.1:$ApiPort2"
$env:QA_HELPER_URL = "http://127.0.0.1:$HelperPort/"
$env:QA_DB_NAME = $DbName
$env:QA_OUT = $Out
$code = 1
try {
    & $node 'docs/qa/_source/cycle2_core_probe.mjs'
    $code = $LASTEXITCODE
} finally {
    try { Stop-Process -Id $helper.Id -Force } catch {}
    foreach ($p in $started) { try { Stop-Process -Id $p.Id -Force } catch {} }
}
exit $code
