<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{ApiException, Config, DB, Util};

final class CampaignService
{
    /** Only opted-in contacts, narrowed by audience {tag_ids, contact_ids, search}. @return array{0:string,1:array} */
    public static function audience(int $wid, array $a): array
    {
        $w = "c.workspace_id=? AND c.opt_in_status='opted_in'";
        $p = [$wid];
        if ($a['contact_ids'] ?? []) { $w .= ' AND c.id IN (' . DB::in($a['contact_ids']) . ')'; array_push($p, ...$a['contact_ids']); }
        if ($a['tag_ids'] ?? []) { $w .= ' AND EXISTS (SELECT 1 FROM contact_tag_assignments x WHERE x.contact_id=c.id AND x.tag_id IN (' . DB::in($a['tag_ids']) . '))'; array_push($p, ...$a['tag_ids']); }
        if (($a['search'] ?? '') !== '') { $w .= ' AND (c.name LIKE ? OR c.company LIKE ?)'; array_push($p, Util::like($a['search']), Util::like($a['search'])); }
        return [$w, $p];
    }

    public static function start(array $c): void
    {
        DB::tx(function () use ($c) {
            $c = DB::one('SELECT * FROM campaigns WHERE id=? FOR UPDATE', [$c['id']]);
            if (!in_array($c['status'], ['draft', 'scheduled'], true)) throw new ApiException(409, 'Campaign has already started');
            [$w, $p] = self::audience((int) $c['workspace_id'], Util::arr($c['audience']));
            DB::exec("INSERT IGNORE INTO campaign_recipients (workspace_id,campaign_id,contact_id) SELECT c.workspace_id,?,c.id FROM contacts c WHERE $w", [$c['id'], ...$p]);
            DB::update('campaigns', ['status' => 'running', 'started_at' => Util::now()], 'id=?', [$c['id']]);
        });
    }

    public static function tick(): void
    {
        foreach (DB::all("SELECT * FROM campaigns WHERE status='scheduled' AND scheduled_at<=?", [Util::now()]) as $c) self::start($c);
        foreach (DB::all("SELECT c.*,n.quality_rating FROM campaigns c JOIN whatsapp_numbers n ON n.id=c.number_id WHERE c.status='running'") as $c) self::feed($c);
    }

    private static function feed(array $c): void
    {
        if ($c['quality_rating'] === 'RED') {
            DB::update('campaigns', ['status' => 'paused', 'pause_reason' => 'WhatsApp number quality is low'], 'id=?', [$c['id']]);
            Util::notifyManagers((int) $c['workspace_id'], 'campaign', 'A campaign was paused because the number quality is low', "/campaigns/view/?id={$c['id']}");
            return;
        }
        $room = (int) Config::get('campaign_batch', 100) - (int) DB::val("SELECT COUNT(*) FROM messages WHERE campaign_id=? AND status='queued'", [$c['id']]);
        $rows = $room > 0 ? DB::all("SELECT * FROM campaign_recipients WHERE campaign_id=? AND status='pending' ORDER BY id LIMIT $room", [$c['id']]) : [];
        $tpl = DB::one('SELECT * FROM message_templates WHERE id=?', [$c['template_id']]);
        foreach ($rows as $r) {
            try {
                DB::tx(function () use ($c, $r, $tpl) {
                    // Lock order campaign-then-recipient; a pause or cancel that commits first wins.
                    if (DB::val('SELECT status FROM campaigns WHERE id=? FOR UPDATE', [$c['id']]) !== 'running') throw new DeferException('stopped', 0);
                    [$mid] = Sender::queue((int) $c['workspace_id'], (int) $r['contact_id'], (int) $c['number_id'],
                        ['type' => 'template', 'template' => $tpl, 'variables' => Util::arr($c['variables']), 'campaign_id' => $c['id']], "c:{$c['id']}:{$r['contact_id']}");
                    DB::update('campaign_recipients', ['status' => 'queued', 'message_id' => $mid], 'id=?', [$r['id']]);
                });
            } catch (DeferException) {
                return;
            } catch (ApiException $e) {
                if ($e->status === 402 || $e->getMessage() === 'Template is not approved') { // affects everyone, so stop instead of skipping
                    DB::update('campaigns', ['status' => 'paused', 'pause_reason' => $e->getMessage()], "id=? AND status='running'", [$c['id']]);
                    Util::notifyManagers((int) $c['workspace_id'], 'campaign', "Campaign paused: {$e->getMessage()}", "/campaigns/view/?id={$c['id']}");
                    return;
                }
                DB::update('campaign_recipients', ['status' => 'skipped', 'error' => mb_substr($e->getMessage(), 0, 255)], 'id=?', [$r['id']]);
            }
        }
        if (!$rows && $room > 0 && !DB::val("SELECT 1 FROM messages WHERE campaign_id=? AND status='queued' LIMIT 1", [$c['id']])
            && DB::update('campaigns', ['status' => 'completed', 'completed_at' => Util::now()], "id=? AND status='running'", [$c['id']])) {
            Util::notifyManagers((int) $c['workspace_id'], 'campaign', "Campaign \"" . mb_substr($c['name'], 0, 120) . '" finished', "/campaigns/view/?id={$c['id']}");
        }
    }

    public static function cancel(int $id): void
    {
        DB::tx(function () use ($id) {
            $st = DB::val('SELECT status FROM campaigns WHERE id=? FOR UPDATE', [$id]);
            if (in_array($st, ['completed', 'cancelled'], true)) throw new ApiException(409, 'Campaign is already finished');
            DB::update('campaigns', ['status' => 'cancelled', 'completed_at' => Util::now()], 'id=?', [$id]);
            DB::update('campaign_recipients', ['status' => 'cancelled'], "campaign_id=? AND status='pending'", [$id]);
            // Jobs a worker already holds finish on their own; Sender checks the campaign status first.
            DB::exec("UPDATE message_queue q JOIN messages m ON q.idempotency_key=CONCAT('send:',m.id) SET q.status='cancelled',m.status='cancelled' WHERE m.campaign_id=? AND m.status='queued' AND q.status='pending'", [$id]);
        });
    }

    public static function stats(int $id): array
    {
        $s = DB::one("SELECT COUNT(*) total, COALESCE(SUM(r.status='pending'),0) pending, COALESCE(SUM(r.status='skipped'),0) skipped, COALESCE(SUM(m.status='queued'),0) queued,
            COALESCE(SUM(m.sent_at IS NOT NULL AND m.status<>'failed'),0) sent, COALESCE(SUM(m.delivered_at IS NOT NULL),0) delivered, COALESCE(SUM(m.read_at IS NOT NULL),0) `read`,
            COALESCE(SUM(m.status='failed'),0) failed, COALESCE(SUM(r.status='cancelled' OR m.status='cancelled'),0) cancelled
            FROM campaign_recipients r LEFT JOIN messages m ON m.id=r.message_id WHERE r.campaign_id=?", [$id]);
        return array_map('intval', $s);
    }
}
