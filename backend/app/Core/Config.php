<?php
declare(strict_types=1);
namespace App\Core;

final class Config
{
    /** Environment names that override config.php. */
    public const ENV = [
        'META_APP_ID' => 'app_id', 'META_APP_SECRET' => 'app_secret', 'META_CONFIG_ID' => 'config_id', 'META_GRAPH_VERSION' => 'graph_version',
        'WHATSAPP_ACCESS_TOKEN' => 'access_token', 'WHATSAPP_PHONE_NUMBER_ID' => 'phone_number_id', 'WHATSAPP_BUSINESS_ACCOUNT_ID' => 'waba_id',
        'WHATSAPP_WEBHOOK_VERIFY_TOKEN' => 'verify_token',
    ];
    private static ?array $data = null;

    public static function get(string $path, mixed $default = null): mixed
    {
        self::$data ??= self::load();
        $v = self::$data;
        foreach (explode('.', $path) as $k) {
            if (!is_array($v) || !array_key_exists($k, $v)) return $default;
            $v = $v[$k];
        }
        return $v;
    }

    /** Real environment variables win, then the .env file beside config.php, then config.php. Empty values are ignored. */
    private static function load(): array
    {
        $file = getenv('AXIONTEL_CONFIG') ?: BASE . '/config/config.php';
        $c = require $file;
        $env = self::envFile(getenv('AXIONTEL_ENV_FILE') ?: dirname($file) . '/.env');
        foreach (self::ENV as $name => $key) {
            $v = trim((string) (getenv($name) ?: ($env[$name] ?? '')));
            $c['meta'][$key] = $v !== '' ? $v : trim((string) ($c['meta'][$key] ?? ''));
        }
        return $c;
    }

    public static function envFile(string $path): array
    {
        $out = [];
        if (!is_file($path)) return $out;
        foreach (preg_split('/\R/', preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($path))) as $l) {
            if (preg_match('/^\s*([A-Z_]+)\s*=\s*(.*?)\s*$/', $l, $m)) $out[$m[1]] = preg_replace('/^(["\'])(.*)\1$/', '$2', $m[2]);
        }
        return $out;
    }
}
