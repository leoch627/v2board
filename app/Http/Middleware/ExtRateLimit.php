<?php

namespace App\Http\Middleware;

use App\Services\Audit\RateLimitService;
use Closure;

/**
 * Configurable per-scene rate limiting (see App\Services\Audit\RateLimitService).
 * Registered in the "api" and "web" middleware groups; requests that don't
 * belong to a limited scene pass straight through. Fails open: a cache outage
 * must never take the API down.
 */
class ExtRateLimit
{
    public function handle($request, Closure $next)
    {
        try {
            $retryAfter = RateLimitService::hitRequest($request);
        } catch (\Throwable $e) {
            $retryAfter = null;
        }
        if ($retryAfter !== null) {
            return RateLimitService::tooManyResponse($retryAfter);
        }
        return $next($request);
    }
}
