<?php
declare(strict_types=1);
// Requeues failed webhook events, for use after the cause is fixed. Safe to repeat: processing ignores duplicates.
if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
use App\Core\{DB, Util};

echo DB::tx(function () {
    DB::exec("UPDATE message_queue q JOIN webhook_events e ON q.idempotency_key=CONCAT('wh:',e.event_hash) SET q.status='pending',q.retry_count=0,q.next_attempt_at=? WHERE e.status='failed' AND e.payload IS NOT NULL AND q.status='failed'", [Util::now()]);
    return DB::exec("UPDATE webhook_events SET status='pending',error=NULL WHERE status='failed' AND payload IS NOT NULL");
}), " event(s) requeued\n";
