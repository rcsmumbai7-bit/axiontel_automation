<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{ApiException, DB, Request, Util};
use App\Services\{Automation, Consent, Usage};
use App\Validators\V;

final class ContactController
{
    private static function filter(Request $r): array
    {
        $w = 'c.workspace_id=?';
        $p = [$r->wid];
        if (($s = $r->q('search')) !== '') {
            $w .= ' AND (c.name LIKE ? OR c.phone LIKE ? OR c.email LIKE ? OR c.company LIKE ?)';
            $digits = preg_replace('/\D/', '', $s);
            array_push($p, Util::like($s), Util::like($digits !== '' ? $digits : $s), Util::like($s), Util::like($s));
        }
        if ($t = (int) $r->q('tag_id')) { $w .= ' AND EXISTS (SELECT 1 FROM contact_tag_assignments x WHERE x.contact_id=c.id AND x.tag_id=?)'; $p[] = $t; }
        if (in_array($o = $r->q('opt_in'), ['unknown', 'opted_in', 'opted_out'], true)) { $w .= ' AND c.opt_in_status=?'; $p[] = $o; }
        return [$w, $p];
    }

    public static function withTags(array $rows): array
    {
        if (!$rows) return [];
        $ids = array_column($rows, 'id');
        $tags = [];
        foreach (DB::all('SELECT a.contact_id,t.id,t.name,t.color FROM contact_tag_assignments a JOIN contact_tags t ON t.id=a.tag_id WHERE a.contact_id IN (' . DB::in($ids) . ') ORDER BY t.name', $ids) as $t) {
            $tags[$t['contact_id']][] = ['id' => $t['id'], 'name' => $t['name'], 'color' => $t['color']];
        }
        return array_map(fn($c) => $c + ['tags' => $tags[$c['id']] ?? []], $rows);
    }

    public function index(Request $r): array
    {
        [$p, $n, $o] = $r->paging();
        [$w, $a] = self::filter($r);
        return ['items' => self::withTags(DB::all("SELECT c.* FROM contacts c WHERE $w ORDER BY c.id DESC LIMIT $n OFFSET $o", $a)), 'total' => (int) DB::val("SELECT COUNT(*) FROM contacts c WHERE $w", $a), 'page' => $p, 'per_page' => $n];
    }

    public function show(Request $r): array
    {
        $c = self::withTags([V::own('contacts', $r->id(), $r->wid)])[0];
        $c['consents'] = DB::all('SELECT c.status,c.source,c.created_at,u.name user_name FROM contact_consents c LEFT JOIN users u ON u.id=c.user_id WHERE c.contact_id=? ORDER BY c.id DESC LIMIT 50', [$c['id']]);
        $c['activity'] = DB::all("SELECT a.action,a.detail,a.created_at,u.name user_name FROM activity_logs a LEFT JOIN users u ON u.id=a.user_id WHERE a.workspace_id=? AND a.entity='contact' AND a.entity_id=? ORDER BY a.id DESC LIMIT 50", [$r->wid, $c['id']]);
        $c['messages'] = DB::one("SELECT COALESCE(SUM(direction='in'),0) received,COALESCE(SUM(direction='out' AND sent_at IS NOT NULL AND status<>'failed'),0) sent,MAX(created_at) last_at FROM messages WHERE contact_id=?", [$c['id']]);
        $c['conversation_id'] = DB::val('SELECT id FROM conversations WHERE contact_id=? ORDER BY last_message_at DESC LIMIT 1', [$c['id']]);
        return $c;
    }

    private static function input(Request $r, V $v, bool $noPhone = false): array
    {
        $raw = $v->str('phone', 32, !$noPhone);
        $phone = Util::phone($raw, (string) DB::val('SELECT default_country_code FROM workspaces WHERE id=?', [$r->wid]));
        if (!$phone && !($noPhone && $raw === '')) $v->err('phone', 'Enter a valid phone number with country code');
        $row = ['name' => $v->str('name', 190, false), 'phone' => $phone, 'email' => $v->email('email', false), 'company' => $v->opt('company')];
        foreach ($ids = $v->ids('tag_ids') as $t) if (!DB::val('SELECT 1 FROM contact_tags WHERE id=? AND workspace_id=?', [$t, $r->wid])) $v->err('tag_ids', 'Unknown tag');
        return [$row, $ids];
    }

    private static function setTags(Request $r, int $cid, array $ids): void
    {
        $old = DB::col('SELECT tag_id FROM contact_tag_assignments WHERE contact_id=?', [$cid]);
        foreach (array_diff($old, $ids) as $t) DB::exec('DELETE FROM contact_tag_assignments WHERE contact_id=? AND tag_id=?', [$cid, $t]);
        $conv = DB::val('SELECT id FROM conversations WHERE contact_id=? ORDER BY last_message_at DESC LIMIT 1', [$cid]);
        foreach (array_diff($ids, $old) as $t) {
            DB::insert('contact_tag_assignments', ['contact_id' => $cid, 'tag_id' => $t, 'workspace_id' => $r->wid]);
            Automation::event($r->wid, 'tag_added', $cid, $conv ? (int) $conv : null, '', "$cid:$t:" . bin2hex(random_bytes(6)), ['tag_id' => (int) $t]);
        }
    }

    public function create(Request $r): array
    {
        $v = new V($r->body());
        [$row, $tags] = self::input($r, $v);
        $optIn = $v->bool('opted_in');
        $src = $v->str('consent_source', 190, $optIn);
        $v->done();
        $id = DB::tx(function () use ($r, $row, $tags, $optIn, $src) {
            Usage::need($r->wid, 'contact');
            $id = DB::tryInsert('contacts', $row + ['workspace_id' => $r->wid]) ?? throw new ApiException(409, 'A contact with this phone number already exists', ['phone' => 'Already exists']);
            if ($optIn) Consent::set($r->wid, $id, 'opted_in', $src, $r->uid());
            self::setTags($r, $id, $tags);
            Util::log($r->wid, $r->uid(), 'contact_created', 'contact', $id);
            Automation::event($r->wid, 'new_contact', $id, null, '', "contact:$id");
            return $id;
        });
        return ['id' => $id];
    }

    public function update(Request $r): array
    {
        $c = V::own('contacts', $r->id(), $r->wid);
        $v = new V($r->body());
        // People who hide their number are known only by Meta's id.
        [$row, $tags] = self::input($r, $v, $c['phone'] === null && $c['bsuid'] !== null);
        $v->done();
        DB::tx(function () use ($r, $c, $row, $tags) {
            try {
                DB::update('contacts', $row, 'id=?', [$c['id']]);
            } catch (\PDOException $e) {
                if (($e->errorInfo[1] ?? 0) === 1062) throw new ApiException(409, 'A contact with this phone number already exists', ['phone' => 'Already exists']);
                throw $e;
            }
            // Consent belongs to the number that gave it.
            if ($c['phone'] && $c['phone'] !== $row['phone'] && $c['opt_in_status'] === 'opted_in') DB::update('contacts', ['opt_in_status' => 'unknown', 'opt_in_at' => null], 'id=?', [$c['id']]);
            if ($c['phone'] && $c['phone'] !== $row['phone']) DB::update('contacts', ['bsuid' => null], 'id=?', [$c['id']]);
            self::setTags($r, (int) $c['id'], $tags);
            Util::log($r->wid, $r->uid(), 'contact_updated', 'contact', (int) $c['id']);
        });
        return [];
    }

    public function consent(Request $r): array
    {
        $c = V::own('contacts', $r->id(), $r->wid);
        $v = new V($r->body());
        $st = $v->in('status', ['opted_in', 'opted_out']); $src = $v->str('source', 190);
        $v->done();
        if ($st === 'opted_in' && $c['opt_in_status'] === 'opted_out' && !$r->can('manager')) throw new ApiException(403, 'Only a manager can opt a contact back in');
        Consent::set($r->wid, (int) $c['id'], $st, $src, $r->uid());
        Util::log($r->wid, $r->uid(), $st, 'contact', (int) $c['id'], $src);
        return [];
    }

    public function delete(Request $r): array
    {
        V::own('contacts', $r->id(), $r->wid);
        DB::exec('DELETE FROM contacts WHERE id=? AND workspace_id=?', [$r->id(), $r->wid]);
        Util::log($r->wid, $r->uid(), 'contact_deleted', 'contact', $r->id());
        return [];
    }

    public function import(Request $r): array
    {
        $f = $_FILES['file'] ?? null;
        if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) throw new ApiException(422, 'Choose a CSV file to import');
        if ($f['size'] > 2 * 1048576) throw new ApiException(422, 'CSV must be under 2 MB');
        $v = new V($r->body());
        $optIn = $v->bool('opted_in');
        $src = $v->str('consent_source', 190, $optIn);
        $v->done();
        $h = fopen($f['tmp_name'], 'r');
        $head = fgetcsv($h, null, ',', '"', '') ?: [];
        $head = array_map(fn($x) => mb_strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $x))), $head);
        if (!in_array('phone', $head, true)) throw new ApiException(422, 'The first row must include a "phone" column. Optional: name, email, company, tags.');
        $cc = (string) DB::val('SELECT default_country_code FROM workspaces WHERE id=?', [$r->wid]);
        $out = ['created' => 0, 'duplicates' => 0, 'errors' => []];
        DB::tx(function () use ($h, $head, $cc, $r, $optIn, $src, &$out) {
            Usage::lock($r->wid);
            $room = Usage::room($r->wid, 'contact');
            $line = 1;
            while (($row = fgetcsv($h, null, ',', '"', '')) !== false) {
                if ($row === [null]) continue;
                if (++$line > 5001) { $out['errors'][] = 'Stopped after 5000 rows'; break; }
                $x = [];
                foreach ($head as $i => $k) $x[$k] = trim((string) ($row[$i] ?? ''));
                $err = null;
                $phone = Util::phone(ltrim($x['phone'], "'"), $cc);
                foreach ($x as $val) if (!mb_check_encoding($val, 'UTF-8')) $err = 'not UTF-8 text';
                if (!$phone) $err ??= 'invalid phone number';
                if (($x['email'] ?? '') !== '' && !filter_var($x['email'], FILTER_VALIDATE_EMAIL)) $err ??= 'invalid email';
                if (!$err && $out['created'] >= $room) { $out['errors'][] = "Row $line: plan contact limit reached"; break; }
                if ($err) { if (count($out['errors']) < 100) $out['errors'][] = "Row $line: $err"; continue; }
                $id = DB::tryInsert('contacts', ['workspace_id' => $r->wid, 'name' => mb_substr($x['name'] ?? '', 0, 190), 'phone' => $phone, 'email' => ($x['email'] ?? '') ?: null, 'company' => mb_substr($x['company'] ?? '', 0, 190) ?: null, 'source' => 'import']);
                if (!$id) { $out['duplicates']++; continue; }
                $out['created']++;
                if ($optIn) Consent::set($r->wid, $id, 'opted_in', $src, $r->uid());
                foreach (array_filter(array_map('trim', explode(';', $x['tags'] ?? ''))) as $t) {
                    $t = mb_substr($t, 0, 60);
                    DB::exec('INSERT IGNORE INTO contact_tags (workspace_id,name) VALUES (?,?)', [$r->wid, $t]);
                    DB::exec('INSERT IGNORE INTO contact_tag_assignments (contact_id,tag_id,workspace_id) SELECT ?,id,workspace_id FROM contact_tags WHERE workspace_id=? AND name=?', [$id, $r->wid, $t]);
                }
            }
            Util::log($r->wid, $r->uid(), 'contacts_imported', null, null, "{$out['created']} created");
        });
        return $out;
    }

    public function export(Request $r): bool
    {
        [$w, $p] = self::filter($r);
        Util::log($r->wid, $r->uid(), 'contacts_exported');
        $rows = DB::all("SELECT c.name,c.phone,c.email,c.company,(SELECT GROUP_CONCAT(t.name SEPARATOR ';') FROM contact_tag_assignments a JOIN contact_tags t ON t.id=a.tag_id WHERE a.contact_id=c.id) tags,c.opt_in_status,c.opt_in_at,c.opt_out_at,c.source,c.created_at FROM contacts c WHERE $w ORDER BY c.id", $p);
        Util::csv('contacts', ['name', 'phone', 'email', 'company', 'tags', 'opt_in_status', 'opt_in_at', 'opt_out_at', 'source', 'created_at'], $rows);
        return false;
    }

    public function tags(Request $r): array
    {
        return DB::all('SELECT t.id,t.name,t.color,COUNT(a.contact_id) contacts FROM contact_tags t LEFT JOIN contact_tag_assignments a ON a.tag_id=t.id WHERE t.workspace_id=? GROUP BY t.id,t.name,t.color ORDER BY t.name', [$r->wid]);
    }

    public function createTag(Request $r): array
    {
        $v = new V($r->body());
        $n = $v->str('name', 60); $c = $v->str('color', 7, false) ?: '#223CFF';
        if (!preg_match('/^#[0-9a-f]{6}$/i', $c)) $v->err('color', 'Choose a colour');
        $v->done();
        return ['id' => DB::tryInsert('contact_tags', ['workspace_id' => $r->wid, 'name' => $n, 'color' => $c]) ?? throw new ApiException(409, 'That tag already exists', ['name' => 'Already exists'])];
    }

    public function deleteTag(Request $r): array
    {
        V::own('contact_tags', $r->id(), $r->wid);
        DB::exec('DELETE FROM contact_tags WHERE id=?', [$r->id()]);
        return [];
    }
}
