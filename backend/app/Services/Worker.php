<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{Config, DB, Log, Util};

final class Worker
{
    /** Named lock: overlapping cron runs exit at once. The database releases it if the process dies. */
    public static function exclusive(string $name, callable $fn): void
    {
        $k = substr('axiontel_' . $name . '_' . Config::get('db.name'), 0, 64);
        if ((int) DB::val('SELECT GET_LOCK(?,0)', [$k]) !== 1) return;
        try { $fn(); } finally { DB::val('SELECT RELEASE_LOCK(?)', [$k]); }
    }

    public static function queue(): void
    {
        $end = time() + (int) Config::get('worker_seconds', 50);
        $nextSchedule = 0;
        do {
            if (time() >= $nextSchedule) { self::schedule(); $nextSchedule = time() + 10; }
            $n = Queue::batch();
            if ($n === 0 && time() < $end) sleep(2);
        } while (time() < $end);
    }

    public static function schedule(): void
    {
        foreach ([[Queue::class, 'recover'], [CampaignService::class, 'tick'], [Automation::class, 'scheduled']] as $f) {
            try { $f(); } catch (\Throwable $e) { Log::exception($e); } // one broken item must not stop the queue
        }
    }

    public static function maintenance(): void
    {
        $now = Util::now();
        DB::exec('DELETE FROM sessions WHERE expires_at<?', [$now]);
        DB::exec('DELETE FROM rate_limits WHERE expires_at<?', [$now]);
        DB::exec('DELETE FROM password_resets WHERE expires_at<?', [Util::at(time() - 86400)]);
        DB::exec("DELETE FROM message_queue WHERE status IN ('done','cancelled') AND updated_at<? LIMIT 20000", [Util::at(time() - 30 * 86400)]);
        DB::exec("DELETE FROM webhook_events WHERE status='processed' AND created_at<? LIMIT 20000", [Util::at(time() - 30 * 86400)]);
        DB::exec("UPDATE webhook_events SET payload=NULL WHERE status='failed' AND payload IS NOT NULL AND created_at<?", [Util::at(time() - 30 * 86400)]); // customer content
        DB::exec('DELETE FROM notifications WHERE created_at<? LIMIT 20000', [Util::at(time() - 90 * 86400)]);
        foreach (glob(STORAGE . '/logs/*.log') as $f) if (filemtime($f) < time() - 30 * 86400) @unlink($f);
        foreach (DB::all("SELECT * FROM whatsapp_accounts WHERE status<>'disconnected' AND (last_checked_at IS NULL OR last_checked_at<?) LIMIT 50", [Util::at(time() - 3600 * 6)]) as $a) {
            try {
                Accounts::refresh($a);
                Template::sync($a);
            } catch (\Throwable $e) {
                Log::exception($e);
            }
        }
    }
}
