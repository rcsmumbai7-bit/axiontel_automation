# Saves mailbox settings in .local/mail.php (never committed) and sends a test email.
$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot.Replace('\', '/')
$local = "$root/.local"
$php = 'C:/xampp/php/php.exe'
if (-not (Test-Path "$local/config.php")) { throw 'Run run-local.cmd once first.' }
Write-Host '1 = Gmail   2 = Hostinger mailbox'
$kind = Read-Host 'Choose 1 or 2'
$mailHost = switch ($kind) { '1' { 'smtp.gmail.com' } '2' { 'smtp.hostinger.com' } default { throw 'Choose 1 or 2' } }
$user = (Read-Host 'Sending email address').Trim()
if ($kind -eq '1') { Write-Host 'Gmail needs an App Password, not your normal password: https://myaccount.google.com/apppasswords' }
$secure = Read-Host 'Password (hidden while typing)' -AsSecureString
$ptr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
try { $pass = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr) } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr) }
if ($kind -eq '1') { $pass = $pass -replace '\s', '' } # Google shows App Passwords with spaces
$q = { param($s) "'" + $s.Replace('\', '\\').Replace("'", "\'") + "'" }
$text = "<?php`nreturn ['driver' => 'smtp', 'from' => $(& $q $user), 'smtp' => ['host' => '$mailHost', 'port' => 465, 'user' => $(& $q $user), 'pass' => $(& $q $pass)]];`n"
$tmp = "$local/mail.new.php"
[IO.File]::WriteAllText($tmp, $text)
$to = (Read-Host 'Send the test email to').Trim()
. "$root/deploy/local-config.ps1"
Update-LocalConfig $local
$env:AXIONTEL_CONFIG = "$local/config.php"
$env:AXIONTEL_MAIL_FILE = $tmp
& $php -c "$local/php.ini" "$root/backend/bin/test_mail.php" $to
$ok = $LASTEXITCODE -eq 0
Remove-Item Env:AXIONTEL_MAIL_FILE
if ($ok) {
    Move-Item -Force $tmp "$local/mail.php"
    Write-Host 'Email is set up. Check the inbox and the spam folder. Restart run-local.cmd.' -ForegroundColor Green
} else {
    Remove-Item $tmp
    Write-Host 'Nothing was saved. Fix the problem above and run this again.' -ForegroundColor Red
    exit 1
}
