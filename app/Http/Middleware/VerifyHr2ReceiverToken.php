<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates inbound HR2 -> HR3 employee master sync calls using `Authorization: Bearer <HR3_RECEIVER_TOKEN>`.
 */
class VerifyHr2ReceiverToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $configured = trim((string) config('services.hr2_receiver.token', ''));

        if ($configured === '') {
            return response()->json([
                'message' => 'HR3_RECEIVER_TOKEN is not configured on HR3.',
            ], 503);
        }

        $provided = (string) ($request->bearerToken() ?? '');

        if ($provided === '' || ! hash_equals($configured, $provided)) {
            return response()->json([
                'message' => 'Unauthorized: invalid or missing bearer token.',
            ], 401);
        }

        return $next($request);
    }
}
