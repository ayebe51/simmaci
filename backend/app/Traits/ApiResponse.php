<?php

namespace App\Traits;

use App\Support\ErrorSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;

trait ApiResponse
{
    protected function successResponse(mixed $data, string $message = 'Berhasil.', int $status = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data'    => $data,
        ], $status);
    }

    protected function errorResponse(string $message, mixed $errors = null, int $status = 400): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors'  => $errors,
        ], $status);
    }

    /**
     * Log full sanitized exception context internally and return a public-safe
     * JSON response with correlation_id + error_code (never leaking SQL or paths).
     */
    protected function serverErrorResponse(
        string $publicMessage,
        \Throwable $e,
        string $errorCode = 'INTERNAL_ERROR',
        int $status = 500,
        array $context = []
    ): JsonResponse {
        $correlationId = ErrorSanitizer::correlationId();

        Log::error("[{$errorCode}] {$publicMessage}", ErrorSanitizer::logContext($e, null, array_merge($context, [
            'error_code'     => $errorCode,
            'correlation_id' => $correlationId,
        ])));

        return response()->json([
            'success'        => false,
            'message'        => $publicMessage,
            'error_code'     => $errorCode,
            'correlation_id' => $correlationId,
            'errors'         => null,
        ], $status)->header('X-Correlation-ID', $correlationId);
    }

    protected function validationErrorResponse(array $errors): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Data tidak valid.',
            'errors'  => $errors,
        ], 422);
    }

    protected function paginatedResponse(LengthAwarePaginator $paginator, string $message = 'Berhasil.'): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data'    => [
                'items' => $paginator->items(),
                'meta'  => [
                    'currentPage' => $paginator->currentPage(),
                    'lastPage'    => $paginator->lastPage(),
                    'perPage'     => $paginator->perPage(),
                    'total'       => $paginator->total(),
                ],
            ],
        ]);
    }
}
