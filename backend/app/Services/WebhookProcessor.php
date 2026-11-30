<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{DB, Util};

/** Runs from the queue. Every step is safe to replay: messages dedupe on wamid, statuses only move forward. */
final class WebhookProcessor
{
    public static function run(int $eventId): void
    {
        $e = DB::one("SELECT * FROM webhook_events WHERE id=? AND status<>'processed'", [$eventId]);
        if (!$e) return;
        self::process(Util::arr($e['payload']));
        // The payload holds customer content and is no longer needed.
        DB::update('webhook_events', ['status' => 'processed', 'processed_at' => Util::now(), 'payload' => null, 'error' => null], 'id=?', [$eventId]);
    }

    /** One malformed item must not block the others. The first error is rethrown at the end, so the event is retried and kept. */
    private static function each(array $items, callable $f, array &$errors): void
    {
        foreach ($items as $i) {
            try { $f($i); } catch (\Throwable $e) { $errors[] = $e; }
        }
    }

    public static function process(array $event): void
    {
        $errors = [];
        foreach ($event['entry'] ?? [] as $entry) {
            $waba = (string) ($entry['id'] ?? '');
            foreach ($entry['changes'] ?? [] as $ch) {
                $v = is_array($ch['value'] ?? null) ? $ch['value'] : [];
                self::each([$v], fn($v) => match ($ch['field'] ?? '') {
                    'messages' => self::messages($waba, $v),
                    'message_template_status_update' => self::template($waba, $v),
                    'phone_number_quality_update', 'account_update' => self::recheck($waba),
                    default => null,
                }, $errors);
            }
        }
        if ($errors) throw $errors[0];
    }

    private static function messages(string $waba, array $v): void
    {
        $num = DB::one("SELECT n.* FROM whatsapp_numbers n JOIN whatsapp_accounts a ON a.id=n.whatsapp_account_id WHERE n.phone_number_id=? AND a.waba_id=? AND a.status<>'disconnected'", [(string) ($v['metadata']['phone_number_id'] ?? ''), $waba]);
        if (!$num) return; // not one of ours, or disconnected
        $list = fn(string $k) => is_array($v[$k] ?? null) ? $v[$k] : [];
        $errors = [];
        self::each($list('messages'), fn($m) => DB::tx(fn() => self::incoming($num, array_filter($list('contacts'), 'is_array'), $m)), $errors);
        self::each($list('statuses'), fn($s) => DB::tx(fn() => self::status($num, $s)), $errors);
        if ($errors) throw $errors[0];
    }

    private static function incoming(array $num, array $contacts, array $m): void
    {
        $wamid = (string) ($m['id'] ?? '');
        if ($wamid === '' || DB::val('SELECT id FROM messages WHERE wamid=?', [$wamid])) return;
        $wid = (int) $num['workspace_id'];
        $bsuid = isset($m['from_user_id']) ? (string) $m['from_user_id'] : null;
        $phone = isset($m['from']) ? Util::phone((string) $m['from']) : null;
        $name = '';
        foreach ($contacts as $c) {
            if (($bsuid && ($c['user_id'] ?? null) === $bsuid) || ($phone && ($c['wa_id'] ?? null) === $m['from'])) $name = mb_substr((string) ($c['profile']['name'] ?? ''), 0, 190);
        }
        [$contact, $new] = self::contact($wid, $phone, $bsuid, $name);
        if (!$contact) return;
        $type = mb_substr((string) ($m['type'] ?? 'unknown'), 0, 30);
        $part = is_array($m[$type] ?? null) ? $m[$type] : [];
        $media = in_array($type, ['image', 'video', 'audio', 'document', 'sticker'], true);
        $body = match ($type) {
            'text' => $part['body'] ?? '',
            'button' => $part['text'] ?? '',
            'interactive' => $part['button_reply']['title'] ?? $part['list_reply']['title'] ?? '',
            'reaction' => $part['emoji'] ?? '',
            'location' => trim(($part['name'] ?? '') . ' ' . ($part['latitude'] ?? '') . ',' . ($part['longitude'] ?? '')),
            default => $media ? ($part['caption'] ?? '') : "[$type message]",
        };
        $payload = $media ? Util::json(['media_id' => $part['id'] ?? '', 'mime' => $part['mime_type'] ?? '', 'filename' => mb_substr((string) ($part['filename'] ?? ''), 0, 190)]) : null;
        $ts = Util::at(min(time(), (int) ($m['timestamp'] ?? time())));
        $conv = Sender::conversation($wid, (int) $contact['id'], (int) $num['id']);
        $id = DB::tryInsert('messages', ['workspace_id' => $wid, 'conversation_id' => $conv['id'], 'contact_id' => $contact['id'], 'number_id' => $num['id'], 'direction' => 'in', 'type' => $type,
            'body' => $body, 'payload' => $payload, 'wamid' => $wamid, 'status' => 'received', 'created_at' => $ts]);
        if (!$id) return;
        DB::exec("UPDATE conversations SET unread_count=unread_count+1,last_message_at=GREATEST(COALESCE(last_message_at,?),?),last_inbound_at=GREATEST(COALESCE(last_inbound_at,?),?),last_preview=?,
            status=IF(status='closed','open',status) WHERE id=?", [$ts, $ts, $ts, $ts, mb_substr($body ?: "[$type]", 0, 190), $conv['id']]);
        if ($conv['assigned_user_id']) Util::notify($wid, (int) $conv['assigned_user_id'], 'message', 'New message from ' . ($contact['name'] ?: 'a customer'), '/inbox/?id=' . $conv['id']);

        $word = mb_strtoupper(trim($body));
        if (in_array($type, ['text', 'button'], true) && in_array($word, ['STOP', 'UNSUBSCRIBE', 'OPT OUT', 'OPTOUT'], true)) {
            Consent::set($wid, (int) $contact['id'], 'opted_out', "Customer replied $word");
            return; // an opt-out must not trigger an automated reply
        }
        if (in_array($type, ['text', 'button'], true) && in_array($word, ['START', 'SUBSCRIBE'], true)) Consent::set($wid, (int) $contact['id'], 'opted_in', "Customer replied $word");
        if ($new) Automation::event($wid, 'new_contact', (int) $contact['id'], (int) $conv['id'], '', "contact:{$contact['id']}");
        Automation::event($wid, 'incoming_message', (int) $contact['id'], (int) $conv['id'], $body, "msg:$id");
    }

    /** @return array{0:?array,1:bool} */
    private static function contact(int $wid, ?string $phone, ?string $bsuid, string $name): array
    {
        // shortcut: BSUIDs differ per business portfolio and one is stored per contact; add a bsuid table if workspaces connect WABAs from several portfolios.
        $c = ($phone ? DB::one('SELECT * FROM contacts WHERE workspace_id=? AND phone=?', [$wid, $phone]) : null)
            ?? ($bsuid ? DB::one('SELECT * FROM contacts WHERE workspace_id=? AND bsuid=?', [$wid, $bsuid]) : null);
        if (!$c && !$phone && !$bsuid) return [null, false];
        $new = !$c;
        if ($new) {
            $id = DB::tryInsert('contacts', ['workspace_id' => $wid, 'name' => $name, 'phone' => $phone, 'bsuid' => $bsuid, 'source' => 'whatsapp']);
            $new = $id !== null;
            $c = DB::one('SELECT * FROM contacts WHERE workspace_id=? AND (phone=? OR bsuid=?)', [$wid, $phone, $bsuid]);
        } else {
            $set = [];
            if ($c['name'] === '' && $name !== '') $set['name'] = $name;
            if ($phone && !$c['phone']) $set['phone'] = $phone;
            if ($bsuid && $c['bsuid'] !== $bsuid && !DB::val('SELECT 1 FROM contacts WHERE workspace_id=? AND bsuid=?', [$wid, $bsuid])) $set['bsuid'] = $bsuid;
            if ($set) {
                DB::update('contacts', $set, 'id=?', [$c['id']]);
                $c = $set + $c;
            }
        }
        return [$c, $new];
    }

    public static function status(array $num, array $s): void
    {
        $st = (string) ($s['status'] ?? '');
        if ($st === 'played') $st = 'read';
        if (!in_array($st, ['sent', 'delivered', 'read', 'failed'], true)) return;
        $m = DB::one('SELECT * FROM messages WHERE wamid=? AND number_id=? FOR UPDATE', [(string) ($s['id'] ?? ''), $num['id']]);
        // Our reference covers statuses that arrive before, or instead of, the send response.
        if (!$m && preg_match('/^m:(\d{1,18})$/', (string) ($s['biz_opaque_callback_data'] ?? ''), $x)) {
            $m = DB::one("SELECT * FROM messages WHERE id=? AND number_id=? AND direction='out' AND wamid IS NULL FOR UPDATE", [$x[1], $num['id']]);
        }
        if (!$m) return;
        $at = Util::at(min(time(), (int) ($s['timestamp'] ?? time())));
        $rank = ['queued' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];
        $cur = $m['status'] === 'failed' && (int) $m['error_code'] === Sender::UNKNOWN ? 'queued' : $m['status'];
        $set = ['wamid' => (string) $s['id']];
        if ($st === 'failed') {
            if (!in_array($cur, ['delivered', 'read'], true)) {
                $e = $s['errors'][0] ?? [];
                $set += ['status' => 'failed', 'error_code' => (int) ($e['code'] ?? 0), 'error_message' => mb_substr((string) ($e['error_data']['details'] ?? $e['title'] ?? 'Delivery failed'), 0, 500)];
                if ((int) ($e['code'] ?? 0) === 131050) Consent::set((int) $m['workspace_id'], (int) $m['contact_id'], 'opted_out', 'Customer stopped marketing messages in WhatsApp');
            }
        } elseif ($cur !== 'failed' && $cur !== 'cancelled') {
            if ($rank[$st] > $rank[$cur]) $set += ['status' => $st, 'error_code' => null, 'error_message' => null];
            if (!$m['sent_at']) $set['sent_at'] = $at;
            if ($rank[$st] >= 2 && !$m['delivered_at']) $set['delivered_at'] = $at;
            if ($st === 'read' && !$m['read_at']) $set['read_at'] = $at;
        }
        DB::update('messages', $set, 'id=?', [$m['id']]);
    }

    private static function template(string $waba, array $v): void
    {
        $t = DB::one('SELECT t.* FROM message_templates t JOIN whatsapp_accounts a ON a.id=t.whatsapp_account_id WHERE a.waba_id=? AND t.meta_id=?', [$waba, (string) ($v['message_template_id'] ?? '')]);
        if (!$t) return;
        $st = mb_substr(strtoupper((string) ($v['event'] ?? '')), 0, 40);
        $why = (string) ($v['reason'] ?? 'NONE');
        DB::update('message_templates', ['status' => $st, 'rejected_reason' => $why === 'NONE' || $why === '' ? null : mb_substr($why, 0, 255)], 'id=?', [$t['id']]);
        Util::notifyManagers((int) $t['workspace_id'], 'template', "Template \"" . mb_substr($t['name'], 0, 100) . "\" is now $st", '/templates/');
    }

    private static function recheck(string $waba): void
    {
        // The live state is read from the API at the next maintenance run rather than inferred from the event.
        DB::update('whatsapp_accounts', ['last_checked_at' => null], 'waba_id=?', [$waba]);
    }
}
