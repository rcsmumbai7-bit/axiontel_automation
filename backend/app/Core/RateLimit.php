<?php
declare(strict_types=1);
namespace App\Core;

final class RateLimit
{
    public static function hit(string $name, int $max, int $seconds): void
    {
        $k = hash('sha256', $name . '|' . intdiv(time(), $seconds));
        DB::exec('INSERT INTO rate_limits (bucket,hits,expires_at) VALUES (?,1,?) ON DUPLICATE KEY UPDATE hits=hits+1', [$k, gmdate('Y-m-d H:i:s', time() + $seconds)]);
        if ((int) DB::val('SELECT hits FROM rate_limits WHERE bucket=?', [$k]) > $max) {
            header('Retry-After: ' . ($seconds - time() % $seconds));
            throw new ApiException(429, 'Too many attempts. Please try again later.');
        }
    }
}
