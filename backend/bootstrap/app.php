<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // Register warmup routes (health checks and connection warming)
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/warmup.php'));
        },
    )
    ->withCommands([
        __DIR__.'/../app/Console/Commands',
    ])
    ->withMiddleware(function (Middleware $middleware) {
        $trustedProxies = env('TRUSTED_PROXIES', '127.0.0.1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16');
        $proxies = is_string($trustedProxies)
            ? (in_array(trim($trustedProxies), ['*', '**'], true) ? trim($trustedProxies) : array_values(array_filter(array_map('trim', explode(',', $trustedProxies)))))
            : $trustedProxies;

        $middleware->trustProxies(
            at: $proxies,
            headers: \Illuminate\Http\Request::HEADER_X_FORWARDED_FOR |
                     \Illuminate\Http\Request::HEADER_X_FORWARDED_HOST |
                     \Illuminate\Http\Request::HEADER_X_FORWARDED_PORT |
                     \Illuminate\Http\Request::HEADER_X_FORWARDED_PROTO
        );

        // Note: NOT using EnsureFrontendRequestsAreStateful because
        // this app uses token-based auth (Bearer), not cookie/session auth.
        // Adding it causes "CSRF token mismatch" errors on login.

        $middleware->api(prepend: [
            \App\Http\Middleware\AssignCorrelationId::class,
        ]);

        $middleware->alias([
            'verified'     => \App\Http\Middleware\EnsureEmailIsVerified::class,
            'tenant'       => \App\Http\Middleware\TenantScope::class,
            'rls_context'  => \App\Http\Middleware\SetRlsContext::class,
            'valid_tenant' => \App\Http\Middleware\EnsureTenantIsValid::class,
            'role'         => \App\Http\Middleware\CheckRole::class,
            'slow_queries' => \App\Http\Middleware\LogSlowQueries::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (\Throwable $e, \Illuminate\Http\Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            if (
                $e instanceof \Illuminate\Validation\ValidationException ||
                $e instanceof \Illuminate\Auth\AuthenticationException ||
                $e instanceof \Illuminate\Auth\Access\AuthorizationException ||
                $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
            ) {
                return null;
            }

            $correlationId = \App\Support\ErrorSanitizer::correlationId($request);

            \Illuminate\Support\Facades\Log::error(
                '[INTERNAL_ERROR] Unhandled API exception',
                \App\Support\ErrorSanitizer::logContext($e, $request, [
                    'error_code'     => 'INTERNAL_ERROR',
                    'correlation_id' => $correlationId,
                ])
            );

            return response()->json([
                'success'        => false,
                'message'        => 'Terjadi kesalahan internal pada server.',
                'error_code'     => 'INTERNAL_ERROR',
                'correlation_id' => $correlationId,
                'errors'         => null,
            ], 500)->header('X-Correlation-ID', $correlationId);
        });
    })->create();

return $app;

