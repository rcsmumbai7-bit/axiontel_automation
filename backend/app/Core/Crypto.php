<?php
declare(strict_types=1);
namespace App\Core;

final class Crypto
{
    private static function key(): string
    {
        $k = base64_decode((string) Config::get('app_key', ''), true);
        if ($k === false || strlen($k) !== 32) throw new \RuntimeException('app_key must be 32 bytes, base64 encoded');
        return $k;
    }

    public static function encrypt(string $s): string
    {
        $iv = random_bytes(12);
        $ct = openssl_encrypt($s, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        return base64_encode($iv . $tag . $ct);
    }

    public static function decrypt(string $s): string
    {
        $b = (string) base64_decode($s, true);
        if (strlen($b) < 28) throw new CredentialException('Stored credential is damaged');
        $p = openssl_decrypt(substr($b, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($b, 0, 12), substr($b, 12, 16));
        if ($p === false) throw new CredentialException('Stored credential cannot be decrypted; check app_key');
        return $p;
    }
}
