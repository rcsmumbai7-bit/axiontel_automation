<?php
declare(strict_types=1);
// php bin/test_mail.php you@example.com   Sends one message straight away and prints the result.
if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
if (!filter_var($argv[1] ?? '', FILTER_VALIDATE_EMAIL)) exit("Give one email address\n");
if (App\Core\Config::get('mail.driver') === 'log') { echo "FAILED: mail driver is 'log', so nothing is sent\n"; exit(1); }
try {
    App\Services\Mailer::deliver($argv[1], 'AXIONTEL Automation test email', "Email is working.\n");
    echo "SENT\n";
} catch (Throwable $e) {
    echo 'FAILED: ', $e->getMessage(), "\n";
    exit(1);
}
