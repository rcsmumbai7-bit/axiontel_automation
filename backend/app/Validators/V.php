<?php
declare(strict_types=1);
namespace App\Validators;

use App\Core\ApiException;
use App\Core\DB;

/** Reads typed fields from request input, collecting errors until done(). */
final class V
{
    private array $errors = [];
    public function __construct(private array $in) {}

    public function err(string $k, string $m): void { $this->errors[$k] ??= $m; }
    public function has(string $k): bool { return array_key_exists($k, $this->in); }

    public function str(string $k, int $max = 190, bool $req = true): string
    {
        $v = $this->in[$k] ?? '';
        if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) { $this->err($k, 'Must be text'); return ''; }
        $v = trim($v);
        if ($req && $v === '') $this->err($k, 'This field is required');
        if (mb_strlen($v) > $max) $this->err($k, "Must be at most $max characters");
        return $v;
    }
    public function opt(string $k, int $max = 190): ?string { $v = $this->str($k, $max, false); return $v === '' ? null : $v; }
    public function email(string $k, bool $req = true): ?string
    {
        $v = mb_strtolower($this->str($k, 190, $req));
        if ($v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) $this->err($k, 'Enter a valid email address');
        return $v === '' ? null : $v;
    }
    public function password(string $k): string
    {
        $v = $this->in[$k] ?? '';
        // bcrypt ignores everything past 72 bytes
        if (!is_string($v) || mb_strlen($v) < 10 || strlen($v) > 72) { $this->err($k, 'Use 10 to 72 characters'); return ''; }
        return $v;
    }
    public function raw(string $k): string { $v = $this->in[$k] ?? ''; return is_string($v) ? $v : ''; }
    public function in(string $k, array $set, ?string $def = null): string
    {
        $v = $this->in[$k] ?? $def;
        if (!is_string($v) || !in_array($v, $set, true)) { $this->err($k, 'Choose a valid option'); return $def ?? $set[0]; }
        return $v;
    }
    public function int(string $k, int $min, int $max, ?int $def = null): int
    {
        $v = filter_var($this->in[$k] ?? $def, FILTER_VALIDATE_INT);
        if ($v === false || $v < $min || $v > $max) { $this->err($k, "Must be a number from $min to $max"); return $min; }
        return $v;
    }
    public function bool(string $k): bool { return filter_var($this->in[$k] ?? false, FILTER_VALIDATE_BOOL); }
    public function list(string $k): array { $v = $this->in[$k] ?? []; if (!is_array($v)) { $this->err($k, 'Must be a list'); return []; } return $v; }
    public function ids(string $k): array { return array_values(array_unique(array_filter(array_map(fn($x) => is_scalar($x) ? (int) $x : 0, $this->list($k))))); }
    public function done(): void { if ($this->errors) throw new ApiException(422, 'Please correct the highlighted fields', $this->errors); }

    /** Fetch a row only if it belongs to this workspace. $table comes from code. */
    public static function own(string $table, int $id, int $wid): array
    {
        return DB::one("SELECT * FROM $table WHERE id=? AND workspace_id=?", [$id, $wid]) ?? throw new ApiException(404, 'Not found');
    }
}
