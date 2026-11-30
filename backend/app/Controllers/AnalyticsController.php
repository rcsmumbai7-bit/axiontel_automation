<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{ApiException, DB, Request, Util};
use App\Services\CampaignService;

final class AnalyticsController
{
    /** Dates are calendar days in the workspace timezone. @return array{0:string,1:string,2:string,3:string,4:\DateTimeZone} */
    private static function range(Request $r): array
    {
        $tz = new \DateTimeZone((string) DB::val('SELECT timezone FROM workspaces WHERE id=?', [$r->wid]));
        $today = (new \DateTimeImmutable('now', $tz))->format('Y-m-d');
        $get = function (string $k, string $def) use ($r) {
            $v = $r->q($k) ?: $def;
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
            if (!$d || $d->format('Y-m-d') !== $v) throw new ApiException(422, 'Dates must be YYYY-MM-DD');
            return $v;
        };
        $to = $get('to', $today);
        $from = $get('from', (new \DateTimeImmutable($to))->modify('-6 days')->format('Y-m-d'));
        $a = new \DateTimeImmutable($from, $tz);
        $b = (new \DateTimeImmutable($to, $tz))->modify('+1 day');
        if ($a >= $b || $a->diff($b)->days > 367) throw new ApiException(422, 'Choose a range of up to one year');
        return [Util::at($a->getTimestamp()), Util::at($b->getTimestamp()), $from, $to, $tz];
    }

    private static function totals(int $wid, string $a, string $b): array
    {
        return array_map('intval', DB::one("SELECT COUNT(*) total, COALESCE(SUM(direction='in'),0) received, COALESCE(SUM(direction='out' AND sent_at IS NOT NULL AND status<>'failed'),0) sent,
            COALESCE(SUM(delivered_at IS NOT NULL),0) delivered, COALESCE(SUM(read_at IS NOT NULL),0) `read`, COALESCE(SUM(direction='out' AND status='failed' AND error_code<>-1),0) failed,
            COALESCE(SUM(direction='out' AND status='failed' AND error_code=-1),0) unconfirmed, COALESCE(SUM(status='queued'),0) queued
            FROM messages WHERE workspace_id=? AND created_at>=? AND created_at<?", [$wid, $a, $b]));
    }

    private static function daily(int $wid, string $a, string $b, string $from, string $to, \DateTimeZone $tz): array
    {
        // Grouped by quarter hour in UTC, then folded into local days in PHP: named timezones are often not loaded in shared MySQL.
        $q = fn(string $t, string $sel, string $w) => DB::all("SELECT FLOOR(UNIX_TIMESTAMP(created_at)/900)*900 ts,$sel FROM $t WHERE workspace_id=? AND created_at>=? AND created_at<? $w GROUP BY ts", [$wid, $a, $b]);
        $days = [];
        for ($d = new \DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) $days[$d->format('Y-m-d')] = ['date' => $d->format('Y-m-d'), 'sent' => 0, 'received' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0, 'contacts' => 0];
        $add = function (array $rows) use (&$days, $tz) {
            foreach ($rows as $x) {
                $k = (new \DateTimeImmutable('@' . (int) $x['ts']))->setTimezone($tz)->format('Y-m-d');
                unset($x['ts']);
                if (isset($days[$k])) foreach ($x as $c => $n) $days[$k][$c] += (int) $n;
            }
        };
        $add($q('messages', "SUM(direction='out' AND sent_at IS NOT NULL AND status<>'failed') sent,SUM(direction='in') received,SUM(delivered_at IS NOT NULL) delivered,SUM(read_at IS NOT NULL) `read`,SUM(direction='out' AND status='failed' AND error_code<>-1) failed", ''));
        $add($q('contacts', 'COUNT(*) contacts', ''));
        return array_values($days);
    }

    public function dashboard(Request $r): array
    {
        [$a, $b, $from, $to, $tz] = self::range($r);
        $w = $r->wid;
        $camp = DB::all('SELECT id,name,status,created_at FROM campaigns WHERE workspace_id=? ORDER BY id DESC LIMIT 5', [$w]);
        return ['range' => [$from, $to], 'totals' => self::totals($w, $a, $b), 'daily' => self::daily($w, $a, $b, $from, $to, $tz),
            'contacts' => (int) DB::val('SELECT COUNT(*) FROM contacts WHERE workspace_id=?', [$w]),
            'active_conversations' => (int) DB::val("SELECT COUNT(*) FROM conversations WHERE workspace_id=? AND status<>'closed' AND last_message_at IS NOT NULL", [$w]),
            'campaigns' => (int) DB::val('SELECT COUNT(*) FROM campaigns WHERE workspace_id=?', [$w]),
            'recent_conversations' => DB::all('SELECT v.id,v.last_preview,v.last_message_at,v.unread_count,c.name,c.phone FROM conversations v JOIN contacts c ON c.id=v.contact_id WHERE v.workspace_id=? AND v.last_message_at IS NOT NULL ORDER BY v.last_message_at DESC LIMIT 5', [$w]),
            'recent_campaigns' => array_map(fn($c) => $c + ['stats' => CampaignService::stats((int) $c['id'])], $camp),
            'accounts' => DB::all('SELECT id,name,status,last_error FROM whatsapp_accounts WHERE workspace_id=?', [$w])];
    }

    public function report(Request $r): array
    {
        [$a, $b, $from, $to, $tz] = self::range($r);
        $camp = DB::all("SELECT id,name,status FROM campaigns WHERE workspace_id=? AND started_at>=? AND started_at<? ORDER BY id DESC LIMIT 20", [$r->wid, $a, $b]);
        return ['range' => [$from, $to], 'totals' => self::totals($r->wid, $a, $b), 'daily' => self::daily($r->wid, $a, $b, $from, $to, $tz),
            'campaigns' => array_map(fn($c) => $c + ['stats' => CampaignService::stats((int) $c['id'])], $camp), 'agents' => self::agents($r->wid, $a, $b)];
    }

    private static function agents(int $wid, string $a, string $b): array
    {
        return DB::all("SELECT u.name,(SELECT COUNT(*) FROM messages m WHERE m.workspace_id=w.workspace_id AND m.sent_by=u.id AND m.status<>'failed' AND m.sent_at>=? AND m.sent_at<?) sent,
            (SELECT COUNT(DISTINCT m.conversation_id) FROM messages m WHERE m.workspace_id=w.workspace_id AND m.sent_by=u.id AND m.status<>'failed' AND m.sent_at>=? AND m.sent_at<?) conversations,
            (SELECT COUNT(*) FROM conversations v WHERE v.workspace_id=w.workspace_id AND v.assigned_user_id=u.id AND v.status<>'closed') assigned
            FROM workspace_members w JOIN users u ON u.id=w.user_id WHERE w.workspace_id=? ORDER BY sent DESC", [$a, $b, $a, $b, $wid]);
    }

    public function export(Request $r): bool
    {
        [$a, $b, $from, $to, $tz] = self::range($r);
        Util::csv("analytics-$from-$to", ['date', 'sent', 'received', 'delivered', 'read', 'failed', 'new_contacts'], self::daily($r->wid, $a, $b, $from, $to, $tz));
        return false;
    }
}
