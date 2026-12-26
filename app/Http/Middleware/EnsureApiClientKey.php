<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Optional V2 client authorization layer using a shared secret from `.env` (`API_CLIENT_KEY`).
 * Uses constant-time comparison via `hash_equals()`.
 */
class EnsureApiClientKey
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $configuredKey = config('security.api_client_key');

        if (! is_string($configuredKey) || $configuredKey === '') {
            return $next($request);
        }

        $headerName = (string) config('security.api_client_key_header', 'X-App-Key');
        $providedKey = (string) $request->header($headerName, '');

        if ($providedKey === '' || ! hash_equals($configuredKey, $providedKey)) {
            return response()->json([
                'messages' => [__('auth.unauthorized')],
                'code' => 403,
            ], 403);
        }

        return $next($request);
    }
}
