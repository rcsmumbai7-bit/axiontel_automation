<?php
declare(strict_types=1);
namespace App\Core;

final class Response
{
    public static function json(mixed $data, string $message = 'Operation successful', int $status = 200, ?array $errors = null): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo json_encode(['success' => $status < 400, 'message' => $message, 'data' => $data, 'errors' => $errors], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
