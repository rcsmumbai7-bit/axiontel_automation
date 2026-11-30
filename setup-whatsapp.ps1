# Saves Meta settings in .local/.env (never committed or uploaded) after checking them with Meta. Press Enter to keep a value.
$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot.Replace('\', '/')
$local = "$root/.local"
$php = 'C:/xampp/php/php.exe'
if (-not (Test-Path "$local/config.php")) { throw 'Run run-local.cmd once first.' }
if (-not (Get-NetTCPConnection -LocalPort 3399 -State Listen -ErrorAction SilentlyContinue)) { throw 'Start run-local.cmd in another window first.' }
. "$root/deploy/local-config.ps1"
Update-LocalConfig $local
$vals = [ordered]@{}
foreach ($k in 'META_APP_ID', 'META_APP_SECRET', 'WHATSAPP_ACCESS_TOKEN', 'WHATSAPP_PHONE_NUMBER_ID', 'WHATSAPP_BUSINESS_ACCOUNT_ID', 'WHATSAPP_WEBHOOK_VERIFY_TOKEN') { $vals[$k] = '' }
if (Test-Path "$local/.env") { foreach ($l in [IO.File]::ReadAllLines("$local/.env")) { if ($l -match '^([A-Z_]+)=(.*)$') { $vals[$matches[1]] = $matches[2] } } }
function Ask($key, $label, $hidden) {
    $note = if ($vals[$key]) { 'saved, Enter keeps it' } else { 'Enter to skip' }
    if ($hidden) {
        $s = Read-Host "$label ($note, hidden)" -AsSecureString
        $p = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($s)
        try { $v = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($p) } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($p) }
    } else { $v = Read-Host "$label ($note)" }
    if ($v.Trim()) { $vals[$key] = $v.Trim() }
}
Write-Host 'App ID and App Secret already in config.php are used when you skip them here.'
Ask 'META_APP_ID' 'Meta App ID' $false
Ask 'META_APP_SECRET' 'Meta App Secret' $true
Ask 'WHATSAPP_BUSINESS_ACCOUNT_ID' 'WhatsApp Business Account ID' $false
Ask 'WHATSAPP_PHONE_NUMBER_ID' 'Phone Number ID' $false
Ask 'WHATSAPP_ACCESS_TOKEN' 'Access Token' $true
if (-not $vals['WHATSAPP_WEBHOOK_VERIFY_TOKEN']) {
    $b = New-Object byte[] 24
    [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($b)
    $vals['WHATSAPP_WEBHOOK_VERIFY_TOKEN'] = -join ($b | ForEach-Object { $_.ToString('x2') })
}
$tmp = "$local/.env.new"
[IO.File]::WriteAllLines($tmp, [string[]]($vals.GetEnumerator() | ForEach-Object { "$($_.Key)=$($_.Value)" }))
$env:AXIONTEL_CONFIG = "$local/config.php"
$env:AXIONTEL_ENV_FILE = $tmp
try {
    Write-Host 'Checking with Meta...'
    & $php -c "$local/php.ini" "$root/backend/bin/test_whatsapp.php"
    $code = $LASTEXITCODE
    if ($code -eq 0) { Move-Item -Force $tmp "$local/.env" }
} finally {
    Remove-Item Env:AXIONTEL_ENV_FILE
    if (Test-Path $tmp) { Remove-Item -Force $tmp }
}
if ($code -eq 0) { Write-Host 'Saved in .local\.env. Refresh Settings > WhatsApp.' -ForegroundColor Green }
else { Write-Host 'Nothing was saved. Fix the FAIL line above and run this again.' -ForegroundColor Red; exit 1 }
$mail = (Read-Host 'Login email of the platform operator (Enter to skip)').Trim()
if ($mail) {
    $db = if ((Read-Host 'Is that account in the demo database? y/N') -eq 'y') { 'axiontel' } else { 'axiontel_dev' }
    $env:AXIONTEL_DB = $db
    & $php -c "$local/php.ini" "$root/backend/bin/make_admin.php" $mail
}
