<?php
declare(strict_types=1);
date_default_timezone_set('UTC');
ini_set('display_errors', PHP_SAPI === 'cli' ? 'stderr' : '0');
define('BASE', dirname(__DIR__));
define('STORAGE', getenv('AXIONTEL_STORAGE') ?: BASE . '/storage');
spl_autoload_register(function (string $c): void {
    if (str_starts_with($c, 'App\\')) {
        $f = BASE . '/app/' . str_replace('\\', '/', substr($c, 4)) . '.php';
        if (is_file($f)) require $f;
    }
});
set_error_handler(function (int $no, string $msg, string $file, int $line): bool {
    if (error_reporting() & $no) throw new ErrorException($msg, 0, $no, $file, $line);
    return false;
});
