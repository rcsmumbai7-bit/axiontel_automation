# Shared by run-local.ps1 and setup-email.ps1. Brings .local files made by older versions up to date.
function Update-LocalConfig($local) {
    $ca = 'C:/xampp/apache/bin/curl-ca-bundle.crt'
    $ini = "extension_dir=`"C:/xampp/php/ext`"`nextension=curl`nextension=openssl`nextension=pdo_mysql`nextension=mbstring`nextension=fileinfo`nupload_max_filesize=20M`npost_max_size=24M`ncurl.cainfo=`"$ca`"`nopenssl.cafile=`"$ca`"`n"
    [IO.File]::WriteAllText("$local/php.ini", $ini)
    if (-not (Test-Path "$local/config.php")) { return }
    $c = [IO.File]::ReadAllText("$local/config.php")
    $c = $c.Replace("'name' => 'axiontel',", "'name' => (getenv('AXIONTEL_DB') ?: 'axiontel_dev'),")
    $c = $c.Replace("'allowed_origins' => ['http://localhost:8000']", "'allowed_origins' => ['http://localhost:8000', 'http://localhost:3000']")
    $c = $c.Replace("'mail' => ['driver' => 'log', 'from' => 'no-reply@localhost'],", "'mail' => is_file(`$m = getenv('AXIONTEL_MAIL_FILE') ?: __DIR__ . '/mail.php') ? require `$m : ['driver' => 'log', 'from' => 'no-reply@localhost'],")
    [IO.File]::WriteAllText("$local/config.php", $c)
}
