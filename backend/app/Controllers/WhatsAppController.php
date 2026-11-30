<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{ApiException, Config, DB, RateLimit, Request, Util};
use App\Services\{Accounts, ConnectionTest, GraphException, Template, WhatsAppService};
use App\Validators\V;

final class WhatsAppController
{
    public function index(Request $r): array
    {
        $a = DB::all("SELECT a.id,a.waba_id,a.name,a.status,IF(c.expires_at<UTC_TIMESTAMP(),'expired',a.token_status) token_status,a.last_error,a.last_checked_at,a.last_success_at,a.templates_synced_at,c.expires_at token_expires_at FROM whatsapp_accounts a LEFT JOIN api_credentials c ON c.whatsapp_account_id=a.id WHERE a.workspace_id=? ORDER BY a.id", [$r->wid]);
        $n = DB::all('SELECT id,whatsapp_account_id,phone_number_id,display_number,verified_name,quality_rating,messaging_limit,status FROM whatsapp_numbers WHERE workspace_id=? ORDER BY id', [$r->wid]);
        return ['accounts' => array_map(fn($x) => $x + ['numbers' => array_values(array_filter($n, fn($y) => $y['whatsapp_account_id'] === $x['id']))], $a)];
    }

    public function config(Request $r): array
    {
        $m = Config::get('meta');
        // Only public identifiers leave the server.
        return ['app_id' => $m['app_id'], 'config_id' => $m['config_id'], 'graph_version' => $m['graph_version'], 'webhook_url' => Config::get('app_url') . '/api/webhooks/whatsapp',
            // Connecting needs the app only; the verify token matters for receiving.
            'ready' => $m['app_id'] !== '' && $m['app_secret'] !== '', 'webhook_ready' => $m['verify_token'] !== '', 'missing' => array_values(array_filter(array_keys(Config::ENV), fn($k) => !in_array($k, ['META_CONFIG_ID', 'META_GRAPH_VERSION'], true) && $m[Config::ENV[$k]] === '')),
            'server_account' => $r->user['is_super_admin'] && $m['access_token'] !== '' && $m['waba_id'] !== '' && $m['phone_number_id'] !== '', 'embedded_signup' => $m['app_id'] !== '' && $m['config_id'] !== '',
            'last_webhook_at' => $r->user['is_super_admin'] ? DB::val('SELECT MAX(created_at) FROM webhook_events') : null];
    }

    private static function guard(callable $f): mixed
    {
        try { return $f(); } catch (GraphException $e) { throw new ApiException($e->kind === GraphException::PERMANENT ? 422 : 502, 'Meta: ' . $e->getMessage()); }
    }

    public function connect(Request $r): array
    {
        RateLimit::hit("connect|{$r->wid}", 20, 3600);
        if (Config::get('meta.app_id') === '' || Config::get('meta.app_secret') === '') throw new ApiException(503, 'The Meta app is not configured on the server yet');
        $v = new V($r->body());
        $waba = $v->str('waba_id', 40); $num = $v->str('phone_number_id', 40, false); $pin = $v->opt('pin', 6);
        foreach (['waba_id' => $waba, 'phone_number_id' => $num] as $k => $x) if ($x !== '' && !preg_match('/^\d{5,40}$/', $x)) $v->err($k, 'Digits only');
        if ($pin !== null && !preg_match('/^\d{6}$/', $pin)) $v->err('pin', 'Use 6 digits');
        $code = $v->str('code', 2000, false);
        $tok = $code === '' ? $v->str('access_token', 1000) : '';
        if ($tok !== '' && !preg_match('/^[\x21-\x7e]+$/', $tok)) $v->err('access_token', 'Invalid token');
        $v->done();
        return self::finish($r, fn() => Accounts::connect($r->wid, $waba, $num, $code !== '' ? WhatsAppService::exchangeCode($code) : $tok, $pin));
    }

    /** Super admin only: the server's own token must never be usable from a customer's workspace. */
    public function testServer(Request $r): array
    {
        RateLimit::hit('wa-test|' . $r->uid(), 10, 600);
        $m = Config::get('meta');
        return ConnectionTest::run($m['access_token'], $m['waba_id'], $m['phone_number_id']);
    }

    public function connectServer(Request $r): array
    {
        if (!$r->wid || !$r->can('admin')) throw new ApiException(403, 'Open a workspace you administer first');
        RateLimit::hit("connect|{$r->wid}", 20, 3600);
        $m = Config::get('meta');
        foreach (['access_token' => 'WHATSAPP_ACCESS_TOKEN', 'waba_id' => 'WHATSAPP_BUSINESS_ACCOUNT_ID', 'phone_number_id' => 'WHATSAPP_PHONE_NUMBER_ID'] as $k => $n) if ($m[$k] === '') throw new ApiException(422, "$n is not set on the server");
        if (!ctype_digit($m['waba_id']) || !ctype_digit($m['phone_number_id'])) throw new ApiException(422, 'The WhatsApp IDs on the server must contain digits only');
        return self::finish($r, fn() => Accounts::connect($r->wid, $m['waba_id'], $m['phone_number_id'], $m['access_token'], null));
    }

    public function testAccount(Request $r): array
    {
        $a = V::own('whatsapp_accounts', $r->id(), $r->wid);
        RateLimit::hit("check|{$r->wid}", 30, 600);
        if ($a['status'] === 'disconnected') throw new ApiException(409, 'This account is disconnected');
        Accounts::refresh($a);
        $token = self::guard(fn() => WhatsAppService::token((int) $a['id']));
        $num = (string) DB::val('SELECT phone_number_id FROM whatsapp_numbers WHERE whatsapp_account_id=? ORDER BY id LIMIT 1', [$a['id']]);
        return ConnectionTest::run($token, $a['waba_id'], $num);
    }

    private static function finish(Request $r, callable $connect): array
    {
        $id = self::guard($connect);
        Util::log($r->wid, $r->uid(), 'whatsapp_connected', 'whatsapp_account', $id);
        $a = V::own('whatsapp_accounts', $id, $r->wid);
        // Connected already; a slow template list must not turn that into an error.
        try { Template::sync($a); } catch (GraphException) {}
        return ['id' => $id];
    }

    public function check(Request $r): array
    {
        $a = V::own('whatsapp_accounts', $r->id(), $r->wid);
        RateLimit::hit("check|{$r->wid}", 30, 600);
        if ($a['status'] === 'disconnected') throw new ApiException(409, 'This account is disconnected');
        Accounts::refresh($a);
        return DB::one('SELECT status,last_error FROM whatsapp_accounts WHERE id=?', [$a['id']]);
    }

    public function disconnect(Request $r): array
    {
        Accounts::disconnect(V::own('whatsapp_accounts', $r->id(), $r->wid));
        Util::log($r->wid, $r->uid(), 'whatsapp_disconnected', 'whatsapp_account', $r->id());
        return [];
    }

    public function templates(Request $r): array
    {
        return array_map(fn($t) => ['spec' => Template::spec($t), 'components' => Util::arr($t['components'])] + $t,
            DB::all("SELECT t.*,a.name account_name FROM message_templates t JOIN whatsapp_accounts a ON a.id=t.whatsapp_account_id WHERE t.workspace_id=? AND t.status<>'DELETED' ORDER BY t.name,t.language", [$r->wid]));
    }

    public function syncTemplates(Request $r): array
    {
        RateLimit::hit("sync|{$r->wid}", 20, 600);
        $n = 0;
        foreach (DB::all("SELECT * FROM whatsapp_accounts WHERE workspace_id=? AND status<>'disconnected'", [$r->wid]) as $a) $n += self::guard(fn() => Template::sync($a));
        return ['count' => $n];
    }

    public function createTemplate(Request $r): array
    {
        $v = new V($r->body());
        $a = V::own('whatsapp_accounts', $v->int('whatsapp_account_id', 1, PHP_INT_MAX), $r->wid);
        $name = $v->str('name', 512); $lang = $v->str('language', 15); $cat = $v->in('category', ['MARKETING', 'UTILITY', 'AUTHENTICATION']);
        if (!preg_match('/^[a-z0-9_]+$/', $name)) $v->err('name', 'Lowercase letters, numbers and underscores only');
        if (!preg_match('/^[a-z]{2,3}(_[A-Z]{2})?$/', $lang)) $v->err('language', 'Use a code such as en_US');
        $t = ['name' => $name, 'language' => $lang, 'category' => $cat];
        if ($cat === 'AUTHENTICATION') {
            // Meta fixes the wording of authentication templates.
            $t['components'] = [['type' => 'BODY', 'add_security_recommendation' => true], ['type' => 'FOOTER', 'code_expiration_minutes' => 10], ['type' => 'BUTTONS', 'buttons' => [['type' => 'OTP', 'otp_type' => 'COPY_CODE']]]];
        } else {
            $head = $v->str('header', 60, false); $body = $v->str('body', 1024); $foot = $v->str('footer', 60, false);
            preg_match_all('/\{\{(\d+)\}\}/', $body, $m);
            $nums = array_values(array_unique(array_map('intval', $m[1])));
            sort($nums);
            if ($nums !== ($nums ? range(1, count($nums)) : [])) $v->err('body', 'Number variables {{1}}, {{2}} in order');
            if (preg_match('/\{\{(?!\d+\}\})/', $body)) $v->err('body', 'Use numbered variables such as {{1}}');
            if (str_contains($head . $foot, '{{')) $v->err('header', 'Variables are supported in the body only');
            $ex = array_values(array_filter(array_map(fn($x) => is_string($x) ? trim($x) : '', $v->list('examples')), fn($x) => $x !== ''));
            if (count($ex) !== count($nums)) $v->err('examples', 'Add one example for each variable');
            $t['components'] = array_values(array_filter([$head !== '' ? ['type' => 'HEADER', 'format' => 'TEXT', 'text' => $head] : null,
                ['type' => 'BODY', 'text' => $body] + ($ex ? ['example' => ['body_text' => [$ex]]] : []), $foot !== '' ? ['type' => 'FOOTER', 'text' => $foot] : null]));
        }
        $v->done();
        $res = self::guard(fn() => WhatsAppService::forAccount((int) $a['id'])->createTemplate($a['waba_id'], $t));
        Util::log($r->wid, $r->uid(), 'template_created', null, null, $name);
        try { Template::sync($a); } catch (GraphException) {}
        return ['meta_id' => $res['id'] ?? null, 'status' => $res['status'] ?? null];
    }
}
