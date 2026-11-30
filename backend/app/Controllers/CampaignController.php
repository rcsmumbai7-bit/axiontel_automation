<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{ApiException, DB, Request, Util};
use App\Services\{CampaignService, Template};
use App\Validators\V;

final class CampaignController
{
    public function index(Request $r): array
    {
        [$p, $n, $o] = $r->paging();
        $rows = DB::all("SELECT c.id,c.name,c.status,c.pause_reason,c.scheduled_at,c.started_at,c.created_at,t.name template FROM campaigns c JOIN message_templates t ON t.id=c.template_id WHERE c.workspace_id=? ORDER BY c.id DESC LIMIT $n OFFSET $o", [$r->wid]);
        return ['items' => array_map(fn($c) => $c + ['stats' => CampaignService::stats((int) $c['id'])], $rows), 'total' => (int) DB::val('SELECT COUNT(*) FROM campaigns WHERE workspace_id=?', [$r->wid]), 'page' => $p, 'per_page' => $n];
    }

    public function show(Request $r): array
    {
        $c = V::own('campaigns', $r->id(), $r->wid);
        $c['audience'] = Util::arr($c['audience']);
        $c['variables'] = (object) Util::arr($c['variables']);
        $c['stats'] = CampaignService::stats((int) $c['id']);
        $c['template'] = DB::val('SELECT name FROM message_templates WHERE id=?', [$c['template_id']]);
        $c['number'] = DB::val('SELECT display_number FROM whatsapp_numbers WHERE id=?', [$c['number_id']]);
        $c['problems'] = DB::all("SELECT ct.name,ct.phone,COALESCE(m.error_message,r.error) reason,m.error_code,IF(m.status='failed','failed','skipped') kind FROM campaign_recipients r JOIN contacts ct ON ct.id=r.contact_id LEFT JOIN messages m ON m.id=r.message_id
            WHERE r.campaign_id=? AND (r.status='skipped' OR m.status='failed') ORDER BY r.id LIMIT 200", [$c['id']]);
        return $c;
    }

    private static function parse(Request $r): array
    {
        $v = new V($r->body());
        $name = $v->str('name');
        $num = $v->int('number_id', 1, PHP_INT_MAX); $tid = $v->int('template_id', 1, PHP_INT_MAX);
        $in = $v->list('audience');
        $av = new V($in);
        $aud = ['tag_ids' => $av->ids('tag_ids'), 'contact_ids' => array_slice($av->ids('contact_ids'), 0, 5000), 'search' => $av->str('search', 100, false)];
        $av->done();
        $v->done();
        $n = V::own('whatsapp_numbers', $num, $r->wid);
        $t = V::own('message_templates', $tid, $r->wid);
        if ($t['whatsapp_account_id'] !== $n['whatsapp_account_id']) throw new ApiException(422, 'Template and number belong to different WhatsApp accounts');
        if ($t['status'] !== 'APPROVED') throw new ApiException(422, 'Only approved templates can be used');
        return [['name' => $name, 'number_id' => $num, 'template_id' => $tid, 'audience' => Util::json($aud), 'variables' => Util::json((object) Template::checkMapping($t, $v->list('variables')))], $aud, $t];
    }

    /** Audience size and a rendered sample, without saving. */
    public function preview(Request $r): array
    {
        [$row, $aud, $t] = self::parse($r);
        [$w, $p] = CampaignService::audience($r->wid, $aud);
        $c = DB::one("SELECT c.* FROM contacts c WHERE $w ORDER BY c.id LIMIT 1", $p);
        $sample = null;
        if ($c) try { $sample = Template::build($t, Util::arr($row['variables']), $c)[1]; } catch (ApiException $e) { $sample = $e->getMessage(); }
        return ['count' => (int) DB::val("SELECT COUNT(*) FROM contacts c WHERE $w", $p), 'sample' => $sample, 'sample_contact' => $c['name'] ?? null];
    }

    public function create(Request $r): array
    {
        [$row] = self::parse($r);
        $id = DB::insert('campaigns', $row + ['workspace_id' => $r->wid, 'created_by' => $r->uid()]);
        Util::log($r->wid, $r->uid(), 'campaign_created', 'campaign', $id);
        return ['id' => $id];
    }

    public function update(Request $r): array
    {
        $c = V::own('campaigns', $r->id(), $r->wid);
        [$row] = self::parse($r);
        if ($c['status'] !== 'draft' || (!DB::update('campaigns', $row, "id=? AND status='draft'", [$c['id']]) && DB::val('SELECT status FROM campaigns WHERE id=?', [$c['id']]) !== 'draft')) throw new ApiException(409, 'Only draft campaigns can be edited');
        return [];
    }

    /** {action: start|schedule|pause|resume|cancel, scheduled_at: ISO 8601 with offset} */
    public function action(Request $r): array
    {
        $c = V::own('campaigns', $r->id(), $r->wid);
        $v = new V($r->body());
        $act = $v->in('action', ['start', 'schedule', 'pause', 'resume', 'cancel']);
        $v->done();
        $ok = 1;
        switch ($act) {
            case 'start': CampaignService::start($c); break;
            case 'schedule':
                $at = strtotime($v->str('scheduled_at', 40));
                if (!$at || $at < time() - 60 || $at > time() + 180 * 86400) throw new ApiException(422, 'Choose a future date within 180 days', ['scheduled_at' => 'Choose a future date']);
                $ok = DB::exec("UPDATE campaigns SET status='scheduled',scheduled_at=?,pause_reason=NULL WHERE id=? AND status IN ('draft','scheduled')", [Util::at($at), $c['id']]);
                if (!$ok && $c['status'] === 'scheduled') $ok = 1;
                break;
            case 'pause': $ok = DB::exec("UPDATE campaigns SET status='paused',pause_reason='Paused by user' WHERE id=? AND status IN ('running','scheduled')", [$c['id']]); break;
            case 'resume':
                // A scheduled campaign that was paused has not started yet, so it goes back to its schedule.
                $ok = DB::exec("UPDATE campaigns SET status=IF(started_at IS NULL,IF(scheduled_at IS NULL,'draft','scheduled'),'running'),pause_reason=NULL WHERE id=? AND status='paused'", [$c['id']]); break;
            case 'cancel': CampaignService::cancel((int) $c['id']); break;
        }
        if (!$ok) throw new ApiException(409, "A {$c['status']} campaign cannot do that");
        Util::log($r->wid, $r->uid(), "campaign_$act", 'campaign', (int) $c['id']);
        return ['status' => DB::val('SELECT status FROM campaigns WHERE id=?', [$c['id']])];
    }

    public function export(Request $r): bool
    {
        $c = V::own('campaigns', $r->id(), $r->wid);
        Util::csv("campaign-{$c['id']}", ['name', 'phone', 'recipient_status', 'message_status', 'sent_at', 'delivered_at', 'read_at', 'error_code', 'error'],
            DB::all('SELECT ct.name,ct.phone,r.status rs,m.status ms,m.sent_at,m.delivered_at,m.read_at,m.error_code,COALESCE(m.error_message,r.error) FROM campaign_recipients r JOIN contacts ct ON ct.id=r.contact_id LEFT JOIN messages m ON m.id=r.message_id WHERE r.campaign_id=? ORDER BY r.id', [$c['id']]));
        return false;
    }
}
