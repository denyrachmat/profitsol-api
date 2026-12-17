<?php

namespace App\Http\Middleware;

use App\Support\RPA\RpaSignature;
use Closure;
use Illuminate\Http\Request;

class VerifyRpaCallback
{
    /**
     * Protect robot callbacks when RPA_CALLBACK_KEY is configured.
     * Accepts either X-RPA-Key or X-RPA-Timestamp + X-RPA-Signature.
     */
    public function handle(Request $request, Closure $next)
    {
        $key = (string) config('rpa.callback_key', '');

        if ($key === '') {
            return $next($request);
        }

        $providedKey = trim((string) $request->header('X-RPA-Key', ''));
        if ($providedKey !== '' && hash_equals($key, $providedKey)) {
            return $next($request);
        }

        $timestamp = trim((string) $request->header('X-RPA-Timestamp', ''));
        $signature = trim((string) $request->header('X-RPA-Signature', ''));

        if (RpaSignature::verify($key, $timestamp, $signature, $request->getContent(), (int) config('rpa.callback_ttl', 300))) {
            return $next($request);
        }

        return response()->json([
            'status' => false,
            'message' => 'Unauthorized RPA callback.',
        ], 401);
    }
}
