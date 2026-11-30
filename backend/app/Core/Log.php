<?php
declare(strict_types=1);
namespace App\Core;

final class Log
{
    /** Never pass tokens, secrets or message bodies here. */
    public static function write(string $level, string $msg, array $ctx = []): void
    {
        @file_put_contents(STORAGE . '/logs/' . gmdate('Y-m-d') . '.log', gmdate('c') . " [$level] $msg " . ($ctx ? json_encode($ctx) : '') . "\n", FILE_APPEND | LOCK_EX);
    }

    public static function exception(\Throwable $e): void
    {
        self::write('error', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300), ['at' => basename($e->getFile()) . ':' . $e->getLine()]);
    }
}
