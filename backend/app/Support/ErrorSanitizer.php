<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

class ErrorSanitizer
{
    /**
     * Redact sensitive secrets, DSNs, credentials, and tokens from log or debug strings.
     */
    public static function redact(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        $patterns = [
            // DSN / URI credentials: scheme://user:pass@host
            '/([a-zA-Z][a-zA-Z0-9+.-]*:\/\/[^:\s\/]+:)([^@\s\/]+)(@)/' => '$1[REDACTED]$3',
            // Bearer / Basic authorization headers
            '/\b(Bearer|Basic)\s+[A-Za-z0-9\-._~+\/]+=*/i' => '$1 [REDACTED]',
            // Key-value secret pairs in strings or connection errors
            '/\b(password|passwd|pwd|secret|token|api_key|apikey|app_key|db_password|redis_password|access_key|secret_key)\s*([=:])\s*([^\s,;]+)/i' => '$1$2[REDACTED]',
            // Sanctum personal access tokens (e.g., 123|abcdef...)
            '/\b\d+\|[A-Za-z0-9]{20,}\b/' => '[REDACTED_TOKEN]',
        ];

        return (string) preg_replace(array_keys($patterns), array_values($patterns), $text);
    }

    /**
     * Resolve or generate the active request correlation ID.
     */
    public static function correlationId(?Request $request = null): string
    {
        $req = $request ?? (app()->bound('request') ? request() : null);

        if ($req instanceof Request) {
            $attr = $req->attributes->get('correlation_id');
            if (is_string($attr) && $attr !== '') {
                return $attr;
            }
        }

        return (string) \Illuminate\Support\Str::uuid();
    }

    /**
     * Produce a public-safe error message for row-level batch failures without leaking SQL/paths.
     */
    public static function safeRowError(\Throwable $e, string $fallback = 'Gagal memproses baris data.'): string
    {
        if ($e instanceof \InvalidArgumentException || $e instanceof \DomainException) {
            return self::redact($e->getMessage());
        }

        if ($e instanceof QueryException) {
            return match ((string) $e->getCode()) {
                '23505' => 'Data duplikat terdeteksi.',
                '23503' => 'Referensi data terkait tidak valid.',
                '23502' => 'Data wajib tidak boleh kosong.',
                default => $fallback,
            };
        }

        return $fallback;
    }

    /**
     * Build safe logging context for an exception without leaking credentials.
     */
    public static function logContext(\Throwable $e, ?Request $request = null, array $extra = []): array
    {
        $req = $request ?? (app()->bound('request') ? request() : null);
        $user = $req?->user();

        return array_merge([
            'correlation_id' => self::correlationId($req),
            'exception'      => get_class($e),
            'message'        => self::redact($e->getMessage()),
            'file'           => $e->getFile(),
            'line'           => $e->getLine(),
            'user_id'        => $user?->id,
            'school_id'      => $user?->school_id,
            'path'           => $req?->path(),
            'method'         => $req?->method(),
        ], $extra);
    }
}
