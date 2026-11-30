<?php
declare(strict_types=1);
// Integration tests over real HTTP and a real database. Needs AXIONTEL_CONFIG pointing at a throwaway database whose name ends in _test.
// Usage: php -c <ini> tests/run.php
if (PHP_SAPI !== 'cli') exit(1);
$store = sys_get_temp_dir() . '/axiontel_test_storage';
foreach (['mail', 'logs', 'tmp'] as $d) is_dir("$store/$d") || mkdir("$store/$d", 0700, true);
putenv("AXIONTEL_STORAGE=$store"); // never the running app's mail and logs
require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\{Config, Crypto, DB, Util};
use App\Services\{Automation, Queue, Sender, Template, Worker};

if (!str_ends_with((string) Config::get('db.name'), '_test')) exit("Refusing: database name must end in _test\n");
$c = Config::get('db');
(new PDO("mysql:host={$c['host']};port={$c['port']}", $c['user'], $c['pass']))->exec("DROP DATABASE IF EXISTS `{$c['name']}`; CREATE DATABASE `{$c['name']}` CHARACTER SET utf8mb4");
require BASE . '/bin/migrate.php';
array_map('unlink', [...glob(STORAGE . '/mail/*.txt'), ...glob(STORAGE . '/logs/*.log')]);
foreach ([8097, 8098] as $port) if ($busy = @fsockopen('127.0.0.1', $port, $en, $es, 1)) (fwrite(STDERR, "Refusing: port $port is in use, results would come from another process
") && exit(1));
$mockLog = sys_get_temp_dir() . '/axiontel_mock.log';
file_put_contents($mockLog, '');
$ini = php_ini_loaded_file();
$start = function (string $router, int $port) use ($ini, $mockLog) {
    $n = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    return proc_open([PHP_BINARY, ...($ini ? ['-c', $ini] : []), '-S', "127.0.0.1:$port", $router], [['file', $n, 'r'], ['file', $n, 'w'], ['file', $n, 'w']], $p, null, getenv() + ['MOCK_LOG' => $mockLog]);
};
$procs = [$start(BASE . '/public/api/index.php', 8097), $start(BASE . '/tests/mock_graph.php', 8098)];
register_shutdown_function(function () use ($procs) { foreach ($procs as $p) proc_terminate($p); });
usleep(1500000);

$pass = 0; $fail = 0;
function ok(bool $c, string $n): void { global $pass, $fail; $c ? $pass++ : $fail++; if (!$c) echo "FAIL  $n\n"; }
function same(mixed $a, mixed $b, string $n): void { ok($a === $b, $n . ($a === $b ? '' : ' got ' . json_encode($a) . ' want ' . json_encode($b))); }

final class Client
{
    public string $cookie = ''; public string $csrf = ''; public string $raw = ''; public int $status = 0; public string $headers = ''; public array $extra = [];
    public function go(string $m, string $p, mixed $b = null, array $h = [], bool $std = true): array
    {
        $ch = curl_init((str_starts_with($p, '/api') ? 'http://127.0.0.1:8097' : 'http://127.0.0.1:8097/api/v1') . $p);
        $hd = $h;
        if ($std) array_push($hd, 'X-Requested-With: axiontel', "X-CSRF-Token: $this->csrf");
        $multi = is_array($b) && array_filter($b, fn($x) => $x instanceof CURLFile);
        if (!$multi && $b !== null) $hd[] = 'Content-Type: application/json';
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hd, CURLOPT_TIMEOUT => 30] + ($this->cookie ? [CURLOPT_COOKIE => "axiontel_session=$this->cookie"] : [])
            + ($b !== null ? [CURLOPT_POSTFIELDS => $multi ? $b : (is_string($b) ? $b : json_encode($b))] : []));
        $r = (string) curl_exec($ch);
        $n = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $this->headers = substr($r, 0, $n); $this->raw = substr($r, $n); $this->status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if (preg_match('/axiontel_session=([a-f0-9]{64})/', $this->headers, $x)) $this->cookie = $x[1];
        $j = json_decode($this->raw, true); return is_array($j) ? $j : [];
    }
    public function login(string $e, string $p = 'correct-horse-1'): void { $this->go('POST', '/auth/login', ['email' => $e, 'password' => $p]); $this->refresh(); }
    public function refresh(): array { $d = $this->go('GET', '/auth/me')['data'] ?? []; $this->csrf = $d['csrf'] ?? ''; return $d; }
}
function mailToken(string $to): string { foreach (array_reverse(glob(STORAGE . '/mail/*.txt')) as $f) { $t = file_get_contents($f); if (str_starts_with($t, "To: $to\n") && preg_match('/token=([a-f0-9]{64})/', $t, $m)) { unlink($f); return $m[1]; } } return ''; }
function user(string $e): Client { $c = new Client(); $c->go('POST', '/auth/register', ['name' => 'U', 'email' => $e, 'password' => 'correct-horse-1']); $c->go('POST', '/auth/verify', ['token' => mailToken($e)]); $c->login($e); return $c; }
function hook(array $value, string $waba = '10001', string $field = 'messages', ?string $sig = null): Client
{
    $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => $waba, 'changes' => [['field' => $field, 'value' => $value]]]]]);
    $c = new Client();
    $c->go('POST', '/api/webhooks/whatsapp', $raw, ['X-Hub-Signature-256: ' . ($sig ?? 'sha256=' . hash_hmac('sha256', $raw, 'shh'))], false);
    return $c;
}
function inbound(string $from, string $text, string $id, array $x = [], string $pn = '100011', string $waba = '10001'): Client
{
    return hook(['metadata' => ['phone_number_id' => $pn], 'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Cust']]], 'messages' => [['from' => $from, 'id' => $id, 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => $text]] + $x]], $waba);
}
function status(string $id, string $st, array $x = []): void { hook(['metadata' => ['phone_number_id' => '100011'], 'statuses' => [['id' => $id, 'status' => $st, 'timestamp' => (string) time()] + $x]]); drain(); }
function drain(): void { for ($i = 0; $i < 30 && Queue::batch(); $i++); }
function reset_limits(): void { DB::exec('DELETE FROM rate_limits'); }

// ---- unit ----
same(Util::phone('+91 98765-43210', '91'), '919876543210', 'phone intl');
same(Util::phone('09876543210', '91'), '919876543210', 'phone local zero');
same(Util::phone('9876543210', '91'), '919876543210', 'phone local');
same(Util::phone('0044 20 7946 0958', '91'), '442079460958', 'phone 00 prefix');
same(Util::phone('abc'), null, 'phone junk');
same(Crypto::decrypt(Crypto::encrypt('tök')), 'tök', 'crypto round trip');
ok(Crypto::encrypt('a') !== Crypto::encrypt('a'), 'crypto uses fresh iv');
try { $e = Crypto::encrypt('abc'); $b = base64_decode($e); $b[29] = chr(ord($b[29]) ^ 1); Crypto::decrypt(base64_encode($b)); ok(false, 'tamper'); } catch (RuntimeException) { ok(true, 'tamper'); }
ok(Automation::keyword('what is the price?', 'price', false), 'keyword word');
ok(!Automation::keyword('priceless', 'price', false), 'keyword not substring');
ok(!Automation::keyword('the price', 'price', true), 'keyword exact');
$ws = ['business_hours' => '{"1":["09:00","18:00"]}', 'timezone' => 'Asia/Kolkata'];
ok(Automation::inHours($ws, strtotime('2026-11-30 04:00 UTC')), 'hours inside (09:30 IST Monday)');
ok(!Automation::inHours($ws, strtotime('2026-11-30 13:00 UTC')), 'hours after close');
ok(!Automation::inHours($ws, strtotime('2026-12-01 05:00 UTC')), 'hours closed day');
same(Automation::nextRun('09:00', 'Asia/Kolkata', strtotime('2026-11-30 04:00 UTC')), '2026-12-01 03:30:00', 'next run tomorrow');
same(Automation::nextRun('10:00', 'Asia/Kolkata', strtotime('2026-11-30 04:00 UTC')), '2026-11-30 04:30:00', 'next run today');
$t = ['name' => 'n', 'language' => 'en', 'category' => 'MARKETING', 'parameter_format' => 'POSITIONAL', 'components' => '[{"type":"BODY","text":"{{2}} {{1}}"},{"type":"BUTTONS","buttons":[{"type":"URL","text":"Go","url":"https://x/{{1}}"}]}]'];
[$p, $prev] = Template::build($t, ['body:1' => ['source' => 'name', 'value' => ''], 'body:2' => ['source' => 'static', 'value' => "B\nC"], 'button:0' => ['source' => 'static', 'value' => 'z']], ['name' => 'A']);
same($prev, 'B C A', 'template preview');
same($p['components'][0]['parameters'][0]['text'], 'A', 'positional params sorted by number');
same($p['components'][1]['sub_type'], 'url', 'url button');

// ---- auth ----
$c = new Client();
$c->go('POST', '/auth/register', ['name' => 'A', 'email' => 'a@example.com', 'password' => 'short']); same($c->status, 422, 'weak password');
$c->go('POST', '/auth/register', ['name' => 'A', 'email' => 'a@example.com', 'password' => 'correct-horse-1']); same($c->status, 200, 'register'); $first = $c->raw;
$c->go('POST', '/auth/login', ['email' => 'a@example.com', 'password' => 'correct-horse-1']); same($c->status, 403, 'unverified blocked');
$tok = mailToken('a@example.com');
$c->go('POST', '/auth/register', ['name' => 'A', 'email' => 'a@example.com', 'password' => 'correct-horse-2']); same($c->raw, $first, 'duplicate registration looks identical');
$ft = mailToken('a@example.com'); ok($ft !== '', 'unverified re-registration gets a working link'); $c->go('POST', '/auth/verify', ['token' => $ft]); same($c->status, 422, 're-registration link cannot verify the first password');
$c->go('POST', '/auth/verify', ['token' => $tok]); same($c->status, 200, 'verify');
$c->go('POST', '/auth/verify', ['token' => $tok]); same($c->status, 422, 'verify token single use');
$c->go('POST', '/auth/login', ['email' => 'a@example.com', 'password' => 'correct-horse-2']); same($c->status, 401, 'duplicate registration did not change password');
$c->login('a@example.com'); same($c->status, 200, 'login');
ok(stripos($c->headers, 'x') !== false && $c->csrf !== '', 'csrf issued');
$c2 = new Client(); $c2->go('POST', '/auth/login', ['email' => 'a@example.com', 'password' => 'correct-horse-1']);
ok(stripos($c2->headers, 'HttpOnly') !== false && stripos($c2->headers, 'SameSite=Lax') !== false, 'cookie flags');
$good = $c->csrf; $c->csrf = 'bad'; $c->go('POST', '/workspaces', ['name' => 'X']); same($c->status, 403, 'csrf enforced'); $c->csrf = $good;
$c->go('POST', '/workspaces', ['name' => 'X'], ["X-CSRF-Token: $good"], false); same($c->status, 403, 'custom header enforced');
$c->go('GET', '/auth/me', null, ['Origin: https://evil.example']); same($c->status, 403, 'foreign origin refused');
$x = new Client(); $x->go('GET', '/contacts'); same($x->status, 401, 'auth required');
$c->go('GET', '/contacts'); same($c->status, 409, 'workspace required');
$c->go('POST', '/auth/login', '{bad'); same($c->status, 400, 'bad json');
$x->go('POST', '/auth/login', ['email' => "a@example.com' OR '1'='1", 'password' => 'x']); ok(in_array($x->status, [401, 422], true), 'sql injection login');
for ($i = 0; $i < 9; $i++) $x->go('POST', '/auth/login', ['email' => 'nobody@example.com', 'password' => 'x']);
same($x->status, 429, 'login rate limit'); reset_limits();
$x->go('POST', '/auth/forgot', ['email' => 'a@example.com']); $a1 = $x->raw; $x->go('POST', '/auth/forgot', ['email' => 'zzz@example.com']); same($x->raw, $a1, 'forgot does not reveal accounts');
$rt = mailToken('a@example.com'); $x->go('POST', '/auth/reset', ['token' => $rt, 'password' => 'correct-horse-9']); same($x->status, 200, 'reset');
$c->go('GET', '/auth/sessions'); same($c->status, 401, 'reset ends sessions');
$c->login('a@example.com', 'correct-horse-9');
$c->go('PUT', '/auth/password', ['current' => 'wrong', 'password' => 'correct-horse-1']); same($c->status, 422, 'current password checked');
$c->go('PUT', '/auth/password', ['current' => 'correct-horse-9', 'password' => 'correct-horse-1']); same($c->status, 200, 'password change');
$c->go('GET', '/nope'); same($c->status, 404, '404'); $c->go('PATCH', '/contacts'); same($c->status, 405, '405');

// ---- tenancy ----
$c->go('POST', '/workspaces', ['name' => 'Alpha']); same($c->status, 200, 'create workspace'); $A = (int) DB::val("SELECT id FROM workspaces WHERE name='Alpha'");
$b = user('b@example.com'); $b->go('POST', '/workspaces', ['name' => 'Beta']); $B = (int) DB::val("SELECT id FROM workspaces WHERE name='Beta'");
$b->go('POST', '/workspaces/switch', ['workspace_id' => $A]); same($b->status, 404, 'cannot switch into other workspace');
$ca = $c->go('POST', '/contacts', ['name' => 'Asha', 'phone' => '98765 00100', 'opted_in' => true, 'consent_source' => 'form', 'workspace_id' => $B])['data']['id'];
same((int) DB::val('SELECT workspace_id FROM contacts WHERE id=?', [$ca]), $A, 'client workspace_id ignored');
foreach ([['GET', "/contacts/$ca"], ['PUT', "/contacts/$ca", ['phone' => '9876500100']], ['DELETE', "/contacts/$ca"], ['POST', "/contacts/$ca/consent", ['status' => 'opted_out', 'source' => 'x']]] as $q) { $b->go(...$q); same($b->status, 404, "isolation {$q[0]} {$q[1]}"); }
same($b->go('GET', '/contacts')['data']['total'], 0, 'isolation list');
$c->go('POST', '/contacts', ['phone' => '+919876500100']); same($c->status, 409, 'duplicate normalised phone');
$c->go('POST', '/contacts', ['phone' => '9876500199', 'opted_in' => true]); same($c->status, 422, 'opt-in needs a source');
same($c->go('GET', '/contacts?search=' . urlencode("' OR 1=1 -- "))['data']['total'], 0, 'sql injection search');
$tagId = $c->go('POST', '/tags', ['name' => 'VIP'])['data']['id'];
$b->go('POST', '/contacts', ['phone' => '9876500111', 'tag_ids' => [$tagId]]); same($b->status, 422, 'foreign tag refused');

// ---- team ----
$c->go('POST', '/invitations', ['email' => 'ag@example.com', 'role' => 'agent']); $it = mailToken('ag@example.com');
$ag = user('ag@example.com');
$b->go('POST', '/invitations/accept', ['token' => $it]); same($b->status, 403, 'invite bound to email');
$ag->go('POST', '/invitations/accept', ['token' => $it]); same($ag->status, 200, 'invite accepted');
$agId = (int) DB::val("SELECT id FROM users WHERE email='ag@example.com'"); $ownId = (int) DB::val("SELECT id FROM users WHERE email='a@example.com'");
foreach ([['GET', '/campaigns'], ['GET', '/analytics'], ['POST', '/invitations', ['email' => 'q@example.com', 'role' => 'agent']], ['DELETE', "/contacts/$ca"], ['POST', '/whatsapp', []], ['GET', '/admin/overview']] as $q) { $ag->go(...$q); same($ag->status, 403, "agent denied {$q[1]}"); }
$c->go('PUT', "/members/$agId", ['role' => 'admin']); same($c->status, 200, 'owner promotes');
$ag->go('DELETE', "/members/$ownId"); same($ag->status, 403, 'admin cannot remove owner');
$ag->go('PUT', "/members/$ownId", ['role' => 'agent']); same($ag->status, 403, 'admin cannot demote owner');
$c->go('PUT', "/members/$agId", ['role' => 'agent']);

// ---- import / export ----
$csv = tempnam(sys_get_temp_dir(), 'ax'); file_put_contents($csv, "\xEF\xBB\xBFname,phone,tags\nRavi,9876500101,VIP;New\nDup,9876500100,\nBad,12ab,\n=cmd(),9876500102,\n");
$imp = $c->go('POST', '/contacts/import', ['file' => new CURLFile($csv, 'text/csv', 'x.csv'), 'opted_in' => '0'])['data'];
same([$imp['created'], $imp['duplicates'], count($imp['errors'])], [2, 1, 1], 'import');
$c->go('GET', '/contacts/export'); ok(str_contains($c->raw, "'=cmd()"), 'csv formula neutralised');

// ---- whatsapp connect ----
$c->go('POST', '/whatsapp', ['waba_id' => '10001', 'access_token' => 'BAD']); same($c->status, 422, 'bad token');
$c->go('POST', '/whatsapp', ['waba_id' => '10001', 'access_token' => 'OTHERAPP']); same($c->status, 422, 'token of another app');
$c->go('POST', '/whatsapp', ['waba_id' => '10001', 'phone_number_id' => '99999', 'access_token' => 'TOK']); same($c->status, 422, 'number not in waba');
$c->go('POST', '/whatsapp', ['waba_id' => '10001', 'phone_number_id' => '100011', 'code' => 'GOODCODE', 'pin' => '12x']); same($c->status, 422, 'pin format');
$acc = $c->go('POST', '/whatsapp', ['waba_id' => '10001', 'phone_number_id' => '100011', 'access_token' => 'TOK-SECRET'])['data']['id'] ?? 0; same($c->status, 200, 'connect');
ok(!str_contains((string) DB::val('SELECT ciphertext FROM api_credentials'), 'TOK'), 'token encrypted at rest');
$c->go('GET', '/whatsapp'); ok(!str_contains($c->raw, 'TOK'), 'token never returned');
$b->go('POST', '/whatsapp', ['waba_id' => '10001', 'access_token' => 'TOK']); same($b->status, 409, 'waba cannot be claimed twice');
$b->go('POST', "/whatsapp/$acc/check"); same($b->status, 404, 'isolation account');
$c->go('POST', "/whatsapp/$acc/check"); same((int) DB::val('SELECT messaging_limit FROM whatsapp_numbers'), 1000, 'messaging tier read');
$num = (int) DB::val('SELECT id FROM whatsapp_numbers'); $tpl = (int) DB::val("SELECT id FROM message_templates WHERE name='promo'"); $util = (int) DB::val("SELECT id FROM message_templates WHERE name='update'"); $pend = (int) DB::val("SELECT id FROM message_templates WHERE name='pending_one'");
ok($tpl > 0, 'templates synced on connect');

// ---- webhook ----
$w = new Client();
$w->go('GET', '/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=vt&hub.challenge=12345', null, [], false); same([$w->status, $w->raw], [200, '12345'], 'challenge echoed exactly');
$w->go('GET', '/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=no&hub.challenge=1', null, [], false); same($w->status, 403, 'wrong verify token');
same(hook([], '10001', 'messages', 'sha256=00')->status, 401, 'bad signature');
same((int) DB::val('SELECT COUNT(*) FROM webhook_events'), 0, 'bad signature stores nothing');
same(inbound('919876500200', 'hello', 'wamid.in1')->status, 200, 'webhook accepted');
same((int) DB::val("SELECT COUNT(*) FROM messages WHERE direction='in'"), 0, 'webhook only queues');
drain(); same((int) DB::val("SELECT COUNT(*) FROM messages WHERE wamid='wamid.in1' AND workspace_id=?", [$A]), 1, 'message stored in right workspace');
inbound('919876500200', 'hello', 'wamid.in1'); drain(); inbound('919876500200', 'hello', 'wamid.in1', ['extra' => 1]); drain();
same((int) DB::val("SELECT COUNT(*) FROM messages WHERE wamid='wamid.in1'"), 1, 'duplicates ignored (same body and changed body)');
inbound('919876500200', 'x', 'wamid.foreign', [], '100011', '66666'); drain(); same(DB::val("SELECT 1 FROM messages WHERE wamid='wamid.foreign'"), null, 'waba/number mismatch ignored');
$conv = (int) DB::val('SELECT conversation_id FROM messages WHERE wamid=?', ['wamid.in1']);
same((int) DB::val('SELECT unread_count FROM conversations WHERE id=?', [$conv]), 1, 'unread counted once');
hook(['metadata' => ['phone_number_id' => '100011'], 'contacts' => [['user_id' => 'IN.abc', 'profile' => ['name' => 'NoPhone']]], 'messages' => [['from_user_id' => 'IN.abc', 'id' => 'wamid.bs', 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => 'hi']]]]); drain();
$bs = (int) DB::val("SELECT conversation_id FROM messages WHERE wamid='wamid.bs'"); ok($bs > 0, 'sender without phone number stored');
same(DB::val('SELECT payload FROM webhook_events WHERE status=? LIMIT 1', ['processed']), null, 'payload cleared after processing');

$bc = (int) DB::val('SELECT contact_id FROM conversations WHERE id=?', [$bs]); $c->go('PUT', "/contacts/$bc", ['name' => 'Renamed', 'phone' => '']); same($c->status, 200, 'contact without phone can be edited');
$c->go('PUT', "/contacts/$ca", ['name' => 'Asha', 'phone' => '']); same($c->status, 422, 'contact with phone cannot lose it');

// ---- inbox ----
$send = fn(Client $u, int $v, array $m, string $k) => $u->go('POST', "/conversations/$v/messages", $m + ['client_key' => $k]);
$r1 = $send($ag, $conv, ['type' => 'text', 'body' => 'Hi there'], 'key-00000001'); same($r1['data']['status'] ?? null, 'sent', 'reply sent immediately');
$mid = $r1['data']['id']; same($send($ag, $conv, ['type' => 'text', 'body' => 'Hi there'], 'key-00000001')['data']['id'], $mid, 'double click is one message');
same(substr_count(file_get_contents($mockLog), 'Hi there'), 1, 'sent to Meta exactly once');
$send($ag, $bs, ['type' => 'text', 'body' => 'to-bsuid'], 'key-00000002'); ok(str_contains(file_get_contents($mockLog), '"recipient":"IN.abc"'), 'BSUID recipient');
$b->go('GET', "/conversations/$conv"); same($b->status, 404, 'isolation conversation');
$send($b, $conv, ['type' => 'text', 'body' => 'x'], 'key-00000003'); same($b->status, 404, 'isolation send');
$wamid = DB::val('SELECT wamid FROM messages WHERE id=?', [$mid]);
status($wamid, 'read'); status($wamid, 'delivered'); same(DB::val('SELECT status FROM messages WHERE id=?', [$mid]), 'read', 'status never moves backwards');
ok(DB::val('SELECT delivered_at FROM messages WHERE id=?', [$mid]) !== null, 'read implies delivered');
$send($ag, $conv, ['type' => 'template', 'template_id' => $pend], 'key-00000004'); same($ag->status, 422, 'unapproved template refused');
$send($ag, $conv, ['type' => 'template', 'template_id' => $tpl, 'variables' => ['body:1' => ['value' => 'a'], 'body:2' => ['value' => 'b']]], 'key-00000005'); same($ag->status, 422, 'marketing without opt-in refused');
$ur = $send($ag, $conv, ['type' => 'template', 'template_id' => $util, 'variables' => ['body:first' => ['value' => 'Zed']]], 'key-00000006'); same($ur['data']['status'] ?? null, 'sent', 'utility inside window');
ok(str_contains(file_get_contents($mockLog), '"parameter_name":"first"'), 'named parameters');
DB::exec('UPDATE conversations SET last_inbound_at=? WHERE id=?', [Util::at(time() - 86401), $conv]);
$send($ag, $conv, ['type' => 'text', 'body' => 'late'], 'key-00000007'); same($ag->status, 422, '24h window enforced');
DB::exec('UPDATE conversations SET last_inbound_at=? WHERE id=?', [Util::now(), $conv]);
$png = tempnam(sys_get_temp_dir(), 'ax'); file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
same($ag->go('POST', "/conversations/$conv/media", ['file' => new CURLFile($png, 'image/png', 'a.png'), 'client_key' => 'key-00000008'])['data']['status'] ?? null, 'sent', 'media sent');
file_put_contents($csv, '<?php echo 1;'); $ag->go('POST', "/conversations/$conv/media", ['file' => new CURLFile($csv, 'image/png', 'a.png'), 'client_key' => 'key-00000009']); same($ag->status, 422, 'disguised file refused');
$mm = (int) DB::val("SELECT id FROM messages WHERE type='image'"); $ag->go('GET', "/messages/$mm/media");
ok($ag->status === 200 && str_contains($ag->headers, 'application/octet-stream') && str_contains($ag->headers, 'attachment'), 'active content forced to download');
$b->go('GET', "/messages/$mm/media"); same($b->status, 404, 'isolation media');
DB::exec("UPDATE messages SET payload='{\"media_id\":\"778\"}' WHERE id=?", [$mm]); $ag->go('GET', "/messages/$mm/media"); same($ag->status, 502, 'media host allowlist');
$ag->go('PUT', "/conversations/$conv", ['assigned_user_id' => (int) DB::val("SELECT id FROM users WHERE email='b@example.com'")]); same($ag->status, 422, 'cannot assign outsider');
$ag->go('PUT', "/conversations/$conv", ['assigned_user_id' => $agId, 'status' => 'pending']); same($ag->status, 200, 'assign');
$ag->go('POST', "/conversations/$conv/notes", ['body' => 'note']); same($ag->status, 200, 'note');
same($ag->go('GET', '/conversations?assigned=me&unread=0')['data']['total'], 1, 'filter mine');

// ---- failures ----
$f = [];
foreach (['0001' => 'failed', '0003' => 'failed', '0002' => 'queued'] as $sfx => $want) { inbound("91987650$sfx", 'yo', "wamid.f$sfx"); drain(); $v = (int) DB::val('SELECT conversation_id FROM messages WHERE wamid=?', ["wamid.f$sfx"]); $f[$sfx] = $send($ag, $v, ['type' => 'text', 'body' => "f$sfx"], "key-fail$sfx")["data"] ?? []; same($f[$sfx]['status'] ?? null, $want, "outcome $sfx " . ($ag->status === 200 ? "" : $ag->raw)); }
$job = DB::one('SELECT * FROM message_queue WHERE idempotency_key=?', ["send:{$f['0002']['id']}"]);
ok($job['status'] === 'pending' && (int) $job['retry_count'] === 1 && $job['next_attempt_at'] > Util::now(), 'temporary error backs off');
DB::exec('UPDATE message_queue SET retry_count=5,next_attempt_at=? WHERE id=?', [Util::now(), $job['id']]); drain(); same(DB::val('SELECT status FROM messages WHERE id=?', [$f['0002']['id']]), 'failed', 'retries are capped');
same(substr_count(file_get_contents($mockLog), '"body":"f0001"'), 1, 'permanent error not retried');
same(substr_count(file_get_contents($mockLog), '"body":"f0003"'), 1, 'unknown outcome not retried');
status('wamid.late', 'delivered', ['biz_opaque_callback_data' => "m:{$f['0003']['id']}"]); same(DB::val('SELECT status FROM messages WHERE id=?', [$f['0003']['id']]), 'delivered', 'late webhook resolves unknown outcome');
status('wamid.late2', 'delivered', ['biz_opaque_callback_data' => "m:{$f['0001']['id']}"]); same(DB::val('SELECT status FROM messages WHERE id=?', [$f['0001']['id']]), 'failed', 'definite failure stays failed');
[$ab] = Sender::queue($A, (int) DB::val('SELECT contact_id FROM conversations WHERE id=?', [$conv]), $num, ['type' => 'text', 'body' => 'abandoned', 'sent_by' => $agId], 'abandon-1');
DB::exec("UPDATE message_queue SET status='processing',locked_by='x',locked_at=? WHERE idempotency_key=?", [Util::at(time() - 700), "send:$ab"]); Queue::recover(); drain();
ok(DB::val('SELECT status FROM messages WHERE id=?', [$ab]) === 'failed' && !str_contains(file_get_contents($mockLog), 'abandoned'), 'killed worker never double sends');
$claim = new ReflectionMethod(Queue::class, 'claim');
for ($i = 0; $i < 5; $i++) Queue::push('noop', [], "noop$i", null);
$one = $claim->invoke(null, 3); $two = $claim->invoke(null, 5);
same([count($one), count($two), array_intersect(array_column($one, 'id'), array_column($two, 'id'))], [3, 2, []], 'claims never overlap');
same(Queue::push('noop', [], 'noop0', null), null, 'queue key is idempotent');
DB::exec("DELETE FROM message_queue WHERE job_type='noop'");
reset_limits();

// ---- consent ----
inbound('919876500100', 'STOP', 'wamid.stop'); drain();
same(DB::val('SELECT opt_in_status FROM contacts WHERE id=?', [$ca]), 'opted_out', 'STOP opts out');
$ag->go('POST', "/contacts/$ca/consent", ['status' => 'opted_in', 'source' => 'x']); same($ag->status, 403, 'agent cannot undo an opt-out');

// ---- automation ----
$mk = fn(array $x) => $c->go('POST', '/automations', $x + ['is_active' => true, 'conditions' => []]);
$mk(['name' => 'bad', 'trigger_type' => 'keyword', 'trigger_config' => ['keywords' => 'x'], 'actions' => []]); same($c->status, 422, 'rule needs an action');
$rule = $mk(['name' => 'Price', 'trigger_type' => 'keyword', 'trigger_config' => ['keywords' => 'price, cost'], 'actions' => [['type' => 'send_text', 'config' => ['text' => 'Our price list']], ['type' => 'add_tag', 'config' => ['tag_id' => $tagId]], ['type' => 'update_status', 'config' => ['status' => 'pending']], ['type' => 'notify', 'config' => ['text' => '{{name}} asked']]]])['data']['id'];
$mk(['name' => 'New', 'trigger_type' => 'new_contact', 'trigger_config' => [], 'actions' => [['type' => 'send_text', 'config' => ['text' => 'Welcome!']]]]);
$mk(['name' => 'Tagged', 'trigger_type' => 'tag_added', 'trigger_config' => ['tag_id' => $tagId], 'actions' => [['type' => 'send_text', 'config' => ['text' => 'VIP hello']]]]);
$mk(['name' => 'Cond', 'trigger_type' => 'incoming_message', 'trigger_config' => [], 'conditions' => [['type' => 'exact', 'value' => 'PING'], ['type' => 'conversation_status', 'value' => 'open']], 'actions' => [['type' => 'assign', 'config' => ['user_id' => $agId]]]]);
$sent = fn(string $t) => substr_count(file_get_contents($mockLog), $t);
inbound('919876500300', 'What is the PRICE?', 'wamid.a1'); drain();
same([$sent('Our price list'), $sent('Welcome!')], [1, 1], 'keyword and new-contact rules fire');
same($sent('VIP hello'), 0, 'tag added by a rule cannot loop');
same(DB::val("SELECT status FROM automation_executions WHERE rule_id=? ORDER BY id DESC LIMIT 1", [$rule]), 'success', 'execution recorded');
same((int) DB::val("SELECT COUNT(*) FROM notifications WHERE type='automation' AND body='Cust asked'"), 1, 'notify action');
inbound('919876500300', 'What is the PRICE?', 'wamid.a1', ['replay' => 2]); drain(); same($sent('Our price list'), 1, 'replay does not reply twice');
inbound('919876500300', 'priceless', 'wamid.a2'); drain(); same($sent('Our price list'), 1, 'no partial-word match');
inbound('919876500301', 'ping', 'wamid.a3'); drain(); same((int) DB::val("SELECT v.assigned_user_id FROM conversations v JOIN messages m ON m.conversation_id=v.id WHERE m.wamid='wamid.a3'"), $agId, 'conditions and assign');
inbound('919876500100', 'price', 'wamid.a4'); drain(); same($sent('Our price list'), 1, 'no automated reply to opted-out contact');
$c300 = (int) DB::val("SELECT id FROM contacts WHERE phone='919876500301'"); $c->go('PUT', "/contacts/$c300", ['name' => 'P', 'phone' => '+919876500301', 'tag_ids' => [$tagId]]); drain(); same($sent('VIP hello'), 1, 'tag_added fires for manual tagging');
$c->go('POST', "/automations/$rule/toggle", ['is_active' => false]); inbound('919876500300', 'price', 'wamid.a5'); drain(); same($sent('Our price list'), 1, 'inactive rule');
$sch = $mk(['name' => 'Daily', 'trigger_type' => 'scheduled', 'trigger_config' => ['time' => '09:00', 'tag_id' => $tagId], 'actions' => [['type' => 'send_text', 'config' => ['text' => 'Daily hi']]]])['data']['id'];
DB::exec('UPDATE automation_rules SET next_run_at=? WHERE id=?', [Util::at(time() - 60), $sch]); Automation::scheduled(); Automation::scheduled(); drain();
same($sent('Daily hi'), 2, 'scheduled rule runs once per tagged contact with an open window');
$b->go('POST', "/automations/$rule/toggle", ['is_active' => true]); same($b->status, 404, 'isolation automation');
reset_limits();

// ---- campaigns ----
$vars = ['body:1' => ['source' => 'name', 'value' => 'friend'], 'body:2' => ['source' => 'static', 'value' => 'CODE5']];
$camp = fn(array $x = []) => $x + ['name' => 'Sale', 'number_id' => $num, 'template_id' => $tpl, 'audience' => ['tag_ids' => [], 'contact_ids' => []], 'variables' => $vars];
foreach (range(10, 14) as $i) $c->go('POST', '/contacts', ['name' => "C$i", 'phone' => "98765004$i", 'opted_in' => true, 'consent_source' => 'form']);
drain();
same($c->go('POST', '/campaigns/preview', $camp())['data']['count'] ?? null, 5, 'audience is opted-in contacts only');
$c->go('POST', '/campaigns', $camp(['template_id' => $pend])); same($c->status, 422, 'campaign needs approved template');
$c->go('POST', '/campaigns', $camp(['variables' => []])); same($c->status, 422, 'campaign needs variables');
$b->go('POST', '/campaigns', $camp()); same($b->status, 404, 'isolation campaign');
$id = $c->go('POST', '/campaigns', $camp())['data']['id'];
$act = fn(int $i, string $a, array $x = []) => $c->go('POST', "/campaigns/$i/action", ['action' => $a] + $x);
$act($id, 'start'); same($c->status, 200, 'start'); $act($id, 'start'); same($c->status, 409, 'cannot start twice');
same($sent('CODE5'), 0, 'starting sends nothing inside the request');
Worker::schedule(); Worker::schedule(); $act($id, 'pause'); drain(); same($sent('CODE5'), 0, 'pause holds queued messages');
DB::exec("UPDATE contacts SET opt_in_status='opted_out' WHERE phone='919876500414'");
$act($id, 'resume'); DB::exec("UPDATE message_queue SET next_attempt_at=? WHERE status='pending'", [Util::now()]); drain(); Worker::schedule();
same($sent('CODE5'), 4, 'one message each; opt-out after queueing respected');
$st = $c->go('GET', "/campaigns/$id")['data']; same([$st['status'], $st['stats']['sent'], $st['stats']['failed']], ['completed', 4, 1], 'completed with correct stats');
$c->go('GET', "/campaigns/$id/export"); ok(str_contains($c->raw, 'opted out'), 'campaign report');
$id2 = $c->go('POST', '/campaigns', $camp(['name' => 'Two']))['data']['id'];
$act($id2, 'schedule', ['scheduled_at' => '2001-01-01T00:00:00Z']); same($c->status, 422, 'past schedule');
$act($id2, 'schedule', ['scheduled_at' => gmdate('c', time() + 3600)]); same($c->status, 200, 'schedule');
$n0 = $sent('CODE5'); Worker::schedule(); drain(); same($sent('CODE5'), $n0, 'not before its time');
DB::exec('UPDATE campaigns SET scheduled_at=? WHERE id=?', [Util::now(), $id2]); Worker::schedule(); $act($id2, 'cancel'); drain(); same($sent('CODE5'), $n0, 'cancel stops queued messages');
$id3 = $c->go('POST', '/campaigns', $camp(['name' => 'Three']))['data']['id']; $act($id3, 'start');
DB::exec("UPDATE whatsapp_numbers SET quality_rating='RED'"); Worker::schedule(); same(DB::val('SELECT status FROM campaigns WHERE id=?', [$id3]), 'paused', 'low quality pauses'); DB::exec("UPDATE whatsapp_numbers SET quality_rating='GREEN',messaging_limit=4");
$act($id3, 'resume'); Worker::schedule(); drain(); same($sent('CODE5'), $n0 + 4, 'repeat recipients are inside the 24h tier');
DB::exec("UPDATE contacts SET opt_in_status='opted_in' WHERE phone='919876500101'");
$id4 = $c->go('POST', '/campaigns', $camp(['name' => 'Four', 'audience' => ['contact_ids' => [(int) DB::val("SELECT id FROM contacts WHERE phone='919876500101'")], 'tag_ids' => []]]))['data']['id']; $act($id4, 'start'); Worker::schedule(); drain();
same([$sent('CODE5') - $n0, DB::val("SELECT last_error FROM message_queue WHERE status='pending' AND job_type='send' LIMIT 1")], [4, 'WhatsApp 24-hour messaging limit reached'], 'tier limit defers new recipients');
$act($id4, 'cancel');
DB::exec('UPDATE whatsapp_numbers SET messaging_limit=1000'); DB::exec('UPDATE subscriptions SET message_limit=1 WHERE workspace_id=?', [$A]);
$id5 = $c->go('POST', '/campaigns', $camp(['name' => 'Five']))['data']['id']; $act($id5, 'start'); Worker::schedule(); same(DB::val('SELECT pause_reason FROM campaigns WHERE id=?', [$id5]), 'Monthly message limit reached', 'plan limit pauses'); DB::exec('UPDATE subscriptions SET message_limit=1000 WHERE workspace_id=?', [$A]);

// ---- templates, analytics, admin ----
$c->go('POST', '/templates', ['whatsapp_account_id' => $acc, 'name' => 'Bad Name', 'language' => 'en_US', 'category' => 'UTILITY', 'body' => 'x']); same($c->status, 422, 'template name rule');
$c->go('POST', '/templates', ['whatsapp_account_id' => $acc, 'name' => 'ok', 'language' => 'en_US', 'category' => 'UTILITY', 'body' => 'Hi {{1}} {{3}}', 'examples' => ['a', 'b']]); same($c->status, 422, 'template variable order');
$c->go('POST', '/templates', ['whatsapp_account_id' => $acc, 'name' => 'ok', 'language' => 'en_US', 'category' => 'UTILITY', 'body' => 'Hi {{1}} bye', 'examples' => ['a']]); same($c->status, 200, 'template created');
hook(['message_template_id' => 5001, 'event' => 'PAUSED', 'reason' => 'NONE'], '10001', 'message_template_status_update'); drain(); same(DB::val('SELECT status FROM message_templates WHERE id=?', [$tpl]), 'PAUSED', 'template status webhook');
$d = $c->go('GET', '/dashboard')['data'];
same($d['totals']['sent'], (int) DB::val("SELECT COUNT(*) FROM messages WHERE workspace_id=? AND direction='out' AND sent_at IS NOT NULL", [$A]), 'dashboard matches rows');
same(array_sum(array_column($d['daily'], 'sent')), $d['totals']['sent'], 'daily adds up to totals'); same(count($d['daily']), 7, 'default week');
same($b->go('GET', '/dashboard')['data']['totals']['total'], 0, 'isolation analytics');
$c->go('GET', '/analytics?from=2026-02-31'); same($c->status, 422, 'bad date');
$c->go('GET', '/analytics'); same($c->status, 200, 'report'); $c->go('GET', '/analytics/export'); ok(str_starts_with($c->raw, 'date,sent'), 'analytics csv');
$c->go('PUT', '/workspace', ['name' => 'Alpha', 'timezone' => 'Asia/Kolkata', 'default_country_code' => '91', 'business_hours' => ['1' => ['18:00', '09:00']]]); same($c->status, 422, 'hours order');
$c->go('PUT', '/workspace', ['name' => 'Alpha', 'timezone' => 'Asia/Kolkata', 'default_country_code' => '91', 'business_hours' => ['1' => ['09:00', '18:00']]]); same($c->status, 200, 'workspace saved');
foreach (['/workspace', '/members', '/subscription', '/activity', '/notifications', '/templates', '/automations', '/automations/executions', '/campaigns', '/whatsapp/config', '/tags', "/contacts/$ca", '/auth/sessions'] as $p) { $c->go('GET', $p); same($c->status, 200, "GET $p"); }
$c->go('GET', '/whatsapp/config'); ok(!str_contains($c->raw, 'shh') && !str_contains($c->raw, '"vt"'), 'secrets never returned');
DB::exec('UPDATE users SET is_super_admin=1 WHERE id=?', [$ownId]);
foreach (['/admin/overview', '/admin/workspaces'] as $p) { $c->go('GET', $p); same($c->status, 200, "GET $p"); }
$c->go('PUT', "/admin/workspaces/$B", ['status' => 'suspended', 'plan' => 'x', 'sub_status' => 'active', 'message_limit' => 1, 'contact_limit' => 1, 'member_limit' => 1]); same($c->status, 200, 'suspend');
$b->go('GET', '/contacts'); same($b->status, 409, 'suspended workspace locked out');
$c->go('DELETE', "/whatsapp/$acc"); same((int) DB::val('SELECT COUNT(*) FROM api_credentials'), 0, 'disconnect destroys token');
inbound('919876500200', 'after', 'wamid.after'); drain(); same(DB::val("SELECT 1 FROM messages WHERE wamid='wamid.after'"), null, 'disconnected account ignores webhooks');
$c->go('DELETE', "/members/$agId"); $ag->go('GET', '/contacts'); same($ag->status, 409, 'removed member loses access at once');
Worker::maintenance(); ok(true, 'maintenance runs');
$c->go('POST', '/auth/logout'); $c->go('GET', '/contacts'); same($c->status, 401, 'logout');

// ---- mail queue ----
$set = new ReflectionProperty(Config::class, 'data'); $old = $set->getValue();
$set->setValue(null, ['mail' => ['driver' => 'smtp', 'from' => 'a@example.com', 'smtp' => ['host' => '127.0.0.1', 'port' => 9, 'user' => 'u', 'pass' => 'sekret']]] + $old);
App\Services\Mailer::send('rcpt@example.com', 'S', 'link token=abc'); $j = DB::one("SELECT * FROM message_queue WHERE job_type='mail'");
ok(!str_contains($j['payload'], 'rcpt') && !str_contains($j['payload'], 'abc'), 'queued mail is encrypted');
Queue::runNow((int) $j['id']); $j = DB::one('SELECT * FROM message_queue WHERE id=?', [$j['id']]); same([$j['status'], (int) $j['retry_count'], $j['last_error']], ['pending', 1, 'Mail server error 7: it could not be reached'], 'undelivered mail is retried');
DB::exec('UPDATE message_queue SET retry_count=5,next_attempt_at=? WHERE id=?', [Util::now(), $j['id']]); Queue::runNow((int) $j['id']); $j = DB::one('SELECT * FROM message_queue WHERE id=?', [$j['id']]);
same([$j['status'], $j['payload'], str_contains((string) $j['last_error'], 'sekret')], ['failed', '{}', false], 'failed mail is erased and leaks no password');
try { App\Services\Mailer::deliver("x@example.com>\r\nRCPT TO:<y@example.com", 'S', 'T'); ok(false, 'mail injection'); } catch (RuntimeException $e) { same($e->getMessage(), 'Invalid mail address', 'mail injection'); }
$set->setValue(null, $old);

// ---- server Meta settings and live test ----
$ef = sys_get_temp_dir() . '/axiontel_test.env'; file_put_contents($ef, "\xEF\xBB\xBF# note\nMETA_APP_ID = 42 \nMETA_APP_SECRET=\"a=b#c\"\nWHATSAPP_ACCESS_TOKEN=\n");
same(Config::envFile($ef), ['META_APP_ID' => '42', 'META_APP_SECRET' => 'a=b#c', 'WHATSAPP_ACCESS_TOKEN' => ''], 'env file parsing');
$load = new ReflectionMethod(Config::class, 'load'); putenv("AXIONTEL_ENV_FILE=$ef"); putenv('META_APP_SECRET=fromenv'); $lm = $load->invoke(null)['meta'];
same([$lm['app_id'], $lm['app_secret'], $lm['verify_token'], $lm['access_token']], ['42', 'fromenv', 'vt', ''], 'environment beats file beats config.php'); putenv('AXIONTEL_ENV_FILE'); putenv('META_APP_SECRET'); unlink($ef);
$set = new ReflectionProperty(Config::class, 'data'); $old = $set->getValue(); $with = fn(array $x) => $set->setValue(null, ['meta' => $x + $old['meta']] + $old);
$run = fn(string $t, string $w, string $n) => array_column(App\Services\ConnectionTest::run($t, $w, $n), 'status', 'name');
$all = fn(string ...$s) => array_combine(['Meta app', 'Access token', 'WhatsApp Business account', 'Phone number', 'Webhook subscription'], $s);
same(array_slice($run('TOK', '40004', '400041'), 0, 5), $all('ok', 'ok', 'ok', 'ok', 'ok'), 'live test passes');
same(array_slice($run('BAD', '40004', '400041'), 0, 5), $all('ok', 'fail', 'skip', 'skip', 'skip'), 'live test: bad token');
same(array_slice($run('OTHERAPP', '40004', '400041'), 0, 5), $all('ok', 'fail', 'skip', 'skip', 'skip'), 'live test: token of another app');
same(array_slice($run('TOK', '40004', '999999'), 0, 5), $all('ok', 'ok', 'ok', 'fail', 'ok'), 'live test: foreign phone number');
same(array_slice($run('TOK', '../me', '400041'), 0, 5), $all('ok', 'ok', 'fail', 'skip', 'skip'), 'live test: path injection refused');
$with(['app_secret' => 'wrong']); same(array_slice($run('TOK', '40004', '400041'), 0, 5), $all('fail', 'skip', 'skip', 'skip', 'skip'), 'live test: wrong app secret');
$with(['app_secret' => '']); same($run('TOK', '40004', '400041')['Meta app'], 'fail', 'live test: missing app secret');
$with(['verify_token' => '']); same($run('TOK', '40004', '400041')['Webhook delivery'], 'fail', 'live test: missing verify token'); $set->setValue(null, $old);
$red = new ReflectionMethod(App\Services\ConnectionTest::class, 'redact'); ok(!str_contains($red->invoke(null, 'Malformed access token EAAB' . str_repeat('x9', 40)), 'x9x9'), 'live test hides tokens quoted by Meta');
$adm = user('adm@example.com'); $adm->go('POST', '/workspaces', ['name' => 'AdmWs']); foreach (['test', 'connect'] as $p) { $adm->go('POST', "/whatsapp/server/$p", []); same($adm->status, 403, "server $p is super admin only"); }
$cf = $adm->go('GET', '/whatsapp/config')['data']; same([$cf['ready'], $cf['server_account'], $cf['missing']], [true, false, ['WHATSAPP_ACCESS_TOKEN', 'WHATSAPP_PHONE_NUMBER_ID', 'WHATSAPP_BUSINESS_ACCOUNT_ID']], 'config names missing settings only');
DB::exec("UPDATE users SET is_super_admin=1 WHERE email='adm@example.com'"); $ts = $adm->go('POST', '/whatsapp/server/test', [])['data']; same([$ts[0]['status'], $ts[1]['status']], ['ok', 'fail'], 'server test reports a missing token'); ok(!str_contains($adm->raw, 'shh'), 'server test returns no secret');
$adm->go('POST', '/whatsapp/server/connect', []); same($adm->status, 422, 'server connect needs all settings');
$ac = $adm->go('POST', '/whatsapp', ['waba_id' => '40004', 'phone_number_id' => '400041', 'access_token' => 'TOK'])['data']['id']; $ts = $adm->go('POST', "/whatsapp/$ac/test", [])['data']; same(array_unique(array_column(array_slice($ts, 0, 5), 'status')), ['ok'], 'account test');

// ---- audit regressions ----
$o = user('own@example.com'); $o->go('POST', '/workspaces', ['name' => 'P']); $P = (int) DB::val("SELECT id FROM workspaces WHERE name='P'");
$acc = $o->go('POST', '/whatsapp', ['waba_id' => '30003', 'access_token' => 'TOK'])['data']['id'];
$wa = fn() => $o->go('GET', '/whatsapp')['data']['accounts'][0];
same([$wa()['token_status'], $wa()['last_success_at'] !== null], ['valid', true], 'connect records token validity and success time');
inbound('919800000100', 'hi', 'wamid.p1', [], '300031', '30003'); drain(); $v = (int) DB::val("SELECT conversation_id FROM messages WHERE wamid='wamid.p1'");
$m = $o->go('POST', "/conversations/$v/messages", ['type' => 'text', 'body' => 'x', 'client_key' => 'probe-0001'])['data']['id'];
hook(['metadata' => ['phone_number_id' => '300031'], 'statuses' => [['id' => DB::val('SELECT wamid FROM messages WHERE id=?', [$m]), 'status' => 'failed', 'timestamp' => '1', 'errors' => [['code' => 131026]]]]], '30003'); drain();
$t = $o->go('GET', '/dashboard')['data']; same([$t['totals']['sent'], $t['totals']['failed'], array_sum(array_column($t['daily'], 'sent'))], [0, 1, 0], 'accepted then failed counts once');
$tok = fn(string $x) => DB::exec('UPDATE api_credentials SET ciphertext=? WHERE whatsapp_account_id=?', [$x, $acc]);
DB::exec("UPDATE whatsapp_accounts SET last_success_at='2026-01-01 00:00:00' WHERE id=?", [$acc]);
$tok(Crypto::encrypt('BAD')); $o->go('POST', "/whatsapp/$acc/check"); $x = $wa(); same([$x['status'], $x['token_status'], $x['last_success_at']], ['error', 'invalid', '2026-01-01 00:00:00'], 'rejected token; success time unchanged');
$tok('AAAA'); $o->go('POST', "/whatsapp/$acc/check"); same([$o->status, $wa()['token_status']], [200, 'invalid'], 'unreadable token is reported, not a crash');
same($o->go('POST', "/conversations/$v/messages", ['type' => 'text', 'body' => 'u', 'client_key' => 'probe-unrd'])['data']['status'], 'failed', 'unreadable token fails the send cleanly');
$tok(Crypto::encrypt('TOK')); $o->go('POST', "/whatsapp/$acc/check"); same([$wa()['status'], $wa()['token_status']], ['connected', 'valid'], 'recovers');
DB::exec("UPDATE api_credentials SET expires_at='2026-01-01 00:00:00' WHERE whatsapp_account_id=?", [$acc]); same($wa()['token_status'], 'expired', 'expired token shown');
hook(['metadata' => ['phone_number_id' => '300031'], 'contacts' => 'oops', 'messages' => ['junk', ['from' => '919800000101', 'id' => 'wamid.bad', 'type' => ['x']], ['from' => '919800000101', 'id' => 'wamid.good', 'timestamp' => '1', 'type' => 'text', 'text' => ['body' => 'ok']]]], '30003'); drain();
ok((bool) DB::val("SELECT 1 FROM messages WHERE wamid='wamid.good'"), 'malformed item does not block its neighbours');
DB::exec("UPDATE message_queue SET retry_count=5,next_attempt_at=? WHERE status='pending' AND job_type='webhook'", [Util::now()]); drain();
$ev = DB::one('SELECT * FROM webhook_events ORDER BY id DESC LIMIT 1'); ok($ev['status'] === 'failed' && $ev['payload'] !== null, 'failed event is kept');
require BASE . '/bin/retry_webhooks.php'; same(DB::val('SELECT q.status FROM message_queue q WHERE q.idempotency_key=?', ["wh:{$ev['event_hash']}"]), 'pending', 'failed event can be replayed'); drain();
same((int) DB::val("SELECT COUNT(*) FROM messages WHERE wamid='wamid.good'"), 1, 'replay adds no duplicate');
hook(['event' => 'DISABLED_UPDATE'], '30003', 'account_update'); drain(); same(DB::val('SELECT last_checked_at FROM whatsapp_accounts WHERE id=?', [$acc]), null, 'account_update triggers a recheck');
reset_limits(); $n0 = count(glob(STORAGE . '/mail/*.txt')); for ($i = 0; $i < 10; $i++) (new Client())->go('POST', '/auth/register', ['name' => 'x', 'email' => 'own@example.com', 'password' => 'correct-horse-1']);
same(count(glob(STORAGE . '/mail/*.txt')) - $n0, 3, 'registration cannot flood a mailbox'); reset_limits();
$time = function (string $e) { $c = new Client(); $s = microtime(true); $c->go('POST', '/auth/login', ['email' => $e, 'password' => 'nope']); return microtime(true) - $s; };
$known = min($time('own@example.com'), $time('own@example.com')); $none = min($time('ghost@example.com'), $time('ghost@example.com')); ok($none > $known * 0.5, 'sign-in time does not reveal accounts'); reset_limits();
// every route signed out, and every record route as an outsider
$out = user('out@example.com'); $out->go('POST', '/workspaces', ['name' => 'O']); $anon = new Client();
$o->go('POST', '/tags', ['name' => 't']); $o->go('POST', '/automations', ['name' => 'r', 'trigger_type' => 'incoming_message', 'trigger_config' => [], 'conditions' => [], 'actions' => [['type' => 'send_text', 'config' => ['text' => 'q']]]]);
$id = fn(string $tb) => (int) DB::val("SELECT MAX(id) FROM $tb WHERE workspace_id=?", [$P]); $o->go('POST', '/invitations', ['email' => 'z@example.com', 'role' => 'agent']);
DB::insert('campaigns', ['workspace_id' => $P, 'name' => 'c', 'number_id' => $id('whatsapp_numbers'), 'template_id' => $id('message_templates'), 'audience' => '{}', 'variables' => '{}']);
$ids = ['contacts' => $id('contacts'), 'tags' => $id('contact_tags'), 'conversations' => $v, 'messages' => $m, 'campaigns' => $id('campaigns'), 'automations' => $id('automation_rules'), 'whatsapp' => $acc, 'members' => (int) DB::val("SELECT id FROM users WHERE email='own@example.com'"), 'invitations' => $id('workspace_invitations')];
$sum = fn() => DB::all('CHECKSUM TABLE contacts, contact_tags, conversations, messages, campaigns, automation_rules, whatsapp_accounts, workspace_members, workspace_invitations, conversation_notes'); $before = $sum(); $n = 0;
foreach (require BASE . '/routes/api.php' as [$meth, $path, , $need]) {
    $seg = explode('/', $path)[1]; $body = $meth === 'GET' ? null : ['status' => 'closed', 'action' => 'cancel', 'body' => 'z', 'client_key' => 'probe-zzzz', 'type' => 'text', 'source' => 's', 'is_active' => true];
    $anon->go($meth, str_replace('{id}', '1', $path), $body); if ($need !== 'public') same($anon->status, 401, "signed out $meth $path");
    if (!str_contains($path, '{id}') || !isset($ids[$seg])) continue;
    ok($ids[$seg] > 0, "fixture $seg"); $n++; $out->go($meth, str_replace('{id}', (string) $ids[$seg], $path), $body); same($out->status, 404, "outsider $meth $path");
}
ok($n >= 24, 'outsider sweep covers the record routes'); same($sum(), $before, 'outsider changed no rows'); reset_limits();
// parallel workers and parallel limit checks
DB::exec('CREATE TABLE hits (id INT)'); DB::exec("UPDATE message_queue SET status='done'"); for ($i = 0; $i < 400; $i++) Queue::push('noop', [], "par$i", null);
DB::exec('UPDATE subscriptions SET contact_limit=? WHERE workspace_id=?', [(int) DB::val('SELECT COUNT(*) FROM contacts WHERE workspace_id=?', [$P]) + 5, $P]);
$boot = 'require "' . str_replace('\\', '/', BASE) . '/app/bootstrap.php"; use App\Core\DB; use App\Services\{Queue,Usage};';
$many = function (int $k, string $code) use ($boot, $ini) { $nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null'; $ws = []; for ($i = 0; $i < $k; $i++) $ws[] = proc_open([PHP_BINARY, ...($ini ? ['-c', $ini] : []), '-r', $boot . str_replace('%I', (string) $i, $code)], [['file', $nul, 'r'], ['file', $nul, 'w'], ['file', $nul, 'w']], $pp); foreach ($ws as $w) while (proc_get_status($w)['running']) usleep(30000); };
$many(6, '$c=new ReflectionMethod(Queue::class,"claim"); while($j=$c->invoke(null,7)) foreach($j as $x) DB::exec("INSERT INTO hits VALUES (?)",[$x["id"]]);');
same([(int) DB::val('SELECT COUNT(*) FROM hits'), (int) DB::val('SELECT COUNT(DISTINCT id) FROM hits')], [400, 400], 'six parallel workers share 400 jobs without overlap');
$many(6, "for(\$i=0;\$i<5;\$i++) try { DB::tx(function() use(\$i) { Usage::need($P,'contact'); usleep(20000); DB::insert('contacts',['workspace_id'=>$P,'phone'=>'9177%I'.\$i.'00000']); }); } catch (App\\Core\\ApiException) {}");
same(App\Services\Usage::room($P, 'contact'), 0, 'plan limit holds under parallel requests');
proc_terminate($procs[1]); usleep(700000); DB::exec('UPDATE api_credentials SET expires_at=NULL'); $o->go('POST', "/whatsapp/$acc/check");
same([$wa()['status'], $wa()['token_status']], ['connected', 'valid'], 'a network outage does not mark the account broken');
DB::exec("UPDATE subscriptions SET contact_limit=1000");

$logs = implode('', array_map('file_get_contents', glob(STORAGE . '/logs/*.log')));
ok(!str_contains($logs, 'TOK-SECRET') && !str_contains($logs, 'Our price list'), 'logs hold no tokens or message text');

echo "\n$pass passed, $fail failed (" . DB::val('SELECT VERSION()') . ")\n";
exit($fail ? 1 : 0);
