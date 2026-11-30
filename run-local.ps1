# Local development only. Add -Demo to open the separate demo database with fictional data.
param([switch]$Demo)
# Uses XAMPP's PHP and MariaDB programs with private data in .local; XAMPP's own settings are not used.
$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot.Replace('\', '/')
$local = "$root/.local"
$xampp = 'C:/xampp'
$php = "$xampp/php/php.exe"
$web = "$root/deploy/build/public_html"
foreach ($f in $php, "$xampp/mysql/bin/mysqld.exe") { if (-not (Test-Path $f)) { throw "Missing $f. Install XAMPP in C:\xampp first." } }
foreach ($port in 8000, 3399) {
    if (Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue) { throw "Port $port is already in use. Is the app already running in another window?" }
}
New-Item -ItemType Directory -Force $local | Out-Null

function Write-Text($path, $text) { [IO.File]::WriteAllText($path, $text) }
if (-not (Test-Path "$local/config.php")) {
    $bytes = New-Object byte[] 32
    [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
    $key = [Convert]::ToBase64String($bytes)
    Write-Text "$local/config.php" @"
<?php
return [
    'env' => 'local', 'app_url' => 'http://localhost:8000', 'allowed_origins' => ['http://localhost:8000', 'http://localhost:3000'],
    'app_key' => '$key',
    'db' => ['host' => '127.0.0.1', 'port' => 3399, 'name' => (getenv('AXIONTEL_DB') ?: 'axiontel_dev'), 'user' => 'root', 'pass' => ''],
    'mail' => ['driver' => 'log', 'from' => 'no-reply@localhost'],
    'meta' => ['app_id' => '', 'app_secret' => '', 'verify_token' => '', 'config_id' => '', 'graph_version' => 'v26.0', 'graph_base' => 'https://graph.facebook.com'],
    'worker_seconds' => 50, 'campaign_batch' => 100,
];
"@
}
if (-not (Test-Path "$web/index.html")) {
    Push-Location "$root/frontend"
    try {
        if (-not (Test-Path node_modules)) { npm.cmd ci; if ($LASTEXITCODE) { throw 'npm ci failed' } }
        npm.cmd run build; if ($LASTEXITCODE) { throw 'Build failed' }
        node ../deploy/package.mjs; if ($LASTEXITCODE) { throw 'Packaging failed' }
    } finally { Pop-Location }
}
if (-not (Test-Path "$local/db/mysql")) {
    Write-Host 'Creating the local database...'
    & "$xampp/mysql/bin/mysql_install_db.exe" "--datadir=$local/db" | Out-Null
    if ($LASTEXITCODE) { throw 'Could not create the database' }
}
$env:AXIONTEL_CONFIG = "$local/config.php"
$env:AXIONTEL_WEB = $web
. "$root/deploy/local-config.ps1"
Update-LocalConfig $local
$dbName = if ($Demo) { 'axiontel' } else { 'axiontel_dev' }
$env:AXIONTEL_DB = $dbName
$env:PHP_CLI_SERVER_WORKERS = ''
$procs = @()
try {
    $db = Start-Process "$xampp/mysql/bin/mysqld.exe" "--no-defaults `"--datadir=$local/db`" --port=3399 --bind-address=127.0.0.1" -PassThru -WindowStyle Hidden
    $procs += $db
    $up = $false
    for ($i = 0; $i -lt 60 -and -not $up; $i++) {
        Start-Sleep -Milliseconds 500
        $up = [bool](Get-NetTCPConnection -LocalPort 3399 -State Listen -ErrorAction SilentlyContinue)
    }
    if (-not $up) { throw 'The database did not start' }
    & $php -c "$local/php.ini" -r "(new PDO('mysql:host=127.0.0.1;port=3399','root',''))->exec('CREATE DATABASE IF NOT EXISTS $dbName CHARACTER SET utf8mb4');"
    if ($LASTEXITCODE) { throw 'Could not create the schema' }
    & $php -c "$local/php.ini" "$root/backend/bin/migrate.php"
    if ($LASTEXITCODE) { throw 'Migration failed' }
    if ($Demo) { $seed = (& $php -c "$local/php.ini" "$root/database/seeders/dev.php") -join "`n"
    if ($seed -match 'password') { Write-Text "$local/login.txt" $seed } }
    $loop = "while (`$true) { & '$php' -c '$local/php.ini' '$root/backend/cron/process_queue.php'; Start-Sleep 2 }"
    $procs += Start-Process powershell "-NoProfile -Command `"$loop`"" -PassThru -WindowStyle Hidden
    $procs += Start-Process $php "-c `"$local/php.ini`" -S localhost:8000 `"$root/deploy/local-router.php`"" -PassThru -WindowStyle Hidden
    Start-Sleep 2
    Write-Host ''
    Write-Host 'AXIONTEL Automation is running: http://localhost:8000/login/' -ForegroundColor Green
    if ($Demo) { Write-Host 'DEMO DATABASE (fictional data)' -ForegroundColor Yellow; if (Test-Path "$local/login.txt") { Write-Host (Get-Content "$local/login.txt" -Raw) } }
    else { Write-Host 'First time? Create an account, then open the verification link from the email.' }
    if (Test-Path "$local/mail.php") { Write-Host 'Emails are sent by your mailbox.' } else { Write-Host 'Emails are NOT sent: they are only saved in backend\storage\mail. Run setup-email.cmd to send them.' -ForegroundColor Yellow }
    Write-Host 'Keep this window open. Press Ctrl+C to stop.'
    if (-not $env:AXIONTEL_NO_BROWSER) { Start-Process 'http://localhost:8000/login/' }
    Wait-Process -Id $procs[-1].Id
} finally {
    if ($db -and -not $db.HasExited) { & "$xampp/mysql/bin/mysqladmin.exe" --no-defaults -h127.0.0.1 -P3399 -uroot shutdown }
    foreach ($p in $procs) { if (-not $p.HasExited) { try { Stop-Process -Id $p.Id -Force } catch {} } }
}
