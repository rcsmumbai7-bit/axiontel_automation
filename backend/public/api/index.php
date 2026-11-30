<?php
declare(strict_types=1);
// On shared hosting the private backend lives outside the web root; backend-path.php returns its absolute path.
$base = is_file(__DIR__ . '/backend-path.php') ? require __DIR__ . '/backend-path.php' : dirname(__DIR__, 2);
require $base . '/app/bootstrap.php';
App\Core\Kernel::handle();
