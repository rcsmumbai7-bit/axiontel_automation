<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{Config, CredentialException, Crypto, DB, Log, Util};

final class WhatsAppService
{
    // https://developers.facebook.com/documentation/business-messaging/whatsapp/support/error-codes
    private const RETRYABLE = [2, 4, 80007, 130429, 131000, 131016, 131056, 133004, 134101, 2494100];

    public function __construct(private string $token) {}

    public static function forAccount(int $accountId): self { return new self(self::token($accountId)); }

    public static function token(int $accountId): string
    {
        $c = DB::val('SELECT ciphertext FROM api_credentials WHERE whatsapp_account_id=?', [$accountId]);
        if (!$c) throw new GraphException('WhatsApp account is disconnected', 190, GraphException::PERMANENT);
        try {
            return Crypto::decrypt($c);
        } catch (CredentialException) {
            // Nothing was sent, so callers can treat this like a revoked token.
            throw new GraphException('The stored token cannot be read. Connect the account again.', 190, GraphException::PERMANENT);
        }
    }

    /** Acts as the Meta app itself rather than as a customer. */
    public static function app(): self { return new self(Config::get('meta.app_id') . '|' . Config::get('meta.app_secret')); }
    public function getApp(): array { return $this->call('GET', (string) Config::get('meta.app_id'), ['fields' => 'id,name']); }

    // ---- sending ----
    /** @param array{phone:?string,bsuid:?string} $to */
    public function sendTextMessage(string $numberId, array $to, string $text, string $ref): string
    {
        return $this->send($numberId, $to, ['type' => 'text', 'text' => ['body' => $text, 'preview_url' => true]], $ref);
    }

    public function sendTemplateMessage(string $numberId, array $to, array $template, string $ref): string
    {
        return $this->send($numberId, $to, ['type' => 'template', 'template' => $template], $ref);
    }

    public function sendMediaMessage(string $numberId, array $to, string $type, array $media, string $ref): string
    {
        return $this->send($numberId, $to, ['type' => $type, $type => $media], $ref);
    }

    private function send(string $numberId, array $to, array $msg, string $ref): string
    {
        // Users with a username may have no visible phone; Meta then takes the business-scoped id in "recipient".
        $dest = $to['phone'] ? ['to' => $to['phone']] : ['recipient' => $to['bsuid']];
        $r = $this->call('POST', "$numberId/messages", ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'biz_opaque_callback_data' => $ref] + $dest + $msg);
        $id = $r['messages'][0]['id'] ?? null;
        if (!is_string($id)) throw new GraphException('Meta returned no message id', 0, GraphException::UNKNOWN);
        return $id;
    }

    public function uploadMedia(string $numberId, string $file, string $mime, string $name): string
    {
        $r = $this->call('POST', "$numberId/media", ['messaging_product' => 'whatsapp', 'type' => $mime, 'file' => new \CURLFile($file, $mime, $name)], true);
        return (string) ($r['id'] ?? throw new GraphException('Upload returned no id', 0, GraphException::PERMANENT));
    }

    /** @return array{0:string,1:string} body, mime */
    public function downloadMedia(string $mediaId): array
    {
        $m = $this->call('GET', rawurlencode($mediaId));
        $url = (string) ($m['url'] ?? '');
        // The token goes with this request, so only Meta's own hosts are allowed.
        $base = (string) Config::get('meta.graph_base');
        if (!preg_match('#^https://([a-z0-9-]+\.)*(fbsbx\.com|facebook\.com|fbcdn\.net|whatsapp\.net)/#', $url) && !(Config::get('env') === 'local' && str_starts_with($url, "$base/"))) {
            throw new GraphException('Unexpected media host', 0, GraphException::PERMANENT);
        }
        if ((int) ($m['file_size'] ?? 0) > 32 * 1048576) throw new GraphException('File is too large to display', 0, GraphException::PERMANENT);
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 40, CURLOPT_USERAGENT => 'axiontel-automation',
            CURLOPT_HTTPHEADER => ["Authorization: Bearer {$this->token}"]]);
        $b = curl_exec($ch);
        if ($b === false || curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200) throw new GraphException('Media download failed', 0, GraphException::RETRY);
        return [$b, (string) ($m['mime_type'] ?? 'application/octet-stream')];
    }

    // ---- reading ----
    public function getMessageTemplates(string $waba): array
    {
        return $this->pages("$waba/message_templates", ['fields' => 'id,name,language,category,status,parameter_format,rejected_reason,components', 'limit' => 100]);
    }

    public function createTemplate(string $waba, array $t): array { return $this->call('POST', "$waba/message_templates", $t); }

    public function getPhoneNumbers(string $waba): array
    {
        return $this->pages("$waba/phone_numbers", ['fields' => 'id,display_phone_number,verified_name,quality_rating,code_verification_status', 'limit' => 100]);
    }

    public function getPhoneNumberDetails(string $id): array
    {
        return $this->call('GET', $id, ['fields' => 'id,display_phone_number,verified_name,quality_rating,code_verification_status']);
    }

    /** Recipients per 24h, -1 for unlimited, null if Meta does not report it. */
    public function getMessagingLimit(string $id): ?int
    {
        foreach (['whatsapp_business_manager_messaging_limit', 'messaging_limit_tier'] as $f) {
            try {
                $tier = (string) ($this->call('GET', $id, ['fields' => $f])[$f] ?? '');
            } catch (GraphException) {
                continue; // the field name differs between Graph versions
            }
            if ($tier === 'TIER_UNLIMITED') return -1;
            if (preg_match('/^TIER_(\d+)(K?)$/', $tier, $m)) return (int) $m[1] * ($m[2] ? 1000 : 1);
        }
        return null;
    }

    public function getBusinessAccountDetails(string $waba): array { return $this->call('GET', $waba, ['fields' => 'id,name']); }
    public function subscribe(string $waba): void { $this->call('POST', "$waba/subscribed_apps"); }
    public function getSubscribedApps(string $waba): array { return $this->pages("$waba/subscribed_apps", []); }
    public function unsubscribe(string $waba): void { $this->call('DELETE', "$waba/subscribed_apps"); }
    public function register(string $numberId, string $pin): void { $this->call('POST', "$numberId/register", ['messaging_product' => 'whatsapp', 'pin' => $pin]); }

    /** Token must be valid and issued for our own Meta app, or webhooks would never reach us. */
    public function validateAccessToken(): array
    {
        $d = self::app()->call('GET', 'debug_token', ['input_token' => $this->token])['data'] ?? [];
        if (!($d['is_valid'] ?? false)) throw new GraphException('Access token is invalid or expired', 190, GraphException::PERMANENT);
        if ((string) ($d['app_id'] ?? '') !== (string) Config::get('meta.app_id')) throw new GraphException('Access token belongs to a different Meta app', 190, GraphException::PERMANENT);
        foreach (['whatsapp_business_messaging', 'whatsapp_business_management'] as $s) {
            if (!in_array($s, $d['scopes'] ?? [], true)) throw new GraphException("Access token is missing the $s permission", 200, GraphException::PERMANENT);
        }
        return $d;
    }

    public static function exchangeCode(string $code): string
    {
        $r = (new self(''))->call('GET', 'oauth/access_token', ['client_id' => Config::get('meta.app_id'), 'client_secret' => Config::get('meta.app_secret'), 'code' => $code]);
        return (string) ($r['access_token'] ?? throw new GraphException('Meta returned no token', 0, GraphException::PERMANENT));
    }

    // ---- webhooks ----
    public static function processWebhookEvent(array $event): void { WebhookProcessor::process($event); }
    public static function updateMessageStatus(array $number, array $status): void { WebhookProcessor::status($number, $status); }

    // ---- transport ----
    private function pages(string $path, array $q): array
    {
        $out = [];
        for ($i = 0; $i < 50; $i++) {
            $r = $this->call('GET', $path, $q);
            array_push($out, ...($r['data'] ?? []));
            $after = $r['paging']['cursors']['after'] ?? null;
            if (!$after || empty($r['paging']['next'])) break;
            $q['after'] = $after;
        }
        return $out;
    }

    private function call(string $method, string $path, array $data = [], bool $multipart = false): array
    {
        $url = rtrim((string) Config::get('meta.graph_base'), '/') . '/' . Config::get('meta.graph_version') . '/' . $path;
        if ($method === 'GET' && $data) $url .= '?' . http_build_query($data);
        $h = $this->token !== '' ? ["Authorization: Bearer {$this->token}"] : [];
        $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => $multipart ? 60 : 20, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_FOLLOWLOCATION => false];
        if ($method === 'POST') {
            $o[CURLOPT_POSTFIELDS] = $multipart ? $data : Util::json($data ?: new \stdClass());
            if (!$multipart) $h[] = 'Content-Type: application/json';
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, $o + [CURLOPT_HTTPHEADER => $h]);
        $raw = curl_exec($ch);
        $no = curl_errno($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($raw === false) {
            Log::write('warn', 'graph transport error', ['curl' => $no]);
            // Resolve/connect failures never reached Meta. Anything later may have.
            $kind = $method === 'GET' || in_array($no, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT, CURLE_SSL_CONNECT_ERROR, 60], true) ? GraphException::RETRY : GraphException::UNKNOWN;
            throw new GraphException('Could not reach Meta', 0, $kind);
        }
        $r = json_decode($raw, true);
        if ($http >= 200 && $http < 300 && is_array($r)) return $r;
        $e = is_array($r) ? ($r['error'] ?? []) : [];
        $code = (int) ($e['code'] ?? 0);
        $kind = in_array($code, self::RETRYABLE, true) || $http === 429 ? GraphException::RETRY
            : ($http >= 500 || $http < 400 ? GraphException::UNKNOWN : GraphException::PERMANENT);
        Log::write('warn', 'graph error', ['http' => $http, 'code' => $code, 'sub' => $e['error_subcode'] ?? null, 'trace' => $e['fbtrace_id'] ?? null]);
        $msg = $e['error_data']['details'] ?? $e['error_user_msg'] ?? $e['message'] ?? "Meta returned HTTP $http";
        throw new GraphException(mb_substr((string) $msg, 0, 400), $code, $kind, $http);
    }
}
