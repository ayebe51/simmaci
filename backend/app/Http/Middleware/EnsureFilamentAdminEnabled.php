<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureFilamentAdminEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('app.filament_admin_enabled', false)) {
            abort(404);
        }

        return $next($request);
    }
}
