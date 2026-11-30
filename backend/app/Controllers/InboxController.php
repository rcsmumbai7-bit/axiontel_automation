<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{ApiException, DB, Request, Response, Util};
use App\Services\{Automation, GraphException, Queue, Sender, Template, WhatsAppService};
use App\Validators\V;

final class InboxController
{
    // Meta's supported outgoing types and size limits in MB
    private const MEDIA = ['image/jpeg' => ['image', 5], 'image/png' => ['image', 5], 'video/mp4' => ['video', 16], 'audio/mpeg' => ['audio', 16], 'audio/ogg' => ['audio', 16], 'application/pdf' => ['document', 16]];

    public function index(Request $r): array
    {
        [$p, $n, $o] = $r->paging(30);
        $w = 'v.workspace_id=?';
        $a = [$r->wid];
        if (in_array($s = $r->q('status'), ['open', 'pending', 'closed'], true)) { $w .= ' AND v.status=?'; $a[] = $s; }
        if ($r->q('unread') === '1') $w .= ' AND v.unread_count>0';
        match ($as = $r->q('assigned')) { '' => null, 'none' => $w .= ' AND v.assigned_user_id IS NULL', default => [$w .= ' AND v.assigned_user_id=?', $a[] = $as === 'me' ? $r->uid() : (int) $as] };
        if ($t = (int) $r->q('tag_id')) { $w .= ' AND EXISTS (SELECT 1 FROM contact_tag_assignments x WHERE x.contact_id=v.contact_id AND x.tag_id=?)'; $a[] = $t; }
        if (($q = $r->q('search')) !== '') { $w .= ' AND (c.name LIKE ? OR c.phone LIKE ?)'; array_push($a, Util::like($q), Util::like(preg_replace('/\D/', '', $q) ?: $q)); }
        return ['items' => DB::all("SELECT v.id,v.status,v.unread_count,v.last_message_at,v.last_preview,v.last_inbound_at,c.id contact_id,c.name,c.phone,u.name agent,n.display_number FROM conversations v
            JOIN contacts c ON c.id=v.contact_id JOIN whatsapp_numbers n ON n.id=v.number_id LEFT JOIN users u ON u.id=v.assigned_user_id WHERE $w ORDER BY v.last_message_at DESC,v.id DESC LIMIT $n OFFSET $o", $a),
            'total' => (int) DB::val("SELECT COUNT(*) FROM conversations v JOIN contacts c ON c.id=v.contact_id WHERE $w", $a), 'page' => $p, 'per_page' => $n];
    }

    public function show(Request $r): array
    {
        $v = V::own('conversations', $r->id(), $r->wid);
        $before = (int) $r->q('before');
        $rows = DB::all('SELECT m.id,m.direction,m.type,m.body,m.payload,m.status,m.error_code,m.error_message,m.sent_at,m.delivered_at,m.read_at,m.created_at,m.campaign_id,m.automation_rule_id,u.name sender FROM messages m LEFT JOIN users u ON u.id=m.sent_by
            WHERE m.conversation_id=? ' . ($before ? 'AND m.id<?' : '') . ' ORDER BY m.id DESC LIMIT 50', $before ? [$v['id'], $before] : [$v['id']]);
        $msgs = array_map(function ($m) {
            $p = Util::arr($m['payload']);
            unset($m['payload']);
            return $m + ['media' => isset($p['media_id']) ? ['mime' => $p['mime'] ?? '', 'filename' => $p['filename'] ?? ''] : null];
        }, array_reverse($rows));
        return ['conversation' => $v + ['window_open' => Sender::windowOpen($v)], 'contact' => ContactController::withTags([V::own('contacts', (int) $v['contact_id'], $r->wid)])[0], 'messages' => $msgs, 'has_more' => count($rows) === 50,
            'number' => DB::one('SELECT id,display_number,whatsapp_account_id FROM whatsapp_numbers WHERE id=?', [$v['number_id']]),
            'notes' => DB::all('SELECT n.id,n.body,n.created_at,u.name user_name FROM conversation_notes n LEFT JOIN users u ON u.id=n.user_id WHERE n.conversation_id=? ORDER BY n.id DESC LIMIT 100', [$v['id']])];
    }

    public function read(Request $r): array
    {
        V::own('conversations', $r->id(), $r->wid);
        DB::update('conversations', ['unread_count' => 0], 'id=?', [$r->id()]);
        return [];
    }

    private static function key(V $v): string
    {
        $k = $v->str('client_key', 64);
        if (!preg_match('/^[\w-]{8,64}$/', $k)) $v->err('client_key', 'Missing message key');
        return $k;
    }

    private static function deliver(Request $r, array $conv, array $m, string $key): array
    {
        [$id, $job] = Sender::queue($r->wid, (int) $conv['contact_id'], (int) $conv['number_id'], $m + ['sent_by' => $r->uid()], "u:{$r->uid()}:$key");
        if ($job) Queue::runNow($job);
        return DB::one('SELECT id,status,error_message FROM messages WHERE id=?', [$id]);
    }

    public function send(Request $r): array
    {
        $c = V::own('conversations', $r->id(), $r->wid);
        $v = new V($r->body());
        $key = self::key($v); $type = $v->in('type', ['text', 'template'], 'text');
        if ($type === 'text') {
            $body = $v->str('body', 4096);
            $v->done();
            return self::deliver($r, $c, ['type' => 'text', 'body' => $body], $key);
        }
        $v->done();
        $t = V::own('message_templates', $v->int('template_id', 1, PHP_INT_MAX), $r->wid);
        return self::deliver($r, $c, ['type' => 'template', 'template' => $t, 'variables' => Template::checkMapping($t, $v->list('variables'))], $key);
    }

    /** Start (or reuse) a conversation with a contact. */
    public function start(Request $r): array
    {
        $v = new V($r->body());
        $c = V::own('contacts', $v->int('contact_id', 1, PHP_INT_MAX), $r->wid);
        $n = V::own('whatsapp_numbers', $v->int('number_id', 1, PHP_INT_MAX), $r->wid);
        return ['id' => (int) Sender::conversation($r->wid, (int) $c['id'], (int) $n['id'])['id']];
    }

    public function media(Request $r): array
    {
        $c = V::own('conversations', $r->id(), $r->wid);
        $v = new V($r->body());
        $key = self::key($v); $cap = $v->str('caption', 1024, false);
        $v->done();
        $f = $_FILES['file'] ?? null;
        if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) throw new ApiException(422, 'The file could not be uploaded');
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']); // sniffed, never the client's claim
        [$type, $mb] = self::MEDIA[$mime] ?? throw new ApiException(422, 'Supported files: JPEG, PNG, MP4, MP3, OGG, PDF');
        if ($f['size'] > $mb * 1048576) throw new ApiException(422, "This file type is limited to $mb MB");
        if (!Sender::windowOpen($c)) throw new ApiException(422, 'The 24-hour reply window is closed. Send an approved template instead.');
        $num = V::own('whatsapp_numbers', (int) $c['number_id'], $r->wid);
        $name = mb_substr(preg_replace('/[^\p{L}\p{N} ._-]/u', '_', (string) $f['name']) ?: 'file', -120);
        try {
            $mid = WhatsAppService::forAccount((int) $num['whatsapp_account_id'])->uploadMedia($num['phone_number_id'], $f['tmp_name'], $mime, $name);
        } catch (GraphException $e) {
            throw new ApiException(502, 'Meta rejected the file: ' . $e->getMessage());
        }
        return self::deliver($r, $c, ['type' => $type, 'body' => $cap, 'payload' => ['media_id' => $mid, 'mime' => $mime, 'filename' => $name]], $key);
    }

    /** Proxies Meta media so the access token never reaches the browser. */
    public function download(Request $r): bool
    {
        $m = V::own('messages', $r->id(), $r->wid);
        $p = Util::arr($m['payload']);
        if (empty($p['media_id'])) throw new ApiException(404, 'No media');
        $acc = (int) DB::val('SELECT whatsapp_account_id FROM whatsapp_numbers WHERE id=?', [$m['number_id']]);
        try {
            [$b, $mime] = WhatsAppService::forAccount($acc)->downloadMedia((string) $p['media_id']);
        } catch (GraphException $e) {
            throw new ApiException(502, 'Media is not available: ' . $e->getMessage());
        }
        $mime = trim(explode(';', $mime)[0]);
        // Only passive types render inline; anything else (HTML, SVG) is forced to download.
        $inline = in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/3gpp', 'audio/mpeg', 'audio/ogg', 'audio/aac', 'audio/amr', 'audio/mp4'], true);
        header('Content-Type: ' . ($inline ? $mime : 'application/octet-stream'));
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Cache-Control: private, max-age=3600');
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . (preg_replace('/[^\w.\-]/', '_', $p['filename'] ?? '') ?: 'file') . '"');
        echo $b;
        return false;
    }

    public function update(Request $r): array
    {
        V::own('conversations', $r->id(), $r->wid);
        $v = new V($r->body());
        if ($v->has('status')) {
            $s = $v->in('status', ['open', 'pending', 'closed']);
            $v->done();
            DB::update('conversations', ['status' => $s], 'id=?', [$r->id()]);
        }
        if ($v->has('assigned_user_id')) {
            $u = $v->int('assigned_user_id', 0, PHP_INT_MAX, 0);
            $v->done();
            Automation::assign($r->wid, $r->id(), $u ?: null, $r->uid());
        }
        return [];
    }

    public function note(Request $r): array
    {
        V::own('conversations', $r->id(), $r->wid);
        $v = new V($r->body());
        $b = $v->str('body', 4000);
        $v->done();
        return ['id' => DB::insert('conversation_notes', ['workspace_id' => $r->wid, 'conversation_id' => $r->id(), 'user_id' => $r->uid(), 'body' => $b])];
    }
}
