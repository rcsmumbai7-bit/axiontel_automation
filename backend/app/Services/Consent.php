<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{DB, Util};

final class Consent
{
    public static function set(int $wid, int $contactId, string $status, string $source, ?int $uid = null): void
    {
        $set = $status === 'opted_in' ? ['opt_in_status' => $status, 'opt_in_at' => Util::now(), 'opt_out_at' => null] : ['opt_in_status' => $status, 'opt_out_at' => Util::now()];
        DB::update('contacts', $set, 'id=? AND workspace_id=?', [$contactId, $wid]);
        DB::insert('contact_consents', ['workspace_id' => $wid, 'contact_id' => $contactId, 'status' => $status, 'source' => mb_substr($source, 0, 190), 'user_id' => $uid]);
    }
}
