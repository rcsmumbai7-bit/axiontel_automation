<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{ApiException, Auth, Config, DB, RateLimit, Request, Util};
use App\Services\{Mailer, Usage};
use App\Validators\V;

final class AuthController
{
    // Compared against when the account does not exist, so timing does not reveal it.
    private const DUMMY = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';

    private static function token(int $uid, string $kind, int $ttl): string
    {
        $t = bin2hex(random_bytes(32));
        DB::exec('UPDATE password_resets SET used_at=? WHERE user_id=? AND kind=? AND used_at IS NULL', [Util::now(), $uid, $kind]);
        DB::insert('password_resets', ['user_id' => $uid, 'kind' => $kind, 'token_hash' => hash('sha256', $t), 'expires_at' => Util::at(time() + $ttl)]);
        return $t;
    }

    private static function redeem(string $t, string $kind): int
    {
        $h = hash('sha256', $t);
        // The conditional UPDATE makes the token single-use even under concurrent requests.
        if (!DB::exec('UPDATE password_resets SET used_at=? WHERE token_hash=? AND kind=? AND used_at IS NULL AND expires_at>?', [Util::now(), $h, $kind, Util::now()])) throw new ApiException(422, 'This link is invalid or has expired');
        return (int) DB::val('SELECT user_id FROM password_resets WHERE token_hash=?', [$h]);
    }

    private static function sendVerify(int $uid, string $email): void
    {
        $t = self::token($uid, 'verify', 86400);
        Mailer::send($email, 'Verify your AXIONTEL Automation email', "Confirm your email address:\n\n" . Config::get('app_url') . "/verify-email/#token=$t\n\nThe link works for 24 hours.");
    }

    public function register(Request $r): array
    {
        RateLimit::hit('register|' . $r->ip(), 10, 3600);
        $v = new V($r->body());
        $name = $v->str('name', 120); $email = $v->email('email'); $pw = $v->password('password');
        $v->done();
        RateLimit::hit("register|$email", 3, 3600); // counted for every address alike, so it reveals nothing
        $hash = password_hash($pw, PASSWORD_DEFAULT);
        $id = DB::tryInsert('users', ['name' => $name, 'email' => $email, 'password_hash' => $hash]);
        // Same answer either way, so registration cannot be used to find accounts.
        if ($id) self::sendVerify($id, $email);
        elseif ($u = DB::one("SELECT id FROM users WHERE email=? AND email_verified_at IS NULL AND status='active'", [$email])) {
            // A reset link, not a verify link: someone else may have set the first password, and verifying would hand them the account.
            $t = self::token((int) $u['id'], 'reset', 3600);
            Mailer::send($email, 'Finish creating your AXIONTEL Automation account', "Choose a password to finish:\n\n" . Config::get('app_url') . "/reset-password/#token=$t\n\nThe link works for 1 hour.");
        } else Mailer::send($email, 'You already have an AXIONTEL Automation account', "Someone tried to register with this address. Sign in or reset your password:\n\n" . Config::get('app_url') . '/login/');
        return ['email' => $email];
    }

    public function resend(Request $r): array
    {
        $v = new V($r->body());
        $email = $v->email('email');
        $v->done();
        RateLimit::hit("resend|$email", 3, 3600);
        RateLimit::hit('resend-ip|' . $r->ip(), 20, 3600);
        $u = DB::one('SELECT id FROM users WHERE email=? AND email_verified_at IS NULL', [$email]);
        if ($u) self::sendVerify((int) $u['id'], $email);
        return [];
    }

    public function verify(Request $r): array
    {
        RateLimit::hit('verify|' . $r->ip(), 30, 3600);
        $uid = self::redeem((new V($r->body()))->raw('token'), 'verify');
        DB::update('users', ['email_verified_at' => Util::now()], 'id=?', [$uid]);
        return [];
    }

    public function login(Request $r): array
    {
        $v = new V($r->body());
        $email = $v->email('email'); $pw = $v->raw('password');
        $v->done();
        RateLimit::hit('login-ip|' . $r->ip(), 50, 900);
        RateLimit::hit("login|$email|" . $r->ip(), 8, 900);
        RateLimit::hit("login-all|$email", 60, 900);
        $u = DB::one('SELECT * FROM users WHERE email=?', [$email]);
        $ok = password_verify($pw, $u['password_hash'] ?? self::DUMMY);
        if (!$u || !$ok || $u['status'] !== 'active') throw new ApiException(401, 'Email or password is incorrect');
        if (!$u['email_verified_at']) throw new ApiException(403, 'Please verify your email first', ['email' => 'unverified']);
        if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) DB::update('users', ['password_hash' => password_hash($pw, PASSWORD_DEFAULT)], 'id=?', [$u['id']]);
        Auth::login((int) $u['id'], $r);
        Util::log(null, (int) $u['id'], 'login');
        return [];
    }

    public function logout(Request $r): array { Auth::logout($r); return []; }

    public function forgot(Request $r): array
    {
        $v = new V($r->body());
        $email = $v->email('email');
        $v->done();
        RateLimit::hit('forgot-ip|' . $r->ip(), 20, 3600);
        RateLimit::hit("forgot|$email", 3, 3600);
        $u = DB::one("SELECT * FROM users WHERE email=? AND status='active'", [$email]);
        if ($u) {
            $t = self::token((int) $u['id'], 'reset', 3600);
            Mailer::send($email, 'Reset your AXIONTEL Automation password', "Choose a new password:\n\n" . Config::get('app_url') . "/reset-password/#token=$t\n\nThe link works for 1 hour. Ignore this email if you did not ask for it.");
        }
        return [];
    }

    public function reset(Request $r): array
    {
        RateLimit::hit('reset|' . $r->ip(), 20, 3600);
        $v = new V($r->body());
        $pw = $v->password('password');
        $v->done();
        DB::tx(function () use ($v, $pw) {
            $uid = self::redeem($v->raw('token'), 'reset');
            // Receiving the email also proves ownership of the address.
            DB::exec('UPDATE users SET password_hash=?,email_verified_at=COALESCE(email_verified_at,?) WHERE id=?', [password_hash($pw, PASSWORD_DEFAULT), Util::now(), $uid]);
            DB::exec('DELETE FROM sessions WHERE user_id=?', [$uid]);
        });
        return [];
    }

    public function me(Request $r): ?array
    {
        if (!$r->user) return null;
        $u = $r->user;
        return ['user' => ['id' => (int) $u['id'], 'name' => $u['name'], 'email' => $u['email'], 'is_super_admin' => (bool) $u['is_super_admin'], 'notification_prefs' => (object) Util::arr($u['notification_prefs'])],
            'csrf' => $r->session['csrf_token'], 'role' => $r->role,
            'workspace' => $r->wid ? DB::one('SELECT id,name,timezone FROM workspaces WHERE id=?', [$r->wid]) : null,
            'workspaces' => DB::all("SELECT w.id,w.name,m.role FROM workspace_members m JOIN workspaces w ON w.id=m.workspace_id WHERE m.user_id=? AND w.status='active' ORDER BY w.name", [$u['id']])];
    }

    public function profile(Request $r): array
    {
        $v = new V($r->body());
        $set = ['name' => $v->str('name', 120)];
        $v->done();
        if ($v->has('notification_prefs')) {
            $p = $v->list('notification_prefs');
            $set['notification_prefs'] = Util::json(array_map('boolval', array_intersect_key($p, array_flip(['message', 'assignment', 'campaign', 'template', 'automation']))));
        }
        DB::update('users', $set, 'id=?', [$r->uid()]);
        return [];
    }

    public function password(Request $r): array
    {
        RateLimit::hit('pw|' . $r->uid(), 10, 900);
        $v = new V($r->body());
        $pw = $v->password('password');
        if (!password_verify($v->raw('current'), $r->user['password_hash'])) $v->err('current', 'Current password is incorrect');
        $v->done();
        DB::update('users', ['password_hash' => password_hash($pw, PASSWORD_DEFAULT)], 'id=?', [$r->uid()]);
        DB::exec('DELETE FROM sessions WHERE user_id=? AND id<>?', [$r->uid(), $r->session['id']]);
        Util::log(null, $r->uid(), 'password_changed');
        return [];
    }

    public function sessions(Request $r): array
    {
        return array_map(fn($s) => ['current' => $s['id'] === $r->session['id']] + $s, DB::all('SELECT id,ip,user_agent,last_seen_at,created_at FROM sessions WHERE user_id=? AND expires_at>? ORDER BY last_seen_at DESC', [$r->uid(), Util::now()]));
    }

    public function revoke(Request $r): array { DB::exec('DELETE FROM sessions WHERE id=? AND user_id=?', [$r->id(), $r->uid()]); return []; }

    public function switchWorkspace(Request $r): array
    {
        $wid = (new V($r->body()))->int('workspace_id', 1, PHP_INT_MAX);
        if (!DB::val("SELECT 1 FROM workspace_members m JOIN workspaces w ON w.id=m.workspace_id WHERE m.user_id=? AND w.id=? AND w.status='active'", [$r->uid(), $wid])) throw new ApiException(404, 'Workspace not found');
        DB::update('sessions', ['workspace_id' => $wid], 'id=?', [$r->session['id']]);
        return [];
    }

    public function createWorkspace(Request $r): array
    {
        RateLimit::hit('ws|' . $r->uid(), 5, 86400);
        $v = new V($r->body());
        $name = $v->str('name', 120); $tz = $v->in('timezone', \DateTimeZone::listIdentifiers(), 'Asia/Kolkata');
        $v->done();
        $id = DB::tx(function () use ($r, $name, $tz) {
            $id = DB::insert('workspaces', ['name' => $name, 'timezone' => $tz, 'email' => $r->user['email']]);
            DB::insert('workspace_members', ['workspace_id' => $id, 'user_id' => $r->uid(), 'role' => 'owner']);
            DB::insert('subscriptions', ['workspace_id' => $id, 'period_ends_at' => Util::at(time() + 14 * 86400)]);
            DB::update('sessions', ['workspace_id' => $id], 'id=?', [$r->session['id']]);
            Util::log($id, $r->uid(), 'workspace_created');
            return $id;
        });
        return ['id' => $id];
    }

    public function acceptInvite(Request $r): array
    {
        RateLimit::hit('invite|' . $r->uid(), 20, 3600);
        $h = hash('sha256', (new V($r->body()))->raw('token'));
        return DB::tx(function () use ($r, $h) {
            $i = DB::one('SELECT * FROM workspace_invitations WHERE token_hash=? AND accepted_at IS NULL AND expires_at>? FOR UPDATE', [$h, Util::now()]) ?? throw new ApiException(422, 'This invitation is invalid or has expired');
            if ($i['email'] !== $r->user['email']) throw new ApiException(403, 'This invitation was sent to a different email address');
            DB::tryInsert('workspace_members', ['workspace_id' => $i['workspace_id'], 'user_id' => $r->uid(), 'role' => $i['role']]);
            DB::exec('DELETE FROM workspace_invitations WHERE id=?', [$i['id']]);
            DB::update('sessions', ['workspace_id' => $i['workspace_id']], 'id=?', [$r->session['id']]);
            Util::log((int) $i['workspace_id'], $r->uid(), 'invite_accepted');
            return ['workspace_id' => (int) $i['workspace_id']];
        });
    }
}
