<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
$n = App\Core\DB::exec('UPDATE users SET is_super_admin=1 WHERE email=? AND email_verified_at IS NOT NULL', [mb_strtolower($argv[1] ?? '')]);
echo $n ? "promoted\n" : "no verified, non-admin user with that email\n";
exit($n ? 0 : 1);
