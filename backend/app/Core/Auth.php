<?php
declare(strict_types=1);
namespace App\Core;

final class Auth
{
    public const COOKIE = 'axiontel_session';
    public const RANK = ['' => 0, 'agent' => 1, 'manager' => 2, 'admin' => 3, 'owner' => 4];
    private const TTL = 14 * 86400;

    private static function cookie(string $v, int $exp): void
    {
        setcookie(self::COOKIE, $v, ['expires' => $exp, 'path' => '/api/', 'secure' => Config::get('env') !== 'local', 'httponly' => true, 'samesite' => 'Lax']);
    }

    public static function login(int $uid, Request $r): void
    {
        $t = bin2hex(random_bytes(32));
        DB::insert('sessions', ['token_hash' => hash('sha256', $t), 'user_id' => $uid, 'csrf_token' => bin2hex(random_bytes(32)),
            'workspace_id' => DB::val('SELECT workspace_id FROM workspace_members WHERE user_id=? ORDER BY id LIMIT 1', [$uid]), 'ip' => $r->ip(),
            'user_agent' => mb_substr(mb_scrub($r->header('User-Agent')), 0, 255), 'last_seen_at' => Util::now(), 'expires_at' => Util::at(time() + self::TTL)]);
        self::cookie($t, time() + self::TTL);
    }

    public static function logout(Request $r): void
    {
        if ($r->session) DB::exec('DELETE FROM sessions WHERE id=?', [$r->session['id']]);
        self::cookie('', 1);
    }

    /** Workspace and role always come from the session and membership rows, never from the client. */
    public static function load(Request $r): void
    {
        $t = $_COOKIE[self::COOKIE] ?? '';
        if (!is_string($t) || !preg_match('/^[a-f0-9]{64}$/', $t)) return;
        $s = DB::one('SELECT * FROM sessions WHERE token_hash=? AND expires_at>?', [hash('sha256', $t), Util::now()]);
        if (!$s) return;
        $u = DB::one("SELECT * FROM users WHERE id=? AND status='active'", [$s['user_id']]);
        if (!$u) return;
        if (strtotime($s['last_seen_at'] . ' UTC') < time() - 60) DB::update('sessions', ['last_seen_at' => Util::now()], 'id=?', [$s['id']]);
        $r->session = $s;
        $r->user = $u;
        if ($s['workspace_id']) {
            $m = DB::one("SELECT m.role FROM workspace_members m JOIN workspaces w ON w.id=m.workspace_id WHERE m.workspace_id=? AND m.user_id=? AND w.status='active'", [$s['workspace_id'], $u['id']]);
            if ($m) {
                $r->wid = (int) $s['workspace_id'];
                $r->role = $m['role'];
            }
        }
    }
}
