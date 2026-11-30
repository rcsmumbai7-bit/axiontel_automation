<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{ApiException, DB, Util};

/** Reads variables out of a Meta template and builds the send payload. */
final class Template
{
    public const FIELDS = ['name', 'phone', 'email', 'company'];

    /** @return array{supported:bool,reason:?string,variables:list<array{key:string,label:string}>} */
    public static function spec(array $t): array
    {
        $vars = [];
        $bad = $t['category'] === 'AUTHENTICATION' ? 'Authentication templates are for one-time codes and cannot be sent from here' : null;
        foreach (Util::arr($t['components']) as $c) {
            switch (strtoupper($c['type'] ?? '')) {
                case 'HEADER':
                    $f = strtoupper($c['format'] ?? 'TEXT');
                    if ($f === 'TEXT') foreach (self::names($c['text'] ?? '') as $n) $vars[] = ['key' => "header:$n", 'label' => "Header {{{$n}}}"];
                    elseif (in_array($f, ['IMAGE', 'VIDEO', 'DOCUMENT'], true)) $vars[] = ['key' => "media:" . strtolower($f), 'label' => ucfirst(strtolower($f)) . ' link (https)'];
                    else $bad ??= "Header type $f is not supported";
                    break;
                case 'BODY':
                    foreach (self::names($c['text'] ?? '') as $n) $vars[] = ['key' => "body:$n", 'label' => "Body {{{$n}}}"];
                    break;
                case 'FOOTER': break;
                case 'BUTTONS':
                    foreach ($c['buttons'] ?? [] as $i => $b) {
                        $bt = strtoupper($b['type'] ?? '');
                        if ($bt === 'URL') { if (str_contains($b['url'] ?? '', '{{')) $vars[] = ['key' => "button:$i", 'label' => "Button \"{$b['text']}\" link ending"]; }
                        elseif (!in_array($bt, ['QUICK_REPLY', 'PHONE_NUMBER'], true)) $bad ??= "Button type $bt is not supported";
                    }
                    break;
                default: $bad ??= 'Component ' . ($c['type'] ?? '?') . ' is not supported';
            }
        }
        return ['supported' => $bad === null, 'reason' => $bad, 'variables' => $vars];
    }

    private static function names(string $s): array
    {
        preg_match_all('/\{\{\s*(\w+)\s*\}\}/', $s, $m);
        return array_values(array_unique($m[1]));
    }

    /** Checks a saved variable mapping against the template: {key:{source,value}}. */
    public static function checkMapping(array $t, array $map): array
    {
        $s = self::spec($t);
        if (!$s['supported']) throw new ApiException(422, $s['reason']);
        $out = [];
        foreach ($s['variables'] as ['key' => $k, 'label' => $l]) {
            $m = is_array($map[$k] ?? null) ? $map[$k] : [];
            $src = $m['source'] ?? 'static';
            $val = is_string($m['value'] ?? '') ? trim($m['value'] ?? '') : '';
            if ($src !== 'static' && !in_array($src, self::FIELDS, true)) throw new ApiException(422, "$l: choose a valid source", ["variables.$k" => 'Invalid source']);
            if ($src === 'static' && $val === '') throw new ApiException(422, "$l needs a value", ["variables.$k" => 'Required']);
            if (mb_strlen($val) > 1000) throw new ApiException(422, "$l is too long");
            if (str_starts_with($k, 'media:') && ($src !== 'static' || !preg_match('#^https://\S+$#', $val))) throw new ApiException(422, "$l must be an https link");
            $out[$k] = ['source' => $src, 'value' => $val];
        }
        return $out;
    }

    /** @return array{0:array,1:string} send payload, preview text. Throws when a contact has no value for a variable. */
    public static function build(array $t, array $map, array $contact): array
    {
        $val = [];
        foreach ($map as $k => $m) {
            $v = $m['source'] === 'static' ? $m['value'] : ((string) ($contact[$m['source']] ?? '') ?: $m['value']);
            $v = trim(preg_replace('/\s+/u', ' ', $v)); // Meta rejects newlines and tabs in parameters
            if ($v === '') throw new ApiException(422, "Contact has no value for variable $k");
            $val[$k] = $v;
        }
        $named = strtoupper($t['parameter_format']) === 'NAMED';
        $comps = [];
        $preview = '';
        foreach (Util::arr($t['components']) as $c) {
            $type = strtolower($c['type']);
            if ($type === 'header' || $type === 'body') {
                $f = strtolower($c['format'] ?? 'text');
                if ($type === 'header' && $f !== 'text') {
                    $comps[] = ['type' => 'header', 'parameters' => [['type' => $f, $f => ['link' => $val["media:$f"]]]]];
                    continue;
                }
                $ps = [];
                $names = self::names($c['text'] ?? '');
                if (!$named) sort($names, SORT_NUMERIC);
                foreach ($names as $n) $ps[] = ['type' => 'text', 'text' => $val["$type:$n"]] + ($named ? ['parameter_name' => $n] : []);
                if ($ps) $comps[] = ['type' => $type, 'parameters' => $ps];
                if ($type === 'body') $preview = preg_replace_callback('/\{\{\s*(\w+)\s*\}\}/', fn($m) => $val["body:$m[1]"] ?? $m[0], $c['text'] ?? '');
            } elseif ($type === 'buttons') {
                foreach ($c['buttons'] as $i => $b) if (isset($val["button:$i"])) $comps[] = ['type' => 'button', 'sub_type' => 'url', 'index' => (string) $i, 'parameters' => [['type' => 'text', 'text' => $val["button:$i"]]]];
            }
        }
        return [['name' => $t['name'], 'language' => ['code' => $t['language']]] + ($comps ? ['components' => $comps] : []), $preview];
    }

    public static function sync(array $account): int
    {
        $rows = WhatsAppService::forAccount((int) $account['id'])->getMessageTemplates($account['waba_id']);
        DB::tx(function () use ($rows, $account) {
            $seen = [];
            foreach ($rows as $t) {
                $seen[] = (string) $t['id'];
                DB::exec('INSERT INTO message_templates (workspace_id,whatsapp_account_id,meta_id,name,language,category,status,parameter_format,rejected_reason,components)
                    VALUES (?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE name=VALUES(name),language=VALUES(language),category=VALUES(category),status=VALUES(status),
                    parameter_format=VALUES(parameter_format),rejected_reason=VALUES(rejected_reason),components=VALUES(components)',
                    [$account['workspace_id'], $account['id'], (string) $t['id'], $t['name'], $t['language'], strtoupper($t['category']), strtoupper($t['status']),
                        strtoupper($t['parameter_format'] ?? 'POSITIONAL'), ($t['rejected_reason'] ?? 'NONE') === 'NONE' ? null : $t['rejected_reason'], Util::json($t['components'] ?? [])]);
            }
            // Campaigns reference templates, so ones removed at Meta are kept but made unsendable.
            $not = $seen ? ' AND meta_id NOT IN (' . DB::in($seen) . ')' : '';
            DB::exec("UPDATE message_templates SET status='DELETED' WHERE whatsapp_account_id=?$not", [$account['id'], ...$seen]);
            DB::update('whatsapp_accounts', ['templates_synced_at' => Util::now()], 'id=?', [$account['id']]);
        });
        return count($rows);
    }
}
