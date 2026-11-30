<?php
declare(strict_types=1);
namespace App\Core;

use App\Controllers\WebhookController;
use App\Middleware\Guard;

final class Kernel
{
    public static function handle(): void
    {
        try {
            $path = rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
            $r = new Request($_SERVER['REQUEST_METHOD'] ?? 'GET', $path);
            if (Config::get('env') !== 'local' && (($_SERVER['HTTPS'] ?? 'off') === 'off' || $_SERVER['HTTPS'] === '') && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') !== 'https') {
                throw new ApiException(403, 'HTTPS is required');
            }
            if ($path === '/api/webhooks/whatsapp') { (new WebhookController())->handle($r); return; }
            if (!str_starts_with($path, '/api/v1/')) throw new ApiException(404, 'Not found');
            $sub = substr($path, 7);
            $seen = false;
            foreach (require BASE . '/routes/api.php' as [$method, $pattern, $handler, $need]) {
                if (!preg_match('#^' . preg_replace('/\{(\w+)\}/', '(?<$1>\d{1,18})', $pattern) . '$#', $sub, $m)) continue;
                $seen = true;
                if ($method !== $r->method) continue;
                $r->params = $m;
                Guard::check($r, $need);
                [$class, $fn] = $handler;
                $out = (new $class())->$fn($r);
                // A handler that already streamed its output returns false.
                if ($out !== false) Response::json($out);
                return;
            }
            throw new ApiException($seen ? 405 : 404, $seen ? 'Method not allowed' : 'Not found');
        } catch (ApiException $e) {
            Response::json(null, $e->getMessage(), $e->status, $e->errors);
        } catch (\Throwable $e) {
            Log::exception($e);
            Response::json(null, 'Something went wrong. Please try again.', 500);
        }
    }
}
