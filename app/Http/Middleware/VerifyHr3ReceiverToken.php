<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates inbound server-to-server attendance snapshots pushed from HR2 (WMS)
 * using the `Authorization: Bearer <HR3_RECEIVER_TOKEN>` header.
 */
class VerifyHr3ReceiverToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $configured = trim((string) config('services.hr3_receiver.token', ''));

        if ($configured === '') {
            return response()->json([
                'message' => 'HR3 receiver token is not configured.',
            ], 503);
        }

        $provided = (string) ($request->bearerToken() ?? '');

        if ($provided === '' || ! hash_equals($configured, $provided)) {
            return response()->json([
                'message' => 'Unauthorized: invalid or missing Bearer token.',
            ], 401);
        }

        return $next($request);
    }
}
