# Cycle 2 ACA/ADM probe runner (isolated clone iti_erp_test_qa2212zacad, API 8122 + 8125, bridge 8123).
# Re-clones the baseline dump by default, then runs docs/qa/_source/cycle2_acad_adm_probe.mjs.
#
#   pwsh -File docs/qa/_source/cycle2_acad_adm_run.ps1                 # reset clone from base-z.sql, run, write run1 evidence
#   pwsh -File docs/qa/_source/cycle2_acad_adm_run.ps1 -Out ITI_ERP_QA_v1.0/execution_evidence/cycle2_acad_adm_run2.json
#   pwsh -File docs/qa/_source/cycle2_acad_adm_run.ps1 -NoReset        # keep current clone state (iterating only)
param(
    [string]$DbName = 'iti_erp_test_qa2212zacad',
    [int]$ApiPort = 8122,
    [int]$ApiPort2 = 18225,
    [int]$BridgePort = 18223,
    [switch]$NoReset,
    [string]$Out = 'ITI_ERP_QA_v1.0/execution_evidence/cycle2_acad_adm_run1.json'
)
$ErrorActionPreference = 'Stop'
if ($DbName -notmatch '^iti_erp_test_qa[a-z0-9_]+$') { throw "Refusing non-QA database $DbName" }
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
if (-not (Test-Api $ApiPort)) {
    $env:APP_ENV = 'testing'; $env:DB_NAME = $DbName; $env:SMTP_HOST = 'smtp.test.local'; $env:SMTP_USERNAME = 'test@test.local'; $env:SMTP_PASSWORD = 'dummy'
    $p = Start-Process -FilePath $php -ArgumentList @('-S', "127.0.0.1:$ApiPort", '-t', 'backend/public') -WorkingDirectory $root -WindowStyle Hidden -PassThru -RedirectStandardOutput ".qa_work/php-api-acad-$ApiPort.out.log" -RedirectStandardError ".qa_work/php-api-acad-$ApiPort.err.log"
    $started += $p
}
if (-not (Test-Api $ApiPort2)) {
    $env:APP_ENV = 'testing'; $env:DB_NAME = $DbName; $env:SMTP_HOST = 'smtp.test.local'; $env:SMTP_USERNAME = 'test@test.local'; $env:SMTP_PASSWORD = 'dummy'
    $p = Start-Process -FilePath $php -ArgumentList @('-S', "127.0.0.1:$ApiPort2", '-t', 'backend/public') -WorkingDirectory $root -WindowStyle Hidden -PassThru -RedirectStandardOutput ".qa_work/php-api-acad-$ApiPort2.out.log" -RedirectStandardError ".qa_work/php-api-acad-$ApiPort2.err.log"
    $started += $p
}
for ($i = 0; $i -lt 40 -and (-not (Test-Api $ApiPort) -or -not (Test-Api $ApiPort2)); $i++) { Start-Sleep -Milliseconds 250 }
if (-not (Test-Api $ApiPort) -or -not (Test-Api $ApiPort2)) { throw 'API servers are not healthy on the QA clone (ports must not be serving another database)' }

$env:DB_NAME = $DbName; $env:APP_ENV = 'testing'
$bridge = Start-Process -FilePath $php -ArgumentList @('-S', "127.0.0.1:$BridgePort", 'docs/qa/_source/cycle2_acad_adm_bridge.php') -WorkingDirectory $root -WindowStyle Hidden -PassThru -RedirectStandardOutput ".qa_work/bridge-acad-$BridgePort.out.log" -RedirectStandardError ".qa_work/bridge-acad-$BridgePort.err.log"
$bridgeOk = $false
for ($i = 0; $i -lt 40; $i++) {
    try { $b = Invoke-RestMethod -Uri "http://127.0.0.1:$BridgePort/?action=health" -TimeoutSec 2; if ($b.database -eq $DbName) { $bridgeOk = $true; break } } catch {}
    Start-Sleep -Milliseconds 250
}
if (-not $bridgeOk) { try { Stop-Process -Id $bridge.Id -Force } catch {}; throw 'QA bridge did not start' }

$env:QA_API_BASE = "http://127.0.0.1:$ApiPort"
$env:QA_API_BASE2 = "http://127.0.0.1:$ApiPort2"
$env:QA_BRIDGE_URL = "http://127.0.0.1:$BridgePort/bridge.php"
$env:QA_DB_NAME = $DbName
$env:QA_OUT = $Out
$code = 1
try {
    & $node 'docs/qa/_source/cycle2_acad_adm_probe.mjs'
    $code = $LASTEXITCODE
} finally {
    try { Stop-Process -Id $bridge.Id -Force } catch {}
    foreach ($p in $started) { try { Stop-Process -Id $p.Id -Force } catch {} }
}
exit $code
