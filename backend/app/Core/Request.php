<?php
declare(strict_types=1);
namespace App\Core;

final class Request
{
    public array $params = [];
    public ?array $user = null;
    public ?array $session = null;
    public ?int $wid = null;
    public ?string $role = null;
    private ?array $body = null;

    public function __construct(public string $method, public string $path) {}

    public function header(string $h): string { return (string) ($_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $h))] ?? ''); }
    // REMOTE_ADDR only: forwarded headers are client-controlled.
    public function ip(): string { return (string) ($_SERVER['REMOTE_ADDR'] ?? ''); }

    public function body(): array
    {
        if ($this->body === null) {
            if (str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data')) return $this->body = $_POST;
            $raw = (string) file_get_contents('php://input');
            $d = $raw === '' ? [] : json_decode($raw, true);
            if (!is_array($d)) throw new ApiException(400, 'Request body must be a JSON object');
            $this->body = $d;
        }
        return $this->body;
    }

    public function id(string $k = 'id'): int { return (int) $this->params[$k]; }
    public function uid(): int { return (int) $this->user['id']; }
    public function q(string $k, string $default = ''): string { $v = $_GET[$k] ?? $default; return is_string($v) ? trim($v) : $default; }
    public function can(string $role): bool { return Auth::RANK[$this->role ?? ''] >= Auth::RANK[$role]; }

    /** @return array{int,int,int} page, per page, offset */
    public function paging(int $def = 25): array
    {
        $p = max(1, min(100000, (int) $this->q('page', '1')));
        $n = max(1, min(100, (int) $this->q('per_page', (string) $def)));
        return [$p, $n, ($p - 1) * $n];
    }
}
