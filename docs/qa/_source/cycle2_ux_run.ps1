# Cycle 2 UX probe runner (clone iti_erp_test_qa2212zux, private Apache on 8146 serving the production build and the API on one origin).
#   powershell -File docs/qa/_source/cycle2_ux_run.ps1 -Case keyboard      # UX-001
#   powershell -File docs/qa/_source/cycle2_ux_run.ps1 -Case reflow        # UX-003
#   powershell -File docs/qa/_source/cycle2_ux_run.ps1 -Case browsers      # UX-005
#   powershell -File docs/qa/_source/cycle2_ux_run.ps1 -Case performance   # UX-006
# The user's XAMPP configuration, ports and servers are only read, never changed. Each case resets its own clone.
param(
    [Parameter(Mandatory)][ValidateSet('keyboard', 'reflow', 'browsers', 'performance', 'none')][string]$Case,
    [string]$DbName = 'iti_erp_test_qa2212zux',
    [int]$Port = 8146,
    [string]$Dist = '.qa_work/ux-dist',
    [string]$Out = '',
    [string]$Script = '',
    [switch]$NoBuild,
    [switch]$NoReset
)
$ErrorActionPreference = 'Stop'
if ($DbName -notmatch '^iti_erp_test_qa[a-z0-9]+$') { throw "Refusing non-QA database $DbName" }
$root = (Resolve-Path (Join-Path $PSScriptRoot '..\..\..')).Path
Set-Location $root
$slash = $root -replace '\\', '/'
$mysql = 'C:\xampp\mysql\bin\mysql.exe'
$node = (Get-Command node -ErrorAction Stop).Source

# Every backend/.env value goes into the process environment, so concurrent PHP threads never call putenv(). Never printed.
Get-Content backend\.env | Where-Object { $_ -match '^\s*[A-Z_]+=' } | ForEach-Object {
    $k, $v = $_ -split '=', 2
    [Environment]::SetEnvironmentVariable($k.Trim(), $v.Trim().Trim('"').Trim("'"), 'Process')
}
$env:MYSQL_PWD = $env:DB_PASSWORD
$env:APP_ENV = 'testing'; $env:DB_NAME = $DbName; $env:DB_PORT = '3307'
$env:APP_ORIGIN = "http://127.0.0.1:$Port"; $env:APP_URL = "http://127.0.0.1:$Port"
$env:SMTP_HOST = 'smtp.test.local'; $env:SMTP_USERNAME = 'test@test.local'; $env:SMTP_PASSWORD = 'dummy'

if (Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue) { throw "Port $Port is already in use" }

if (-not $NoReset) {
    & $mysql --host=127.0.0.1 --port=3307 --user=root -e "DROP DATABASE IF EXISTS $DbName; CREATE DATABASE $DbName CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    if ($LASTEXITCODE -ne 0) { throw 'Could not recreate QA database' }
    & $mysql --host=127.0.0.1 --port=3307 --user=root --default-character-set=utf8mb4 $DbName -e "source .qa_work/base-z.sql"
    if ($LASTEXITCODE -ne 0) { throw 'Could not import base-z.sql' }
}
if (-not $NoBuild) {
    Push-Location frontend
    & $node node_modules/vite/bin/vite.js build --logLevel error --emptyOutDir --outDir "../$Dist"
    $built = $LASTEXITCODE
    Pop-Location
    if ($built -ne 0) { throw 'Frontend build failed' }
}

$conf = "$slash/.qa_work/ux-httpd-$Port.conf"
@"
Define SRVROOT "C:/xampp/apache"
ServerRoot "C:/xampp/apache"
Listen 127.0.0.1:$Port
ServerName 127.0.0.1:$Port
PidFile "$slash/.qa_work/ux-httpd-$Port.pid"
ErrorLog "$slash/.qa_work/ux-httpd-$Port.error.log"
LogLevel warn
LoadModule access_compat_module modules/mod_access_compat.so
LoadModule authz_core_module modules/mod_authz_core.so
LoadModule dir_module modules/mod_dir.so
LoadModule headers_module modules/mod_headers.so
LoadModule log_config_module modules/mod_log_config.so
LoadModule mime_module modules/mod_mime.so
LoadModule rewrite_module modules/mod_rewrite.so
LogFormat "%t \"%r\" %>s %b %D" qa
CustomLog "$slash/.qa_work/ux-httpd-$Port.access.log" qa
LoadFile "C:/xampp/php/php8ts.dll"
LoadFile "C:/xampp/php/libcrypto-3-x64.dll"
LoadFile "C:/xampp/php/libssl-3-x64.dll"
LoadModule php_module "C:/xampp/php/php8apache2_4.dll"
PHPINIDir "C:/xampp/php"
<IfModule mpm_winnt_module>
  ThreadsPerChild 64
  MaxConnectionsPerChild 0
</IfModule>
TypesConfig conf/mime.types
<Directory />
  AllowOverride None
  Require all denied
</Directory>
DocumentRoot "$slash/$Dist"
<Directory "$slash/$Dist">
  Require all granted
  DirectoryIndex index.html
</Directory>
<Directory "$slash/backend/public">
  Require all granted
  SetHandler application/x-httpd-php
</Directory>
RewriteEngine On
RewriteRule ^/api(/|$) "$slash/backend/public/index.php" [L]
RewriteCond "$slash/$Dist%{REQUEST_URI}" !-f
RewriteRule ^ "$slash/$Dist/index.html" [L]
# The frontend headers of deploy/hostinger/main.htaccess that also apply over plain local HTTP.
Header always set X-Content-Type-Options "nosniff"
Header always set X-Frame-Options "DENY"
Header always set Content-Security-Policy "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'; object-src 'none'"
"@ | Out-File -Encoding ascii $conf

Remove-Item ".qa_work/ux-httpd-$Port.access.log", ".qa_work/ux-httpd-$Port.error.log" -ErrorAction SilentlyContinue
$apache = Start-Process -FilePath 'C:\xampp\apache\bin\httpd.exe' -ArgumentList @('-f', "`"$conf`"") -WindowStyle Hidden -PassThru -RedirectStandardError ".qa_work/ux-httpd-$Port.stderr.log"
$code = 1
try {
    $ok = $false
    for ($i = 0; $i -lt 60 -and -not $ok; $i++) {
        try { $ok = (Invoke-RestMethod -Uri "http://127.0.0.1:$Port/api/health" -TimeoutSec 5).test_database -eq $DbName } catch { Start-Sleep -Milliseconds 300 }
    }
    if (-not $ok) { throw 'The QA Apache instance is not healthy on the QA clone' }
    $env:QA_BASE = "http://127.0.0.1:$Port"
    $env:QA_DB_NAME = $DbName
    if ($Out) { $env:QA_OUT = $Out } else { Remove-Item Env:QA_OUT -ErrorAction SilentlyContinue }
    if (-not $Script -and $Case -ne 'none') { $Script = "docs/qa/_source/cycle2_ux_${Case}_probe.mjs" }
    if ($Script) { & $node $Script; $code = $LASTEXITCODE } else { $code = 0 }
} finally {
    # httpd on Windows runs a parent and one child; stop only this instance's pair, the parent first so it does not restart the child.
    $children = Get-CimInstance Win32_Process -Filter "ParentProcessId=$($apache.Id) AND Name='httpd.exe'"
    Stop-Process -Id $apache.Id -Force -ErrorAction SilentlyContinue
    $children | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
}
exit $code
