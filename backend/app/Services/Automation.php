<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{ApiException, DB, Util};

final class Automation
{
    public static function event(int $wid, string $type, int $contactId, ?int $convId, string $text, string $key, array $extra = []): void
    {
        Queue::push('automation', ['wid' => $wid, 'type' => $type, 'contact_id' => $contactId, 'conversation_id' => $convId, 'text' => mb_substr($text, 0, 2000), 'key' => $key] + $extra, "auto:$type:$key", $wid, 4);
    }

    public static function run(array $ev): void
    {
        $wid = (int) $ev['wid'];
        $types = $ev['type'] === 'incoming_message' ? ['incoming_message', 'keyword'] : [$ev['type']];
        $rules = DB::all('SELECT * FROM automation_rules WHERE workspace_id=? AND is_active=1 AND trigger_type IN (' . DB::in($types) . ')' . (isset($ev['rule_id']) ? ' AND id=?' : '') . ' ORDER BY priority DESC,id',
            [$wid, ...$types, ...(isset($ev['rule_id']) ? [$ev['rule_id']] : [])]);
        foreach ($rules as $r) {
            $contact = DB::one('SELECT * FROM contacts WHERE id=? AND workspace_id=?', [$ev['contact_id'], $wid]);
            if (!$contact) return;
            $conv = $ev['conversation_id'] ? DB::one('SELECT * FROM conversations WHERE id=? AND workspace_id=?', [$ev['conversation_id'], $wid]) : null;
            $ws = DB::one("SELECT * FROM workspaces WHERE id=? AND status='active'", [$wid]);
            if (!$ws) return;
            if (self::matches($r, $ev, $contact, $conv, $ws)) self::execute($r, $ev, $contact, $conv);
        }
    }

    /** Pure apart from the tag lookup. All conditions must hold. */
    public static function matches(array $r, array $ev, array $contact, ?array $conv, array $ws): bool
    {
        $tc = Util::arr($r['trigger_config']);
        $text = mb_strtolower(trim((string) $ev['text']));
        if ($r['trigger_type'] === 'keyword' && !self::keyword($text, (string) ($tc['keywords'] ?? ''), ($tc['match'] ?? 'word') === 'exact')) return false;
        if ($r['trigger_type'] === 'tag_added' && (int) ($tc['tag_id'] ?? 0) !== (int) ($ev['tag_id'] ?? -1)) return false;
        foreach (Util::arr($r['conditions']) as $c) {
            $ok = match ($c['type']) {
                'contains' => str_contains($text, mb_strtolower(trim($c['value']))),
                'exact' => $text === mb_strtolower(trim($c['value'])),
                'tag' => (bool) DB::val('SELECT 1 FROM contact_tag_assignments WHERE contact_id=? AND tag_id=?', [$contact['id'], (int) $c['value']]),
                'business_hours' => self::inHours($ws, time()) === ($c['value'] === 'inside'),
                'conversation_status' => ($conv['status'] ?? null) === $c['value'],
                default => false,
            };
            if (!$ok) return false;
        }
        return true;
    }

    public static function keyword(string $text, string $list, bool $exact): bool
    {
        foreach (explode(',', mb_strtolower($list)) as $k) {
            $k = trim($k);
            if ($k === '') continue;
            // Whole words, so "price" does not fire on "priceless".
            if ($exact ? $text === $k : preg_match('/(?<![\p{L}\p{N}])' . preg_quote($k, '/') . '(?![\p{L}\p{N}])/u', $text) === 1) return true;
        }
        return false;
    }

    /** business_hours: {"1":["09:00","18:00"],...}, ISO weekday; a missing day is closed. No hours set means always open. */
    public static function inHours(array $ws, int $at): bool
    {
        $h = Util::arr($ws['business_hours']);
        if (!$h) return true;
        $d = (new \DateTimeImmutable("@$at"))->setTimezone(new \DateTimeZone($ws['timezone']));
        $r = $h[$d->format('N')] ?? null;
        return $r && $d->format('H:i') >= $r[0] && $d->format('H:i') < $r[1];
    }

    private static function execute(array $r, array $ev, array $contact, ?array $conv): void
    {
        $x = DB::one('SELECT * FROM automation_executions WHERE rule_id=? AND event_key=?', [$r['id'], $ev['key']]);
        if ($x && $x['status'] !== 'running') return;
        $xid = $x['id'] ?? DB::insert('automation_executions', ['workspace_id' => $r['workspace_id'], 'rule_id' => $r['id'], 'contact_id' => $contact['id'], 'event_key' => $ev['key'], 'status' => 'running']);
        $log = [];
        $bad = 0;
        $acts = DB::all('SELECT * FROM automation_actions WHERE rule_id=? ORDER BY position', [$r['id']]);
        foreach ($acts as $a) {
            try {
                $log[] = ['action' => $a['type'], 'ok' => true, 'detail' => self::act($r, $a, Util::arr($a['config']), $contact, $conv, "a:{$r['id']}:{$ev['key']}:{$a['position']}")];
            } catch (ApiException $e) {
                $bad++;
                $log[] = ['action' => $a['type'], 'ok' => false, 'detail' => $e->getMessage()];
            }
        }
        DB::update('automation_executions', ['status' => $bad === 0 ? 'success' : ($bad === count($acts) ? 'failed' : 'partial'), 'detail' => Util::json($log)], 'id=?', [$xid]);
    }

    private static function act(array $r, array $a, array $c, array $contact, ?array $conv, string $key): string
    {
        $wid = (int) $r['workspace_id'];
        $convNeeded = fn() => $conv ?? throw new ApiException(422, 'No conversation for this contact');
        switch ($a['type']) {
            case 'send_text':
                Sender::queue($wid, (int) $contact['id'], (int) $convNeeded()['number_id'], ['type' => 'text', 'body' => str_replace('{{name}}', $contact['name'], $c['text']), 'automation_rule_id' => $r['id']], $key);
                return 'queued';
            case 'send_template':
                $t = DB::one('SELECT * FROM message_templates WHERE id=? AND workspace_id=?', [$c['template_id'], $wid]) ?? throw new ApiException(404, 'Template not found');
                $num = $conv['number_id'] ?? null;
                if (!$num || !DB::val('SELECT 1 FROM whatsapp_numbers WHERE id=? AND whatsapp_account_id=?', [$num, $t['whatsapp_account_id']])) {
                    $num = DB::val('SELECT id FROM whatsapp_numbers WHERE workspace_id=? AND whatsapp_account_id=? ORDER BY id LIMIT 1', [$wid, $t['whatsapp_account_id']]) ?? throw new ApiException(422, 'No WhatsApp number');
                }
                Sender::queue($wid, (int) $contact['id'], (int) $num, ['type' => 'template', 'template' => $t, 'variables' => $c['variables'] ?? [], 'automation_rule_id' => $r['id']], $key);
                return 'queued';
            case 'assign':
                self::assign($wid, (int) $convNeeded()['id'], (int) $c['user_id'], null);
                return 'assigned';
            case 'add_tag':
                // Deliberately raises no tag_added event, so rules cannot loop.
                DB::exec('INSERT IGNORE INTO contact_tag_assignments (contact_id,tag_id,workspace_id) SELECT ?,id,workspace_id FROM contact_tags WHERE id=? AND workspace_id=?', [$contact['id'], $c['tag_id'], $wid]);
                return 'tagged';
            case 'update_status':
                DB::update('conversations', ['status' => $c['status']], 'id=? AND workspace_id=?', [$convNeeded()['id'], $wid]);
                return $c['status'];
            default:
                Util::notifyManagers($wid, 'automation', str_replace('{{name}}', $contact['name'] ?: 'A customer', $c['text']), $conv ? '/inbox/?id=' . $conv['id'] : '/contacts/');
                return 'notified';
        }
    }

    public static function assign(int $wid, int $convId, ?int $uid, ?int $by): void
    {
        if ($uid && !DB::val('SELECT 1 FROM workspace_members WHERE workspace_id=? AND user_id=?', [$wid, $uid])) throw new ApiException(422, 'That person is not in this workspace');
        DB::tx(function () use ($wid, $convId, $uid, $by) {
            DB::update('conversations', ['assigned_user_id' => $uid], 'id=? AND workspace_id=?', [$convId, $wid]);
            DB::insert('conversation_assignments', ['workspace_id' => $wid, 'conversation_id' => $convId, 'user_id' => $uid, 'assigned_by' => $by]);
            if ($uid && $uid !== $by) Util::notify($wid, $uid, 'assignment', 'A conversation was assigned to you', "/inbox/?id=$convId");
        });
    }

    /** Next daily HH:MM in the workspace timezone, as UTC. */
    public static function nextRun(string $hhmm, string $tz, ?int $now = null): string
    {
        $n = (new \DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new \DateTimeZone($tz));
        $t = $n->modify("today $hhmm");
        if ($t <= $n) $t = $n->modify("tomorrow $hhmm");
        return gmdate('Y-m-d H:i:s', $t->getTimestamp());
    }

    public static function scheduled(): void
    {
        foreach (DB::all("SELECT r.*,w.timezone FROM automation_rules r JOIN workspaces w ON w.id=r.workspace_id WHERE r.is_active=1 AND r.trigger_type='scheduled' AND r.next_run_at<=?", [Util::now()]) as $r) {
            $c = Util::arr($r['trigger_config']);
            $run = $r['next_run_at'];
            $contacts = DB::col('SELECT contact_id FROM contact_tag_assignments WHERE tag_id=? AND workspace_id=?', [(int) $c['tag_id'], $r['workspace_id']]);
            DB::tx(function () use ($r, $c, $run, $contacts) {
                foreach ($contacts as $cid) {
                    $conv = DB::val('SELECT id FROM conversations WHERE contact_id=? AND workspace_id=? ORDER BY last_message_at DESC LIMIT 1', [$cid, $r['workspace_id']]);
                    self::event((int) $r['workspace_id'], 'scheduled', (int) $cid, $conv ? (int) $conv : null, '', "{$r['id']}:$run:$cid", ['rule_id' => (int) $r['id']]);
                }
                DB::update('automation_rules', ['next_run_at' => self::nextRun($c['time'], $r['timezone'])], 'id=?', [$r['id']]);
            });
        }
    }
}
