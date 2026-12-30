<?php

namespace App\Http\Middleware;

use App\Services\RlsContext;
use Closure;
use Illuminate\Http\Request;

/**
 * Sets an explicit, narrow, fail-closed PostgreSQL RLS mode for non-tenant public routes
 * (e.g. public_read, public_ppdb, auth_audit) and guarantees cleanup in finally/terminate.
 */
class SetRlsContext
{
    public function handle(Request $request, Closure $next, string $mode = ''): mixed
    {
        match ($mode) {
            RlsContext::MODE_PUBLIC_READ => RlsContext::setPublicRead(),
            RlsContext::MODE_PUBLIC_PPDB => RlsContext::setPublicPpdb(),
            RlsContext::MODE_AUTH_AUDIT  => RlsContext::setAuthAudit(),
            default                      => RlsContext::clear(),
        };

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
