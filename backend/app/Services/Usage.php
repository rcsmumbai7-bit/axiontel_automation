<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{ApiException, DB};

final class Usage
{
    /** Outgoing messages this calendar month (UTC), excluding ones that were never sent. */
    public static function messages(int $wid): int
    {
        return (int) DB::val("SELECT COUNT(*) FROM messages WHERE workspace_id=? AND direction='out' AND status NOT IN ('failed','cancelled') AND created_at>=?", [$wid, gmdate('Y-m-01 00:00:00')]);
    }

    public static function contacts(int $wid): int { return (int) DB::val('SELECT COUNT(*) FROM contacts WHERE workspace_id=?', [$wid]); }

    public static function members(int $wid): int
    {
        return (int) DB::val('SELECT COUNT(*) FROM workspace_members WHERE workspace_id=?', [$wid])
            + (int) DB::val('SELECT COUNT(*) FROM workspace_invitations WHERE workspace_id=? AND accepted_at IS NULL AND expires_at>UTC_TIMESTAMP()', [$wid]);
    }

    /** Call first inside a transaction: serialises everything that counts against the plan. */
    public static function lock(int $wid): ?array { return DB::one('SELECT * FROM subscriptions WHERE workspace_id=? FOR UPDATE', [$wid]); }

    public static function room(int $wid, string $what): int
    {
        return (int) DB::val("SELECT {$what}_limit FROM subscriptions WHERE workspace_id=?", [$wid]) - ($what === 'contact' ? self::contacts($wid) : self::members($wid));
    }

    public static function need(int $wid, string $what): void
    {
        self::lock($wid);
        if (self::room($wid, $what) < 1) throw new ApiException(402, "Your plan's $what limit has been reached");
    }
}
