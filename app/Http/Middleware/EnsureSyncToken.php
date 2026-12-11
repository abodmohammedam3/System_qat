<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * حماية نقاط المزامنة /sync:
 *  1) SYNC_ENABLE=true وإلا 404 (لا تسرّب وجود الميزة).
 *  2) ترويسة X-Sync-Token تطابق SYNC_TOKEN (مقارنة زمن-ثابتة).
 */
class EnsureSyncToken
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!config('sync.enable')) {
            abort(404);
        }

        $expected = (string) config('sync.token', '');
        $provided = (string) $request->header('X-Sync-Token', '');

        if ($expected === '' || $provided === ''
            || !hash_equals($expected, $provided)) {
            return response()->json(['message' => 'Unauthorized sync token'], 401);
        }

        return $next($request);
    }
}
