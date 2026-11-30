<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
try {
    // Optional: process_queue.php already does this every 10 seconds.
    App\Services\Worker::exclusive('queue', [App\Services\Worker::class, 'schedule']);
} catch (Throwable $e) {
    App\Core\Log::exception($e);
    fwrite(STDERR, "cron failed; see storage/logs\n");
    exit(1);
}
