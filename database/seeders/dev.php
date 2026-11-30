<?php
declare(strict_types=1);
// Fictional development data. Refuses to run unless env is 'local'.
if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__, 2) . '/backend/app/bootstrap.php';

use App\Core\{Config, DB, Util};

if (Config::get('env') !== 'local') exit("Refusing: env is not 'local'\n");
if (DB::val("SELECT 1 FROM users WHERE email='demo@example.com'")) exit("Already seeded\n");
$pw = bin2hex(random_bytes(8));
DB::tx(function () use ($pw) {
    $u = DB::insert('users', ['name' => 'Demo Owner', 'email' => 'demo@example.com', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'email_verified_at' => Util::now(), 'is_super_admin' => 1]);
    $w = DB::insert('workspaces', ['name' => 'Demo Workspace', 'email' => 'demo@example.com']);
    DB::insert('workspace_members', ['workspace_id' => $w, 'user_id' => $u, 'role' => 'owner']);
    DB::insert('subscriptions', ['workspace_id' => $w]);
    $a = DB::insert('whatsapp_accounts', ['workspace_id' => $w, 'waba_id' => '10001', 'name' => 'Demo account (no token)', 'status' => 'error', 'last_error' => 'Demo data: not connected to Meta']);
    $n = DB::insert('whatsapp_numbers', ['workspace_id' => $w, 'whatsapp_account_id' => $a, 'phone_number_id' => '100011', 'display_number' => '+1 555 010 0000', 'verified_name' => 'Demo', 'quality_rating' => 'GREEN']);
    DB::insert('message_templates', ['workspace_id' => $w, 'whatsapp_account_id' => $a, 'meta_id' => '5001', 'name' => 'demo_offer', 'language' => 'en_US', 'category' => 'MARKETING', 'status' => 'APPROVED', 'components' => '[{"type":"BODY","text":"Hi {{1}}, our demo offer ends Friday."},{"type":"FOOTER","text":"Reply STOP to opt out"}]']);
    $t = DB::insert('contact_tags', ['workspace_id' => $w, 'name' => 'Demo VIP']);
    foreach (range(1, 20) as $i) {
        // 555-01xx numbers are reserved for fiction
        $c = DB::insert('contacts', ['workspace_id' => $w, 'name' => "Demo Contact $i", 'phone' => sprintf('1555010%04d', 100 + $i), 'opt_in_status' => $i % 3 ? 'opted_in' : 'unknown', 'created_at' => Util::at(time() - $i * 30000)]);
        if ($i % 4 === 0) DB::insert('contact_tag_assignments', ['contact_id' => $c, 'tag_id' => $t, 'workspace_id' => $w]);
        if ($i > 8) continue;
        $at = time() - $i * 40000;
        $v = DB::insert('conversations', ['workspace_id' => $w, 'contact_id' => $c, 'number_id' => $n, 'last_message_at' => Util::at($at), 'last_inbound_at' => Util::at($at - 60), 'last_preview' => 'Thanks for your message', 'unread_count' => $i % 2]);
        $m = ['workspace_id' => $w, 'conversation_id' => $v, 'contact_id' => $c, 'number_id' => $n, 'type' => 'text'];
        DB::insert('messages', $m + ['direction' => 'in', 'body' => 'Hello, is this in stock?', 'status' => 'received', 'created_at' => Util::at($at - 60)]);
        DB::insert('messages', $m + ['direction' => 'out', 'body' => 'Thanks for your message', 'status' => 'read', 'sent_by' => $u, 'sent_at' => Util::at($at), 'delivered_at' => Util::at($at + 5), 'read_at' => Util::at($at + 50), 'created_at' => Util::at($at)]);
    }
});
echo "Sign in as demo@example.com with password: $pw\n";
