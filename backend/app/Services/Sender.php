<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{ApiException, DB, Log, Util};

/** The only path for outgoing messages. Policy is checked when queued and again when sent. */
final class Sender
{
    public const UNKNOWN = -1; // error_code for "no answer from Meta"; a later status webhook can still resolve it

    public static function windowOpen(?array $conv): bool
    {
        return $conv && $conv['last_inbound_at'] && strtotime($conv['last_inbound_at'] . ' UTC') > time() - 86400;
    }

    /** Null when allowed, otherwise the reason. */
    public static function blocked(string $type, array $contact, ?array $conv, ?array $tpl, bool $bulk, bool $human): ?string
    {
        if (!$contact['phone'] && !$contact['bsuid']) return 'Contact has no phone number or WhatsApp id';
        $open = self::windowOpen($conv);
        $out = $contact['opt_in_status'] === 'opted_out';
        if ($type !== 'template') {
            if (!$open) return 'The 24-hour reply window is closed. Send an approved template instead.';
            return $out && !$human ? 'Contact has opted out' : null;
        }
        if (!$tpl || $tpl['status'] !== 'APPROVED') return 'Template is not approved';
        if ($out) return 'Contact has opted out';
        // Marketing and bulk sends need recorded consent. A single utility template may also answer a live conversation.
        if ($contact['opt_in_status'] !== 'opted_in' && ($tpl['category'] !== 'UTILITY' || $bulk || !$open)) return 'Contact has not opted in';
        return null;
    }

    public static function conversation(int $wid, int $contactId, int $numberId): array
    {
        DB::exec('INSERT INTO conversations (workspace_id,contact_id,number_id) VALUES (?,?,?) ON DUPLICATE KEY UPDATE id=id', [$wid, $contactId, $numberId]);
        return DB::one('SELECT * FROM conversations WHERE contact_id=? AND number_id=? AND workspace_id=?', [$contactId, $numberId, $wid]);
    }

    /**
     * Creates the message and its job together. $m: type, body, payload (media), template, variables, sent_by, campaign_id, automation_rule_id.
     * @return array{0:int,1:?int} message id, job id (null if this key was already used)
     */
    public static function queue(int $wid, int $contactId, int $numberId, array $m, string $key): array
    {
        return DB::tx(function () use ($wid, $contactId, $numberId, $m, $key) {
            // First statement: a locking read sees current data, so limits and the duplicate check hold under concurrency.
            $sub = Usage::lock($wid);
            if ($old = DB::val('SELECT id FROM messages WHERE workspace_id=? AND idempotency_key=?', [$wid, $key])) return [(int) $old, null];
            $contact = DB::one('SELECT * FROM contacts WHERE id=? AND workspace_id=?', [$contactId, $wid]) ?? throw new ApiException(404, 'Contact not found');
            $num = DB::one("SELECT n.*,a.status account_status FROM whatsapp_numbers n JOIN whatsapp_accounts a ON a.id=n.whatsapp_account_id WHERE n.id=? AND n.workspace_id=?", [$numberId, $wid]) ?? throw new ApiException(404, 'WhatsApp number not found');
            if ($num['account_status'] === 'disconnected') throw new ApiException(422, 'This WhatsApp account is disconnected');
            if (!$sub || $sub['status'] === 'cancelled') throw new ApiException(402, 'Subscription is inactive');
            if (Usage::messages($wid) >= (int) $sub['message_limit']) throw new ApiException(402, 'Monthly message limit reached');
            $conv = self::conversation($wid, $contactId, $numberId);
            $tpl = $m['template'] ?? null;
            if ($tpl && ((int) $tpl['workspace_id'] !== $wid || (int) $tpl['whatsapp_account_id'] !== (int) $num['whatsapp_account_id'])) throw new ApiException(422, 'Template belongs to a different WhatsApp account');
            if ($why = self::blocked($m['type'], $contact, $conv, $tpl, isset($m['campaign_id']), isset($m['sent_by']))) throw new ApiException(422, $why);
            $body = $m['body'] ?? null;
            $payload = $m['payload'] ?? null;
            if ($tpl) {
                [$send, $body] = Template::build($tpl, $m['variables'] ?? [], $contact);
                $payload = ['template_id' => (int) $tpl['id'], 'send' => $send];
            }
            $id = DB::insert('messages', ['workspace_id' => $wid, 'conversation_id' => $conv['id'], 'contact_id' => $contactId, 'number_id' => $numberId, 'direction' => 'out', 'type' => $m['type'],
                'body' => $body, 'payload' => $payload ? Util::json($payload) : null, 'status' => 'queued', 'sent_by' => $m['sent_by'] ?? null, 'campaign_id' => $m['campaign_id'] ?? null,
                'automation_rule_id' => $m['automation_rule_id'] ?? null, 'idempotency_key' => $key]);
            DB::update('conversations', ['last_message_at' => Util::now(), 'last_preview' => mb_substr($body ?: "[{$m['type']}]", 0, 190)], 'id=?', [$conv['id']]);
            return [$id, Queue::push('send', ['message_id' => $id], "send:$id", $wid, isset($m['campaign_id']) ? 7 : 3)];
        });
    }

    public static function process(int $id): void
    {
        $m = DB::one("SELECT m.*,n.phone_number_id,n.whatsapp_account_id,n.messaging_limit,n.quality_rating FROM messages m JOIN whatsapp_numbers n ON n.id=m.number_id WHERE m.id=?", [$id]);
        if (!$m || $m['status'] !== 'queued') return;
        if ($m['campaign_id']) {
            $st = DB::val('SELECT status FROM campaigns WHERE id=?', [$m['campaign_id']]);
            if ($st === 'paused') throw new DeferException('campaign paused', 60);
            if ($st === 'cancelled') { DB::update('messages', ['status' => 'cancelled'], 'id=?', [$id]); return; }
            if ($m['quality_rating'] === 'RED') {
                DB::update('campaigns', ['status' => 'paused', 'pause_reason' => 'WhatsApp number quality is low'], "id=? AND status='running'", [$m['campaign_id']]);
                throw new DeferException('quality low', 60);
            }
        }
        $contact = DB::one('SELECT * FROM contacts WHERE id=?', [$m['contact_id']]);
        $conv = DB::one('SELECT * FROM conversations WHERE id=?', [$m['conversation_id']]);
        $pl = Util::arr($m['payload']);
        $tpl = isset($pl['template_id']) ? DB::one('SELECT * FROM message_templates WHERE id=? AND workspace_id=?', [$pl['template_id'], $m['workspace_id']]) : null;
        if ($why = self::blocked($m['type'], $contact, $conv, $tpl, (bool) $m['campaign_id'], (bool) $m['sent_by'])) { self::fail($id, 0, $why); return; }
        // Meta's limit counts distinct people messaged outside a service window in a rolling 24 hours.
        $limit = $m['messaging_limit'] === null ? 250 : (int) $m['messaging_limit'];
        if ($m['type'] === 'template' && !self::windowOpen($conv) && $limit >= 0) {
            $used = (int) DB::val("SELECT COUNT(DISTINCT contact_id) FROM messages WHERE number_id=? AND type='template' AND sent_at>? AND contact_id<>?", [$m['number_id'], Util::at(time() - 86400), $m['contact_id']]);
            $known = DB::val("SELECT 1 FROM messages WHERE number_id=? AND type='template' AND sent_at>? AND contact_id=? LIMIT 1", [$m['number_id'], Util::at(time() - 86400), $m['contact_id']]);
            if (!$known && $used >= $limit) throw new DeferException('WhatsApp 24-hour messaging limit reached', 1800);
        }
        $to = ['phone' => $contact['phone'], 'bsuid' => $contact['bsuid']];
        try {
            $wa = WhatsAppService::forAccount((int) $m['whatsapp_account_id']);
            $wamid = match (true) {
                $m['type'] === 'text' => $wa->sendTextMessage($m['phone_number_id'], $to, (string) $m['body'], "m:$id"),
                $m['type'] === 'template' => $wa->sendTemplateMessage($m['phone_number_id'], $to, $pl['send'], "m:$id"),
                default => $wa->sendMediaMessage($m['phone_number_id'], $to, $m['type'], ['id' => $pl['media_id']]
                    + ($m['body'] && $m['type'] !== 'audio' ? ['caption' => $m['body']] : []) + ($m['type'] === 'document' ? ['filename' => $pl['filename']] : []), "m:$id"),
            };
        } catch (GraphException $e) {
            if ($e->metaCode === 190) {
                DB::update('whatsapp_accounts', ['status' => 'error', 'token_status' => 'invalid', 'last_error' => 'Access token expired or revoked'], "id=? AND status<>'disconnected'", [$m['whatsapp_account_id']]);
                DB::update('campaigns', ['status' => 'paused', 'pause_reason' => 'WhatsApp access token expired or revoked'], "id=? AND status='running'", [$m['campaign_id']]);
            }
            throw $e;
        }
        // A fast status webhook may already have moved the row past "sent".
        DB::exec("UPDATE messages SET wamid=COALESCE(wamid,?),sent_at=COALESCE(sent_at,?),status=IF(status IN ('queued','failed') AND (error_code IS NULL OR error_code=-1),'sent',status) WHERE id=?", [$wamid, Util::now(), $id]);
    }

    public static function fail(int $id, int $code, string $why): void
    {
        $n = DB::exec("UPDATE messages SET status='failed',error_code=?,error_message=? WHERE id=? AND status='queued'", [$code, mb_substr($why, 0, 500), $id]);
        if ($n) Log::write('info', 'message failed', ['id' => $id, 'code' => $code]);
    }
}
