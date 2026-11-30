<?php
declare(strict_types=1);
// Checks the server's Meta settings against the real API. Sends no messages. Exit code 2 = app credentials or a supplied token/ID is wrong.
if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
use App\Core\Config;
use App\Services\ConnectionTest;

$m = Config::get('meta');
$bad = false;
foreach (ConnectionTest::run($m['access_token'], $m['waba_id'], $m['phone_number_id']) as $s) {
    echo str_pad(strtoupper($s['status']), 5), $s['name'], ': ', $s['detail'], "\n";
    $set = ['Meta app' => true, 'Access token' => $m['access_token'] !== '', 'WhatsApp Business account' => $m['waba_id'] !== '', 'Phone number' => $m['phone_number_id'] !== ''][$s['name']] ?? false;
    if ($s['status'] === 'fail' && $set) $bad = true;
}
exit($bad ? 2 : 0);
