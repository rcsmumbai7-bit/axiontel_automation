<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{Config, Crypto, Util};

final class Mailer
{
    /** Queued, so a slow mail server never delays a page, and failures are retried. */
    public static function send(string $to, string $subject, string $text): void
    {
        if (Config::get('mail.driver') === 'log') {
            file_put_contents(STORAGE . '/mail/' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(4)) . '.txt', "To: $to\nSubject: $subject\n\n$text\n");
            return;
        }
        // Encrypted because the text contains sign-in links.
        Queue::push('mail', ['data' => Crypto::encrypt(Util::json([$to, $subject, $text]))], 'mail:' . bin2hex(random_bytes(16)), null, 1);
    }

    public static function process(array $p): void
    {
        [$to, $subject, $text] = Util::arr(Crypto::decrypt($p['data']));
        self::deliver($to, $subject, $text);
    }

    /** Throws when the mail server refuses. Messages never contain the recipient, text or password. */
    public static function deliver(string $to, string $subject, string $text): void
    {
        $c = Config::get('mail');
        $from = $c['from'];
        if (preg_match('/[\r\n<>]/', $to . $from)) throw new \RuntimeException('Invalid mail address');
        $sub = mb_encode_mimeheader($subject, 'UTF-8');
        $head = "From: AXIONTEL Automation <$from>\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: base64";
        $body = chunk_split(base64_encode($text));
        if ($c['driver'] === 'mail') {
            if (!@mail($to, $sub, $body, $head, "-f$from")) throw new \RuntimeException('PHP mail() refused the message');
            return;
        }
        $s = $c['smtp'];
        $msg = fopen('php://temp', 'r+');
        fwrite($msg, 'Date: ' . gmdate('r') . "\r\nMessage-ID: <" . bin2hex(random_bytes(16)) . '@' . substr(strrchr($from, '@') ?: '@localhost', 1) . ">\r\nTo: $to\r\nSubject: $sub\r\n$head\r\n\r\n$body");
        rewind($msg);
        // Port 465 is TLS from the start; any other port must upgrade with STARTTLS or the send fails.
        $ch = curl_init(((int) $s['port'] === 465 ? 'smtps' : 'smtp') . "://{$s['host']}:{$s['port']}");
        curl_setopt_array($ch, [CURLOPT_USE_SSL => CURLUSESSL_ALL, CURLOPT_USERNAME => $s['user'], CURLOPT_PASSWORD => $s['pass'], CURLOPT_MAIL_FROM => "<$from>", CURLOPT_MAIL_RCPT => ["<$to>"],
            CURLOPT_UPLOAD => true, CURLOPT_INFILE => $msg, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30]);
        curl_exec($ch);
        if ($no = curl_errno($ch)) throw new \RuntimeException("Mail server error $no: " . (match ($no) {
            67 => 'it refused the username or password', CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT, CURLE_OPERATION_TIMEOUTED => 'it could not be reached',
            60 => 'its security certificate could not be verified', default => 'it did not accept the message (reply ' . curl_getinfo($ch, CURLINFO_RESPONSE_CODE) . ')',
        }));
    }
}
