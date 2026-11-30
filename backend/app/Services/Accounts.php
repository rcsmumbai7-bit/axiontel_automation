<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{ApiException, Crypto, DB, Util};

final class Accounts
{
    /** Proves the token really controls this WABA and number before storing anything. */
    public static function connect(int $wid, string $waba, string $numberId, string $token, ?string $pin): int
    {
        $wa = new WhatsAppService($token);
        $info = $wa->validateAccessToken();
        $biz = $wa->getBusinessAccountDetails($waba);
        $nums = $wa->getPhoneNumbers($waba);
        if ($numberId !== '' && !in_array($numberId, array_map(fn($n) => (string) $n['id'], $nums), true)) throw new ApiException(422, 'That phone number ID is not in this WhatsApp Business account', ['phone_number_id' => 'Not found']);
        if (!$nums) throw new ApiException(422, 'This WhatsApp Business account has no phone numbers');
        if (DB::val('SELECT 1 FROM whatsapp_accounts WHERE waba_id=? AND workspace_id<>?', [$waba, $wid])) throw new ApiException(409, 'This WhatsApp Business account is connected to another workspace');
        foreach ($nums as $n) if (DB::val("SELECT 1 FROM whatsapp_numbers WHERE phone_number_id=? AND workspace_id<>?", [(string) $n["id"], $wid])) throw new ApiException(409, "One of these phone numbers is connected to another workspace");
        $wa->subscribe($waba);
        if ($pin !== null && $numberId !== '') $wa->register($numberId, $pin);
        $exp = (int) ($info['expires_at'] ?? 0);
        return DB::tx(function () use ($wid, $waba, $token, $biz, $nums, $exp) {
            $id = DB::val('SELECT id FROM whatsapp_accounts WHERE waba_id=? AND workspace_id=?', [$waba, $wid]);
            $row = ['name' => mb_substr((string) ($biz['name'] ?? ''), 0, 190), 'status' => 'connected', 'last_error' => null, 'last_checked_at' => Util::now(), 'last_success_at' => Util::now(), 'token_status' => 'valid'];
            if ($id) DB::update('whatsapp_accounts', $row, 'id=?', [$id]);
            else $id = DB::tryInsert('whatsapp_accounts', $row + ['workspace_id' => $wid, 'waba_id' => $waba]) ?? throw new ApiException(409, 'This WhatsApp Business account is already connected');
            $expAt = $exp ? Util::at($exp) : null;
            DB::exec('INSERT INTO api_credentials (workspace_id,whatsapp_account_id,ciphertext,expires_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE ciphertext=VALUES(ciphertext),expires_at=VALUES(expires_at)', [$wid, $id, Crypto::encrypt($token), $expAt]);
            self::saveNumbers($wid, (int) $id, $nums, []);
            return (int) $id;
        });
    }

    private static function saveNumbers(int $wid, int $accountId, array $nums, array $limits): void
    {
        foreach ($nums as $n) {
            DB::exec('INSERT INTO whatsapp_numbers (workspace_id,whatsapp_account_id,phone_number_id,display_number,verified_name,quality_rating,messaging_limit,status) VALUES (?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE display_number=VALUES(display_number),verified_name=VALUES(verified_name),quality_rating=VALUES(quality_rating),messaging_limit=COALESCE(VALUES(messaging_limit),messaging_limit),status=VALUES(status)',
                [$wid, $accountId, (string) $n['id'], $n['display_phone_number'] ?? null, $n['verified_name'] ?? null, $n['quality_rating'] ?? null, $limits[$n['id']] ?? null, $n['code_verification_status'] ?? null]);
        }
    }

    public static function refresh(array $a): void
    {
        $set = ['last_checked_at' => Util::now()];
        try {
            $wa = WhatsAppService::forAccount((int) $a['id']);
            $info = $wa->validateAccessToken();
            $exp = (int) ($info['expires_at'] ?? 0);
            DB::update('api_credentials', ['expires_at' => $exp ? Util::at($exp) : null], 'whatsapp_account_id=?', [$a['id']]);
            $nums = $wa->getPhoneNumbers($a['waba_id']);
            $limits = [];
            foreach ($nums as $n) $limits[$n['id']] = $wa->getMessagingLimit((string) $n['id']);
            self::saveNumbers((int) $a['workspace_id'], (int) $a['id'], $nums, $limits);
            $set += ['status' => 'connected', 'last_error' => null, 'token_status' => 'valid', 'last_success_at' => Util::now()];
        } catch (GraphException $e) {
            // Only a definite refusal from Meta changes the state. An outage says nothing about the account.
            $set += $e->kind === GraphException::PERMANENT ? ['status' => 'error', 'last_error' => $e->getMessage()] + ($e->metaCode === 190 ? ['token_status' => 'invalid'] : []) : ['last_error' => 'Last check could not reach Meta'];
        }
        DB::update('whatsapp_accounts', $set, "id=? AND status<>'disconnected'", [$a['id']]);
    }

    /** History stays; the token is destroyed. */
    public static function disconnect(array $a): void
    {
        try {
            WhatsAppService::forAccount((int) $a['id'])->unsubscribe($a['waba_id']);
        } catch (\Throwable) {
            // A revoked token cannot unsubscribe. Webhooks for disconnected accounts are ignored anyway.
        }
        DB::tx(function () use ($a) {
            DB::exec('DELETE FROM api_credentials WHERE whatsapp_account_id=?', [$a['id']]);
            DB::update('whatsapp_accounts', ['status' => 'disconnected', 'token_status' => 'unknown', 'last_error' => null], 'id=?', [$a['id']]);
            DB::exec("UPDATE campaigns c JOIN whatsapp_numbers n ON n.id=c.number_id SET c.status='paused',c.pause_reason='WhatsApp account disconnected' WHERE n.whatsapp_account_id=? AND c.status IN ('running','scheduled')", [$a['id']]);
        });
    }
}
