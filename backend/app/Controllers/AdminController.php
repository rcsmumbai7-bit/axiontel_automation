<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{ApiException, DB, Request, Util};
use App\Validators\V;

final class AdminController
{
    public function overview(Request $r): array
    {
        return ['workspaces' => (int) DB::val('SELECT COUNT(*) FROM workspaces'), 'users' => (int) DB::val('SELECT COUNT(*) FROM users'),
            'queue' => DB::all('SELECT status,COUNT(*) n FROM message_queue GROUP BY status'),
            'oldest_pending' => DB::val("SELECT MIN(next_attempt_at) FROM message_queue WHERE status='pending'"),
            'failed_jobs' => DB::all("SELECT id,job_type,workspace_id,retry_count,last_error,updated_at FROM message_queue WHERE status='failed' ORDER BY id DESC LIMIT 20"),
            'webhooks' => DB::all('SELECT status,COUNT(*) n,MAX(created_at) last_at FROM webhook_events GROUP BY status')];
    }

    public function workspaces(Request $r): array
    {
        return DB::all("SELECT w.id,w.name,w.status,w.created_at,s.plan,s.status sub_status,s.message_limit,s.contact_limit,s.member_limit,s.period_ends_at,
            (SELECT COUNT(*) FROM workspace_members m WHERE m.workspace_id=w.id) members,(SELECT COUNT(*) FROM contacts c WHERE c.workspace_id=w.id) contacts,
            (SELECT COUNT(*) FROM messages g WHERE g.workspace_id=w.id AND g.direction='out' AND g.status NOT IN ('failed','cancelled') AND g.created_at>=?) messages FROM workspaces w LEFT JOIN subscriptions s ON s.workspace_id=w.id ORDER BY w.id DESC LIMIT 500", [gmdate('Y-m-01 00:00:00')]);
    }

    public function updateWorkspace(Request $r): array
    {
        if (!DB::val('SELECT 1 FROM workspaces WHERE id=?', [$r->id()])) throw new ApiException(404, 'Not found');
        $v = new V($r->body());
        $st = $v->in('status', ['active', 'suspended']);
        $sub = ['plan' => $v->str('plan', 40), 'status' => $v->in('sub_status', ['trialing', 'active', 'past_due', 'cancelled']), 'message_limit' => $v->int('message_limit', 0, 100000000), 'contact_limit' => $v->int('contact_limit', 0, 100000000), 'member_limit' => $v->int('member_limit', 1, 100000)];
        $v->done();
        DB::tx(function () use ($r, $st, $sub) {
            DB::update('workspaces', ['status' => $st], 'id=?', [$r->id()]);
            DB::update('subscriptions', $sub, 'workspace_id=?', [$r->id()]);
            Util::log($r->id(), $r->uid(), 'admin_updated_workspace', null, null, Util::json([$st, $sub['plan'], $sub['status']]));
        });
        return [];
    }
}
