<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
try {
    App\Services\Worker::exclusive('maintenance', [App\Services\Worker::class, 'maintenance']);
} catch (Throwable $e) {
    App\Core\Log::exception($e);
    fwrite(STDERR, "cron failed; see storage/logs\n");
    exit(1);
}
