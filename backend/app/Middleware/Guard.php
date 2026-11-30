<?php
declare(strict_types=1);
namespace App\Middleware;

use App\Core\{ApiException, Auth, Config, RateLimit, Request};

final class Guard
{
    /** $need: public | user | super | agent | manager | admin | owner */
    public static function check(Request $r, string $need): void
    {
        $origin = $r->header('Origin');
        $write = !in_array($r->method, ['GET', 'HEAD'], true);
        if ($origin !== '' && !in_array($origin, Config::get('allowed_origins', []), true)) throw new ApiException(403, 'Origin not allowed');
        // Cross-site pages cannot add this header without a CORS preflight, which we never grant.
        if ($write && $r->header('X-Requested-With') !== 'axiontel') throw new ApiException(403, 'Missing request header');
        Auth::load($r);
        RateLimit::hit('api|' . ($r->user['id'] ?? $r->ip()), 600, 60);
        if ($need === 'public') return;
        if (!$r->user) throw new ApiException(401, 'Please sign in');
        if ($write && !hash_equals($r->session['csrf_token'], $r->header('X-CSRF-Token'))) throw new ApiException(403, 'Session token mismatch. Refresh the page.');
        if ($need === 'user') return;
        if ($need === 'super') {
            if (!$r->user['is_super_admin']) throw new ApiException(403, 'Super admin only');
            return;
        }
        if (!$r->wid) throw new ApiException(409, 'Select a workspace first');
        if (!$r->can($need)) throw new ApiException(403, 'Your role does not allow this action');
    }
}
