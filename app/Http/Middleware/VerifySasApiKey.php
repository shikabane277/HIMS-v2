<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates inbound server-to-server calls from HIMS (Security & Administration System)
 * using the dedicated `X-API-Key` header.
 */
class VerifySasApiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $configured = trim((string) config('services.hims_sas.api_key', ''));

        if ($configured === '') {
            return response()->json([
                'message' => 'HIMS SAS integration API key is not configured on HR3.',
            ], 503);
        }

        $provided = (string) $request->header('X-API-Key', '');

        if ($provided === '' || ! hash_equals($configured, $provided)) {
            return response()->json([
                'message' => 'Unauthorized: invalid or missing X-API-Key.',
            ], 401);
        }

        return $next($request);
    }
}

