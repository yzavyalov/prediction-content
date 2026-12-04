<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class   VerifyWrangleResolutionSignature
{
    private const MAX_TIMESTAMP_DIFFERENCE = 300;

    public function handle(
        Request $request,
        Closure $next
    ): Response {
        $secret = (string) config(
            'services.wrangle.import_secret'
        );

        if (trim($secret) === '') {
            Log::error(
                'Wrangle resolution secret is not configured.'
            );

            return response()->json([
                'message' => 'Service unavailable.',
            ], 503);
        }

        $timestamp = $request->header(
            'X-Wrangle-Timestamp'
        );

        $signature = $request->header(
            'X-Wrangle-Signature'
        );

        /*
         * Validate required signature headers.
         */

        if (
            !is_string($timestamp)
            || !is_string($signature)
            || !preg_match('/\A[0-9]{10}\z/', $timestamp)
            || !preg_match('/\A[a-fA-F0-9]{64}\z/', $signature)
        ) {
            return response()->json([
                'message' => 'Invalid signature headers.',
            ], 401);
        }

        /*
         * Reject expired requests and requests
         * with timestamps too far in the future.
         */

        if (
            abs(time() - (int) $timestamp)
            > self::MAX_TIMESTAMP_DIFFERENCE
        ) {
            return response()->json([
                'message' => 'Request timestamp expired or invalid.',
            ], 401);
        }

        /*
         * Calculate the expected signature using
         * the original, unmodified request body.
         */

        $rawBody = $request->getContent();

        $expectedSignature = hash_hmac(
            'sha256',
            $timestamp . '.' . $rawBody,
            $secret
        );

        /*
         * Compare signatures using a timing-safe
         * comparison function.
         */

        if (!hash_equals(
            $expectedSignature,
            strtolower($signature)
        )) {
            Log::warning(
                'Invalid Wrangle resolution request signature.',
                [
                    'ip' => $request->ip(),
                    'path' => $request->path(),
                ]
            );

            return response()->json([
                'message' => 'Invalid request signature.',
            ], 401);
        }

        /*
         * Only authenticated JSON requests
         * are accepted by the resolution API.
         */

        if (!$request->isJson()) {
            return response()->json([
                'message' => 'Content-Type must be application/json.',
            ], 415);
        }

        return $next($request);
    }
}
