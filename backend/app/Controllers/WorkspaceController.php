<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{ApiException, Auth, Config, DB, Request, Util};
use App\Services\{Mailer, Usage};
use App\Validators\V;

final class WorkspaceController
{
    public function show(Request $r): array
    {
        $w = DB::one('SELECT * FROM workspaces WHERE id=?', [$r->wid]);
        $w['business_hours'] = (object) Util::arr($w['business_hours']);
        return $w;
    }

    public function update(Request $r): array
    {
        $v = new V($r->body());
        $set = ['name' => $v->str('name', 120), 'industry' => $v->opt('industry', 80), 'website' => $v->opt('website', 255), 'email' => $v->email('email', false), 'phone' => $v->opt('phone', 32),
            'address' => $v->opt('address', 255), 'timezone' => $v->in('timezone', \DateTimeZone::listIdentifiers(), 'Asia/Kolkata'), 'default_country_code' => $v->str('default_country_code', 4)];
        if (!preg_match('/^[1-9]\d{0,3}$/', $set['default_country_code'])) $v->err('default_country_code', 'Digits only, such as 91');
        if ($set['website'] && !preg_match('#^https?://#i', $set['website'])) $v->err('website', 'Start with http:// or https://');
        $h = [];
        foreach ($v->list('business_hours') as $d => $x) {
            if (!preg_match('/^[1-7]$/', (string) $d) || !is_array($x) || count($x) !== 2 || !preg_match('/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/', implode('-', array_map('strval', array_filter($x, 'is_scalar')))) || $x[0] >= $x[1]) { $v->err('business_hours', 'Closing time must be after opening time'); break; }
            $h[(string) $d] = [$x[0], $x[1]];
        }
        $v->done();
        DB::update('workspaces', $set + ['business_hours' => $h ? Util::json((object) $h) : null], 'id=?', [$r->wid]);
        Util::log($r->wid, $r->uid(), 'workspace_updated');
        return [];
    }

    public function members(Request $r): array
    {
        return ['members' => DB::all('SELECT u.id,u.name,u.email,m.role,m.created_at FROM workspace_members m JOIN users u ON u.id=m.user_id WHERE m.workspace_id=? ORDER BY u.name', [$r->wid]),
            'invitations' => $r->can('admin') ? DB::all('SELECT id,email,role,expires_at FROM workspace_invitations WHERE workspace_id=? AND accepted_at IS NULL ORDER BY id DESC', [$r->wid]) : []];
    }

    public function invite(Request $r): array
    {
        $v = new V($r->body());
        $email = $v->email('email'); $role = $v->in('role', ['admin', 'manager', 'agent']);
        $v->done();
        \App\Core\RateLimit::hit("invites|{$r->wid}", 30, 3600);
        if ($role === 'admin' && !$r->can('owner')) throw new ApiException(403, 'Only the owner can invite admins');
        if (DB::val('SELECT 1 FROM workspace_members m JOIN users u ON u.id=m.user_id WHERE m.workspace_id=? AND u.email=?', [$r->wid, $email])) throw new ApiException(422, 'Already a member', ['email' => 'Already a member']);
        $old = DB::one('SELECT * FROM workspace_invitations WHERE workspace_id=? AND email=?', [$r->wid, $email]);
        if ($old && Auth::RANK[$old['role']] >= Auth::RANK[$r->role]) throw new ApiException(403, 'You cannot change this invitation');
        $t = bin2hex(random_bytes(32));
        DB::tx(function () use ($r, $old, $email, $role, $t) {
            if (!$old) Usage::need($r->wid, 'member');
            DB::exec('INSERT INTO workspace_invitations (workspace_id,email,role,token_hash,invited_by,expires_at) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE role=VALUES(role),token_hash=VALUES(token_hash),invited_by=VALUES(invited_by),expires_at=VALUES(expires_at)',
            [$r->wid, $email, $role, hash('sha256', $t), $r->uid(), Util::at(time() + 7 * 86400)]);
        });
        Mailer::send($email, 'You are invited to AXIONTEL Automation', "You have been invited to join a workspace on AXIONTEL Automation.\n\n" . Config::get('app_url') . "/accept-invite/#token=$t\n\nThe link works for 7 days.");
        Util::log($r->wid, $r->uid(), 'member_invited', null, null, "$email as $role");
        return [];
    }

    public function cancelInvite(Request $r): array
    {
        V::own('workspace_invitations', $r->id(), $r->wid);
        DB::exec('DELETE FROM workspace_invitations WHERE id=? AND workspace_id=?', [$r->id(), $r->wid]);
        return [];
    }

    private static function target(Request $r): array
    {
        $m = DB::one('SELECT * FROM workspace_members WHERE workspace_id=? AND user_id=?', [$r->wid, $r->id()]) ?? throw new ApiException(404, 'Member not found');
        // Nobody can act on an equal or higher role, so the owner can never be removed or demoted.
        if (Auth::RANK[$m['role']] >= Auth::RANK[$r->role]) throw new ApiException(403, 'You cannot change this member');
        return $m;
    }

    public function setRole(Request $r): array
    {
        $m = self::target($r);
        $v = new V($r->body());
        $role = $v->in('role', ['admin', 'manager', 'agent']);
        $v->done();
        if (Auth::RANK[$role] >= Auth::RANK[$r->role]) throw new ApiException(403, 'You cannot grant that role');
        DB::update('workspace_members', ['role' => $role], 'id=?', [$m['id']]);
        Util::log($r->wid, $r->uid(), 'role_changed', 'user', $r->id(), $role);
        return [];
    }

    public function removeMember(Request $r): array
    {
        $m = self::target($r);
        DB::tx(function () use ($r, $m) {
            DB::exec('DELETE FROM workspace_members WHERE id=?', [$m['id']]);
            DB::exec('UPDATE conversations SET assigned_user_id=NULL WHERE workspace_id=? AND assigned_user_id=?', [$r->wid, $r->id()]);
            DB::exec('UPDATE sessions SET workspace_id=NULL WHERE user_id=? AND workspace_id=?', [$r->id(), $r->wid]);
            Util::log($r->wid, $r->uid(), 'member_removed', 'user', $r->id());
        });
        return [];
    }

    public function subscription(Request $r): array
    {
        $s = DB::one('SELECT plan,status,message_limit,contact_limit,member_limit,period_ends_at FROM subscriptions WHERE workspace_id=?', [$r->wid]);
        return $s + ['messages_used' => Usage::messages($r->wid), 'contacts_used' => Usage::contacts($r->wid), 'members_used' => Usage::members($r->wid)];
    }

    public function activity(Request $r): array
    {
        return DB::all('SELECT a.id,a.action,a.entity,a.entity_id,a.detail,a.ip,a.created_at,u.name user_name FROM activity_logs a LEFT JOIN users u ON u.id=a.user_id WHERE a.workspace_id=? ORDER BY a.id DESC LIMIT 100', [$r->wid]);
    }

    public function notifications(Request $r): array
    {
        return ['items' => DB::all('SELECT id,type,body,link,read_at,created_at FROM notifications WHERE user_id=? AND workspace_id=? ORDER BY id DESC LIMIT 30', [$r->uid(), $r->wid]),
            'unread' => (int) DB::val('SELECT COUNT(*) FROM notifications WHERE user_id=? AND workspace_id=? AND read_at IS NULL', [$r->uid(), $r->wid])];
    }

    public function readNotifications(Request $r): array
    {
        DB::exec('UPDATE notifications SET read_at=? WHERE user_id=? AND workspace_id=? AND read_at IS NULL', [Util::now(), $r->uid(), $r->wid]);
        return [];
    }
}
