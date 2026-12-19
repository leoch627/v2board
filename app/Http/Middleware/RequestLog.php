<?php

namespace App\Http\Middleware;

use App\Services\Audit\AdminAuditLogger;
use Closure;

class RequestLog
{
    /**
     * Handle an incoming request.
     *
     * Writes the admin operation audit log (v2_admin_audit_log, secrets masked,
     * secure path removed) for every non-GET request. This replaces the former
     * info("POST {$path}") line, which copied the raw request (passwords,
     * tokens) and the secret admin path into v2_log.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        $input = AdminAuditLogger::snapshot($request);
        $response = $next($request);
        AdminAuditLogger::handle($request, $response, $input);
        return $response;
    }
}
