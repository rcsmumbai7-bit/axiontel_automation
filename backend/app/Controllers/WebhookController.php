<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{ApiException, Config, DB, Request, Response};
use App\Services\Queue;

final class WebhookController
{
    public function handle(Request $r): void
    {
        match ($r->method) { 'GET' => $this->verify(), 'POST' => $this->receive($r), default => throw new ApiException(405, 'Method not allowed') };
    }

    private function verify(): void
    {
        // PHP turns the dots in hub.mode etc. into underscores.
        $s = fn(string $k) => is_string($_GET[$k] ?? null) ? $_GET[$k] : '';
        $want = (string) Config::get('meta.verify_token', '');
        if ($want === '' || $s('hub_mode') !== 'subscribe' || !hash_equals($want, $s('hub_verify_token'))) throw new ApiException(403, 'Verification failed');
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo $s('hub_challenge');
    }

    private function receive(Request $r): void
    {
        $raw = (string) file_get_contents('php://input', false, null, 0, 4 * 1048576);
        $secret = (string) Config::get('meta.app_secret', '');
        if ($secret === '' || !hash_equals('sha256=' . hash_hmac('sha256', $raw, $secret), $r->header('X-Hub-Signature-256'))) throw new ApiException(401, 'Invalid signature');
        if (!is_array(json_decode($raw, true))) throw new ApiException(400, 'Invalid JSON');
        $hash = hash('sha256', $raw);
        // Event and job commit together, so a 200 always means the event will be processed. A failure here returns 500 and Meta redelivers.
        DB::tx(function () use ($raw, $hash) {
            $id = DB::tryInsert('webhook_events', ['event_hash' => $hash, 'payload' => $raw]);
            if ($id) Queue::push('webhook', ['event_id' => $id], "wh:$hash", null, 1);
        });
        Response::json(null, 'Accepted');
    }
}
