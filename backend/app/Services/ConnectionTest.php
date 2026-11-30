<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{Config, DB, Util};

/** Live read-only checks against Meta. Nothing is sent or changed, and results never contain secrets. */
final class ConnectionTest
{
    /** @return list<array{name:string,status:'ok'|'fail'|'skip',detail:string}> */
    public static function run(string $token, string $waba, string $number): array
    {
        $m = Config::get('meta');
        $out = [];
        $step = function (string $name, callable $f) use (&$out): bool {
            try {
                $out[] = ['name' => $name, 'status' => 'ok', 'detail' => (string) $f()];
                return true;
            } catch (GraphException $e) {
                $out[] = ['name' => $name, 'status' => 'fail', 'detail' => mb_substr(self::redact($e->getMessage()), 0, 300) . ($e->metaCode ? " (Meta error $e->metaCode)" : '')];
                return false;
            }
        };
        $skip = function (string ...$names) use (&$out) { foreach ($names as $n) $out[] = ['name' => $n, 'status' => 'skip', 'detail' => 'Not checked: an earlier step is missing or failed']; };
        $need = fn(string $v, string $label) => $v !== '' ? $v : throw new GraphException("$label is not set", 0, GraphException::PERMANENT);
        $rest = ['Access token', 'WhatsApp Business account', 'Phone number', 'Webhook subscription'];

        $app = $step('Meta app', function () use ($m, $need) {
            $need($m['app_id'], 'App ID');
            $need($m['app_secret'], 'App Secret');
            return 'App ID and App Secret accepted: ' . (WhatsAppService::app()->getApp()['name'] ?? 'app found');
        });
        if (!$app) { $skip(...$rest); return [...$out, self::verifyToken()]; }
        $tok = $step('Access token', function () use ($token, $need) {
            $d = (new WhatsAppService($need($token, 'Access token')))->validateAccessToken();
            $exp = (int) ($d['expires_at'] ?? 0);
            return 'Valid, with both WhatsApp permissions. ' . ($exp ? 'Expires ' . Util::at($exp) . ' UTC' : 'Does not expire');
        });
        if (!$tok) { $skip(...array_slice($rest, 1)); return [...$out, self::verifyToken()]; }
        $wa = new WhatsAppService($token);
        if (!$step('WhatsApp Business account', fn() => 'Found: ' . ($wa->getBusinessAccountDetails(self::id($need($waba, 'Business account ID')))['name'] ?? $waba))) {
            $skip('Phone number', 'Webhook subscription');
            return [...$out, self::verifyToken()];
        }
        $step('Phone number', function () use ($wa, $waba, $number, $need) {
            self::id($need($number, 'Phone number ID'));
            foreach ($wa->getPhoneNumbers($waba) as $n) {
                if ((string) $n['id'] === $number) return trim(($n['display_phone_number'] ?? $number) . ' ' . ($n['verified_name'] ?? '')) . '. Quality: ' . strtolower($n['quality_rating'] ?? 'unknown');
            }
            throw new GraphException('This phone number ID is not in that WhatsApp Business account', 0, GraphException::PERMANENT);
        });
        $step('Webhook subscription', function () use ($wa, $waba) {
            if (!$wa->getSubscribedApps($waba)) throw new GraphException('No app is subscribed yet. Connecting the account subscribes it.', 0, GraphException::PERMANENT);
            return 'An app is subscribed to this account';
        });
        return [...$out, self::verifyToken()];
    }

    /** Meta offers no API to read back the WhatsApp callback URL, so real deliveries are the only proof. */
    private static function verifyToken(): array
    {
        if (Config::get('meta.verify_token') === '') return ['name' => 'Webhook delivery', 'status' => 'fail', 'detail' => 'Webhook verify token is not set, so Meta cannot verify the callback URL'];
        $last = DB::val('SELECT MAX(created_at) FROM webhook_events');
        return $last ? ['name' => 'Webhook delivery', 'status' => 'ok', 'detail' => "Last event from Meta: $last UTC"]
            : ['name' => 'Webhook delivery', 'status' => 'skip', 'detail' => 'Verify token is set. No event has arrived yet; Meta needs a public https address, so this stays open on a local computer.'];
    }

    private static function id(string $v): string
    {
        return preg_match('/^\d{5,40}$/', $v) ? $v : throw new GraphException('IDs contain digits only', 0, GraphException::PERMANENT);
    }

    /** Meta sometimes quotes the token it rejected. */
    private static function redact(string $s): string
    {
        foreach (['access_token', 'app_secret'] as $k) if (($v = (string) Config::get("meta.$k")) !== '') $s = str_replace($v, '[hidden]', $s);
        return preg_replace('/[A-Za-z0-9_\-|]{40,}/', '[hidden]', $s);
    }
}
