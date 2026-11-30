<?php
declare(strict_types=1);
namespace App\Core;

final class Util
{
    public static function now(): string { return gmdate('Y-m-d H:i:s'); }
    public static function at(int $t): string { return gmdate('Y-m-d H:i:s', $t); }
    public static function json(mixed $v): string { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR); }
    public static function arr(?string $s): array { $v = json_decode((string) $s, true); return is_array($v) ? $v : []; }
    public static function like(string $s): string { return '%' . addcslashes($s, '\\%_') . '%'; }

    /** Digits only with country code, or null. A bare 10-digit number gets the workspace's default code. */
    public static function phone(string $s, string $cc = ''): ?string
    {
        $s = trim($s);
        if (!preg_match('/^\+?[\d\s().\-]+$/', $s)) return null;
        $intl = str_starts_with($s, '+') || str_starts_with($s, '00');
        $d = preg_replace('/\D/', '', $s);
        if (str_starts_with($s, '00')) $d = substr($d, 2);
        if (!$intl && $cc !== '') {
            $d = ltrim($d, '0');
            if (strlen($d) === 10) $d = $cc . $d;
        }
        return preg_match('/^[1-9]\d{7,14}$/', $d) ? $d : null;
    }

    public static function log(?int $wid, ?int $uid, string $action, ?string $entity = null, ?int $id = null, string $detail = ''): void
    {
        DB::insert('activity_logs', ['workspace_id' => $wid, 'user_id' => $uid, 'action' => $action, 'entity' => $entity, 'entity_id' => $id,
            'detail' => mb_substr($detail, 0, 255), 'ip' => $_SERVER['REMOTE_ADDR'] ?? null]);
    }

    public static function notify(int $wid, int $uid, string $type, string $body, ?string $link = null): void
    {
        $prefs = self::arr((string) DB::val('SELECT notification_prefs FROM users WHERE id=?', [$uid]));
        if (($prefs[$type] ?? true) === false) return;
        DB::insert('notifications', ['workspace_id' => $wid, 'user_id' => $uid, 'type' => $type, 'body' => mb_substr($body, 0, 255), 'link' => $link]);
    }

    public static function notifyManagers(int $wid, string $type, string $body, ?string $link = null): void
    {
        foreach (DB::col("SELECT user_id FROM workspace_members WHERE workspace_id=? AND role<>'agent'", [$wid]) as $u) self::notify($wid, (int) $u, $type, $body, $link);
    }

    /** Streams CSV; cells that a spreadsheet would run as formulas are neutralised. */
    public static function csv(string $name, array $head, iterable $rows): void
    {
        header('Content-Type: text/csv; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"$name.csv\"");
        header('Cache-Control: no-store');
        $o = fopen('php://output', 'w');
        fputcsv($o, $head, ',', '"', '');
        foreach ($rows as $row) fputcsv($o, array_map(fn($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : (string) $v, array_values($row)), ',', '"', '');
        fclose($o);
    }
}
