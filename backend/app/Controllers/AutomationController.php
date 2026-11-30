<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{ApiException, DB, Request, Util};
use App\Services\{Automation, Template};
use App\Validators\V;

final class AutomationController
{
    public function index(Request $r): array
    {
        $acts = DB::all('SELECT rule_id,type,config FROM automation_actions WHERE workspace_id=? ORDER BY position', [$r->wid]);
        return array_map(function ($x) use ($acts) {
            $x['trigger_config'] = (object) Util::arr($x['trigger_config']);
            $x['conditions'] = Util::arr($x['conditions']);
            $x['actions'] = array_values(array_map(fn($a) => ['type' => $a['type'], 'config' => (object) Util::arr($a['config'])], array_filter($acts, fn($a) => $a['rule_id'] === $x['id'])));
            return $x;
        }, DB::all('SELECT r.*,(SELECT COUNT(*) FROM automation_executions e WHERE e.rule_id=r.id) runs FROM automation_rules r WHERE r.workspace_id=? ORDER BY r.priority DESC,r.id', [$r->wid]));
    }

    private static function parse(Request $r): array
    {
        $bad = fn(string $m) => throw new ApiException(422, $m);
        $tag = fn($id) => is_scalar($id) && DB::val('SELECT 1 FROM contact_tags WHERE id=? AND workspace_id=?', [(int) $id, $r->wid]) ? (int) $id : $bad('Choose a tag');
        $v = new V($r->body());
        $row = ['name' => $v->str('name'), 'trigger_type' => $v->in('trigger_type', ['incoming_message', 'new_contact', 'keyword', 'tag_added', 'scheduled']), 'is_active' => (int) $v->bool('is_active'), 'priority' => $v->int('priority', -100, 100, 0)];
        $tc = new V($v->list('trigger_config'));
        $v->done();
        $cfg = [];
        switch ($row['trigger_type']) {
            case 'keyword':
                $cfg = ['keywords' => $tc->str('keywords', 500), 'match' => $tc->in('match', ['word', 'exact'], 'word')];
                if (trim($cfg['keywords'], ' ,') === '') $bad('Add at least one keyword');
                break;
            case 'tag_added': $cfg = ['tag_id' => $tag($v->list('trigger_config')['tag_id'] ?? 0)]; break;
            case 'scheduled':
                $cfg = ['time' => $tc->str('time', 5), 'tag_id' => $tag($v->list('trigger_config')['tag_id'] ?? 0)];
                if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $cfg['time'])) $bad('Choose a time');
                $row['next_run_at'] = Automation::nextRun($cfg['time'], (string) DB::val('SELECT timezone FROM workspaces WHERE id=?', [$r->wid]));
        }
        $tc->done();
        $conds = [];
        foreach (array_slice($v->list('conditions'), 0, 10) as $c) {
            $cv = new V(is_array($c) ? $c : []);
            $type = $cv->in('type', ['contains', 'exact', 'tag', 'business_hours', 'conversation_status']);
            $val = $type === 'tag' ? $tag($c['value'] ?? 0) : match ($type) {
                'business_hours' => $cv->in('value', ['inside', 'outside']), 'conversation_status' => $cv->in('value', ['open', 'pending', 'closed']), default => $cv->str('value', 200),
            };
            $cv->done();
            $conds[] = ['type' => $type, 'value' => $val];
        }
        $acts = [];
        foreach (array_slice($v->list('actions'), 0, 10) as $a) {
            $av = new V(is_array($a) ? $a : []);
            $type = $av->in('type', ['send_template', 'send_text', 'assign', 'add_tag', 'update_status', 'notify']);
            $raw = $av->list('config');
            $cv = new V($raw);
            $av->done();
            switch ($type) {
                case 'send_template':
                    $t = V::own('message_templates', $cv->int('template_id', 1, PHP_INT_MAX), $r->wid);
                    $c = ['template_id' => (int) $t['id'], 'variables' => Template::checkMapping($t, $cv->list('variables'))];
                    break;
                case 'send_text': $c = ['text' => $cv->str('text', 4000)]; break;
                case 'notify': $c = ['text' => $cv->str('text', 200)]; break;
                case 'assign':
                    $c = ['user_id' => $cv->int('user_id', 1, PHP_INT_MAX)];
                    if (!DB::val('SELECT 1 FROM workspace_members WHERE workspace_id=? AND user_id=?', [$r->wid, $c['user_id']])) $bad('Choose a team member');
                    break;
                case 'add_tag': $c = ['tag_id' => $tag($raw['tag_id'] ?? 0)]; break;
                default: $c = ['status' => $cv->in('status', ['open', 'pending', 'closed'])];
            }
            $cv->done();
            $acts[] = ['type' => $type, 'config' => $c];
        }
        if (!$acts) $bad('Add at least one action');
        return [$row + ['trigger_config' => Util::json((object) $cfg), 'conditions' => Util::json($conds)], $acts];
    }

    private static function saveActions(int $wid, int $id, array $acts): void
    {
        DB::exec('DELETE FROM automation_actions WHERE rule_id=?', [$id]);
        foreach ($acts as $i => $a) DB::insert('automation_actions', ['workspace_id' => $wid, 'rule_id' => $id, 'position' => $i, 'type' => $a['type'], 'config' => Util::json((object) $a['config'])]);
    }

    public function create(Request $r): array
    {
        [$row, $acts] = self::parse($r);
        $id = DB::tx(function () use ($r, $row, $acts) {
            $id = DB::insert('automation_rules', $row + ['workspace_id' => $r->wid]);
            self::saveActions($r->wid, $id, $acts);
            Util::log($r->wid, $r->uid(), 'automation_created', 'automation', $id);
            return $id;
        });
        return ['id' => $id];
    }

    public function update(Request $r): array
    {
        V::own('automation_rules', $r->id(), $r->wid);
        [$row, $acts] = self::parse($r);
        DB::tx(function () use ($r, $row, $acts) {
            DB::update('automation_rules', $row + ['next_run_at' => null], 'id=?', [$r->id()]);
            self::saveActions($r->wid, $r->id(), $acts);
            Util::log($r->wid, $r->uid(), 'automation_updated', 'automation', $r->id());
        });
        return [];
    }

    public function toggle(Request $r): array
    {
        $x = V::own('automation_rules', $r->id(), $r->wid);
        $on = (int) (new V($r->body()))->bool('is_active');
        $set = ['is_active' => $on];
        // Re-enabling must not fire a run that came due while the rule was off.
        if ($on && $x['trigger_type'] === 'scheduled') $set['next_run_at'] = Automation::nextRun(Util::arr($x['trigger_config'])['time'], (string) DB::val('SELECT timezone FROM workspaces WHERE id=?', [$r->wid]));
        DB::update('automation_rules', $set, 'id=?', [$r->id()]);
        return [];
    }

    public function delete(Request $r): array
    {
        V::own('automation_rules', $r->id(), $r->wid);
        DB::exec('DELETE FROM automation_rules WHERE id=?', [$r->id()]);
        return [];
    }

    public function executions(Request $r): array
    {
        return array_map(fn($e) => ['detail' => Util::arr($e['detail'])] + $e, DB::all('SELECT e.id,e.status,e.detail,e.created_at,r.name rule,c.name contact,c.phone FROM automation_executions e JOIN automation_rules r ON r.id=e.rule_id LEFT JOIN contacts c ON c.id=e.contact_id WHERE e.workspace_id=? ORDER BY e.id DESC LIMIT 100', [$r->wid]));
    }
}
