<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

/*
|--------------------------------------------------------------------------
| Warmup Routes
|--------------------------------------------------------------------------
|
| These routes are used to warm up the application after idle periods
| to prevent gateway timeouts on first request.
|
*/

// Version endpoint - returns safe build metadata
Route::get('/version', function () {
    return response()->json([
        'version'     => config('app.version', '1.0.0'),
        'build'       => env('APP_BUILD_ID', 'production'),
        'environment' => app()->environment(),
        'timestamp'   => now()->toIso8601String(),
    ], 200, [
        'Cache-Control' => 'no-cache, no-store, must-revalidate',
    ]);
});

// Simple health check (no DB, no cache)
Route::get('/health', function () {
    return response()->json(['status' => 'ok'], 200);
});

// Deep health check (with DB and cache)
Route::get('/health/deep', function () {
    try {
        // Test database connection with real query (verifies socket is alive)
        DB::select('SELECT 1');
        $dbStatus = 'ok';
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::error('[HealthCheck] DB connection failed', [
            'error' => \App\Support\ErrorSanitizer::redact($e->getMessage()),
        ]);
        $dbStatus = 'unavailable';
    }

    try {
        // Test cache connection
        Cache::get('health_check');
        $cacheStatus = 'ok';
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::error('[HealthCheck] Cache connection failed', [
            'error' => \App\Support\ErrorSanitizer::redact($e->getMessage()),
        ]);
        $cacheStatus = 'unavailable';
    }

    $isHealthy = ($dbStatus === 'ok' && $cacheStatus === 'ok');

    return response()->json([
        'status' => $isHealthy ? 'ok' : 'degraded',
        'database' => $dbStatus,
        'cache' => $cacheStatus,
        'timestamp' => now()->toIso8601String(),
    ], $isHealthy ? 200 : 503);
});

// Warmup endpoint - preloads connections
Route::get('/warmup', function () {
    try {
        // Warm up database connection with active query
        DB::select('SELECT 1');
        
        // Warm up cache connection
        Cache::remember('warmup_check', 60, fn() => now()->timestamp);
        
        // Warm up config cache
        config('app.name');
        
        return response()->json([
            'status' => 'warmed_up',
            'timestamp' => now()->toIso8601String(),
        ], 200);
    } catch (\Throwable $e) {
        $correlationId = \App\Support\ErrorSanitizer::correlationId();
        \Illuminate\Support\Facades\Log::error('[Warmup] Warmup failed', [
            'correlation_id' => $correlationId,
            'error'          => \App\Support\ErrorSanitizer::redact($e->getMessage()),
        ]);
        return response()->json([
            'status'         => 'error',
            'message'        => 'Gagal memproses pemanasan koneksi.',
            'error_code'     => 'WARMUP_ERROR',
            'correlation_id' => $correlationId,
        ], 500);
    }
});

