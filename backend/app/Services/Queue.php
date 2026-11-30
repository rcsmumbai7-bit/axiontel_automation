<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{DB, Log, Util};

final class Queue
{
    /** Null when the idempotency key was already queued. */
    public static function push(string $type, array $payload, string $key, ?int $wid, int $priority = 5): ?int
    {
        return DB::tryInsert('message_queue', ['workspace_id' => $wid, 'job_type' => $type, 'payload' => Util::json($payload), 'idempotency_key' => $key, 'priority' => $priority, 'next_attempt_at' => Util::now()]);
    }

    /** One UPDATE claims the rows, so two workers can never hold the same job. Works on MySQL and MariaDB. */
    private static function claim(int $n, string $where = '', array $p = []): array
    {
        $by = bin2hex(random_bytes(16));
        $now = Util::now();
        if (!DB::exec("UPDATE message_queue SET status='processing',locked_by=?,locked_at=? WHERE status='pending' AND next_attempt_at<=? $where ORDER BY priority,id LIMIT $n", [$by, $now, $now, ...$p])) return [];
        return DB::all('SELECT * FROM message_queue WHERE locked_by=? ORDER BY priority,id', [$by]);
    }

    public static function batch(int $n = 20): int
    {
        $jobs = self::claim($n);
        foreach ($jobs as $j) self::work($j);
        return count($jobs);
    }

    /** Try one job straight away so an agent's reply does not wait for cron. */
    public static function runNow(int $id): void
    {
        foreach (self::claim(1, 'AND id=?', [$id]) as $j) self::work($j);
    }

    private static function work(array $j): void
    {
        $p = Util::arr($j['payload']);
        // Refresh the lock per job: a slow batch must not let later jobs look abandoned. Lost the row? Skip it.
        if (!DB::exec("UPDATE message_queue SET locked_at=?,updated_at=UTC_TIMESTAMP() WHERE id=? AND locked_by=? AND status='processing'", [Util::now(), $j['id'], $j['locked_by']])
            && !DB::val("SELECT 1 FROM message_queue WHERE id=? AND locked_by=? AND status='processing'", [$j['id'], $j['locked_by']])) return;
        try {
            match ($j['job_type']) {
                'send' => Sender::process((int) $p['message_id']),
                'webhook' => WebhookProcessor::run((int) $p['event_id']),
                'mail' => Mailer::process($p),
                'automation' => Automation::run($p),
                default => throw new \RuntimeException('Unknown job type'),
            };
            self::finish($j, 'done');
        } catch (DeferException $e) {
            DB::update('message_queue', ['status' => 'pending', 'locked_by' => null, 'next_attempt_at' => Util::at(time() + $e->seconds), 'last_error' => $e->getMessage()], 'id=?', [$j['id']]);
        } catch (\Throwable $e) {
            $graph = $e instanceof GraphException;
            if (!$graph) Log::exception($e);
            $retry = (int) $j['retry_count'] + 1;
            // Non-Graph errors in a send are local (database etc.) and may follow a successful send, so they are never retried.
            $can = $graph ? $e->kind === GraphException::RETRY : $j['job_type'] !== 'send';
            $msg = mb_substr($e->getMessage(), 0, 500);
            if ($can && $retry <= (int) $j['max_retries']) {
                $wait = min(3600, 15 * 2 ** $retry) + random_int(0, 15);
                DB::update('message_queue', ['status' => 'pending', 'locked_by' => null, 'retry_count' => $retry, 'next_attempt_at' => Util::at(time() + $wait), 'last_error' => $msg], 'id=?', [$j['id']]);
                return;
            }
            self::finish($j, 'failed', $msg);
            if ($j['job_type'] === 'send') Sender::fail((int) $p['message_id'], $graph && $e->kind !== GraphException::UNKNOWN ? $e->metaCode : Sender::UNKNOWN, $graph ? $msg : 'Outcome unknown; not resent to avoid a duplicate');
            if ($j['job_type'] === 'webhook') DB::update('webhook_events', ['status' => 'failed', 'error' => $msg], 'id=?', [$p['event_id']]);
        }
    }

    private static function finish(array $j, string $status, ?string $err = null): void
    {
        DB::update('message_queue', ['status' => $status, 'last_error' => $err, 'locked_by' => null] + ($j['job_type'] === 'mail' ? ['payload' => '{}'] : []), 'id=?', [$j['id']]);
    }

    /** Jobs abandoned by a killed worker. */
    public static function recover(): void
    {
        foreach (DB::all("SELECT * FROM message_queue WHERE status='processing' AND locked_at<? LIMIT 200", [Util::at(time() - 600)]) as $j) {
            if ($j['job_type'] === 'send') {
                self::finish($j, 'failed', 'worker died');
                Sender::fail((int) Util::arr($j['payload'])['message_id'], Sender::UNKNOWN, 'Outcome unknown; not resent to avoid a duplicate');
            } else {
                DB::exec("UPDATE message_queue SET status=IF(retry_count>=max_retries,'failed','pending'),retry_count=retry_count+1,locked_by=NULL,next_attempt_at=? WHERE id=?", [Util::now(), $j['id']]);
            }
        }
    }
}
