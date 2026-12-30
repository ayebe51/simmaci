<?php

namespace App\Http\Middleware;

use App\Services\RlsContext;
use Closure;
use Illuminate\Http\Request;

/**
 * Sets PostgreSQL Fail-Closed RLS session variables for authenticated requests.
 *
 * - Authorized super_admin / admin_yayasan -> explicit privileged mode.
 * - Valid operator (school_id > 0) -> strict tenant mode with school_id.
 * - Orphan operator (school_id null/invalid) -> fail-closed orphan mode (DENY all rows).
 * - Unauthenticated request -> cleared (NULL -> FAIL-CLOSED DENY).
 * - Always clears session variables in finally/terminate to prevent context leakage.
 */
class TenantScope
{
    public function handle(Request $request, Closure $next): mixed
    {
        $user = $request->user();

        if (! $user) {
            RlsContext::clear();
        } elseif ($user->hasGlobalTenantAccess()) {
            RlsContext::setPrivileged();
        } elseif ($user->school_id && (int) $user->school_id > 0) {
            RlsContext::setTenant((int) $user->school_id);
        } else {
            // Orphaned operator or non-privileged user without valid school_id: FAIL-CLOSED
            RlsContext::setOrphanOperator();
        }

        try {
            return $next($request);
        } finally {
            RlsContext::clear();
        }
    }

    public function terminate(Request $request, mixed $response): void
    {
        RlsContext::clear();
    }
}
