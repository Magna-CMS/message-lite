<?php

declare(strict_types=1);

namespace Magna\MessageLite\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * CORS for this plugin's API routes only, driven by `message-lite.cors_origins`.
 *
 * Empty list (the default) means nothing is added. A listed origin is echoed
 * back by name, never `*`, because the answer carries credentials-bearing
 * requests; `Vary: Origin` keeps caches from serving one origin's answer to
 * another. Preflight is answered here with a 204.
 */
final class AllowConfiguredOrigins
{
    public function handle(Request $request, Closure $next): Response
    {
        $origin = $request->headers->get('Origin');

        if ($origin === null || ! $this->allowed($origin)) {
            return $next($request);
        }

        $response = $request->isMethod('OPTIONS') ? response()->noContent() : $next($request);

        $response->headers->set('Access-Control-Allow-Origin', $origin);
        $response->headers->set('Access-Control-Allow-Credentials', 'true');
        $response->headers->set('Vary', 'Origin', false);

        if ($request->isMethod('OPTIONS')) {
            $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, PATCH, DELETE, OPTIONS');
            $response->headers->set(
                'Access-Control-Allow-Headers',
                'Authorization, Content-Type, Accept, X-Requested-With, X-Socket-ID',
            );
            $response->headers->set('Access-Control-Max-Age', '600');
        }

        return $response;
    }

    private function allowed(string $origin): bool
    {
        $list = config('message-lite.cors_origins', []);

        return is_array($list) && in_array($origin, $list, true);
    }
}
