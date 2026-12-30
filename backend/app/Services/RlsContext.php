<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Centralized PostgreSQL Row-Level Security (RLS) session context manager.
 *
 * Implements FAIL-CLOSED BY DEFAULT semantics:
 * - Missing context (NULL) or empty/invalid values ALWAYS evaluate to DENY in SQL policies.
 * - Elevated or public-intake contexts must be entered explicitly and are reset in finally blocks.
 * - Uses parameterized set_config() calls to prevent SQL injection.
 */
final class RlsContext
{
    public const MODE_TENANT = 'tenant';
    public const MODE_PRIVILEGED = 'privileged';
    public const MODE_PUBLIC_READ = 'public_read';
    public const MODE_PUBLIC_PPDB = 'public_ppdb';
    public const MODE_AUTH_AUDIT = 'auth_audit';

    private static function isPgsql(?string $connection = null): bool
    {
        $conn = $connection ? DB::connection($connection) : DB::connection();

        return $conn->getDriverName() === 'pgsql';
    }

    /**
     * Bind current session to a specific valid tenant school_id.
     */
    public static function setTenant(int $schoolId, ?string $connection = null): void
    {
        if ($schoolId <= 0) {
            self::setOrphanOperator($connection);

            return;
        }

        if (! self::isPgsql($connection)) {
            return;
        }

        $conn = $connection ? DB::connection($connection) : DB::connection();
        $conn->select("SELECT set_config('app.tenant_mode', ?, false), set_config('app.current_school_id', ?, false)", [
            self::MODE_TENANT,
            (string) $schoolId,
        ]);
    }

    /**
     * Explicitly mark an operator without a school_id (fail-closed -> DENY all tenant rows).
     */
    public static function setOrphanOperator(?string $connection = null): void
    {
        if (! self::isPgsql($connection)) {
            return;
        }

        $conn = $connection ? DB::connection($connection) : DB::connection();
        $conn->select("SELECT set_config('app.tenant_mode', ?, false), set_config('app.current_school_id', '', false)", [
            self::MODE_TENANT,
        ]);
    }

    /**
     * Explicitly authorize privileged (super_admin / admin_yayasan / trusted job) access.
     */
    public static function setPrivileged(?string $connection = null): void
    {
        if (! self::isPgsql($connection)) {
            return;
        }

        $conn = $connection ? DB::connection($connection) : DB::connection();
        $conn->select("SELECT set_config('app.tenant_mode', ?, false), set_config('app.current_school_id', '', false)", [
            self::MODE_PRIVILEGED,
        ]);
    }

    /**
     * Narrow SELECT-only context for public portals, public verification, and public attendance lookups.
     */
    public static function setPublicRead(?string $connection = null): void
    {
        if (! self::isPgsql($connection)) {
            return;
        }

        $conn = $connection ? DB::connection($connection) : DB::connection();
        $conn->select("SELECT set_config('app.tenant_mode', ?, false), set_config('app.current_school_id', '', false)", [
            self::MODE_PUBLIC_READ,
        ]);
    }

    /**
     * Narrow PPDB public portal context (SELECT schools/active periods/registrations + INSERT registrations only).
     */
    public static function setPublicPpdb(?string $connection = null): void
    {
        if (! self::isPgsql($connection)) {
            return;
        }

        $conn = $connection ? DB::connection($connection) : DB::connection();
        $conn->select("SELECT set_config('app.tenant_mode', ?, false), set_config('app.current_school_id', '', false)", [
            self::MODE_PUBLIC_PPDB,
        ]);
    }

    /**
     * Narrow auth context (SELECT schools for registration lookup + INSERT-only activity_logs).
     */
    public static function setAuthAudit(?string $connection = null): void
    {
        if (! self::isPgsql($connection)) {
            return;
        }

        $conn = $connection ? DB::connection($connection) : DB::connection();
        $conn->select("SELECT set_config('app.tenant_mode', ?, false), set_config('app.current_school_id', '', false)", [
            self::MODE_AUTH_AUDIT,
        ]);
    }

    /**
     * Reset both RLS GUCs to NULL (FAIL-CLOSED).
     */
    public static function clear(?string $connection = null): void
    {
        if (! self::isPgsql($connection)) {
            return;
        }

        $conn = $connection ? DB::connection($connection) : DB::connection();
        $conn->statement('RESET app.tenant_mode');
        $conn->statement('RESET app.current_school_id');
    }

    /**
     * Snapshot current session GUCs so nested scoped calls restore previous state safely.
     *
     * @return array{mode: ?string, school_id: ?string}|null
     */
    private static function snapshot(?string $connection = null): ?array
    {
        if (! self::isPgsql($connection)) {
            return null;
        }

        $conn = $connection ? DB::connection($connection) : DB::connection();
        $row = $conn->selectOne("SELECT current_setting('app.tenant_mode', true) AS mode, current_setting('app.current_school_id', true) AS school_id");

        return [
            'mode' => $row?->mode !== null ? (string) $row->mode : null,
            'school_id' => $row?->school_id !== null ? (string) $row->school_id : null,
        ];
    }

    /**
     * Restore a previously captured GUC snapshot (or clear to FAIL-CLOSED if previously unset).
     *
     * @param array{mode: ?string, school_id: ?string}|null $snapshot
     */
    private static function restore(?array $snapshot, ?string $connection = null): void
    {
        if (! self::isPgsql($connection)) {
            return;
        }

        if ($snapshot === null || ($snapshot['mode'] === null && $snapshot['school_id'] === null)) {
            self::clear($connection);

            return;
        }

        $conn = $connection ? DB::connection($connection) : DB::connection();
        if ($snapshot['mode'] === null) {
            $conn->statement('RESET app.tenant_mode');
        } else {
            $conn->select("SELECT set_config('app.tenant_mode', ?, false)", [$snapshot['mode']]);
        }

        if ($snapshot['school_id'] === null) {
            $conn->statement('RESET app.current_school_id');
        } else {
            $conn->select("SELECT set_config('app.current_school_id', ?, false)", [$snapshot['school_id']]);
        }
    }

    /**
     * Execute callback under explicit privileged context and restore prior context in finally.
     */
    public static function runAsPrivileged(callable $callback, ?string $connection = null): mixed
    {
        $prev = self::snapshot($connection);
        self::setPrivileged($connection);
        try {
            return $callback();
        } finally {
            self::restore($prev, $connection);
        }
    }

    /**
     * Execute callback under narrow SELECT-only public context and restore prior context in finally.
     */
    public static function runAsPublicRead(callable $callback, ?string $connection = null): mixed
    {
        $prev = self::snapshot($connection);
        self::setPublicRead($connection);
        try {
            return $callback();
        } finally {
            self::restore($prev, $connection);
        }
    }

    /**
     * Execute callback under narrow PPDB public context and restore prior context in finally.
     */
    public static function runAsPublicPpdb(callable $callback, ?string $connection = null): mixed
    {
        $prev = self::snapshot($connection);
        self::setPublicPpdb($connection);
        try {
            return $callback();
        } finally {
            self::restore($prev, $connection);
        }
    }

    /**
     * Execute callback under narrow auth audit context and restore prior context in finally.
     */
    public static function runAsAuthAudit(callable $callback, ?string $connection = null): mixed
    {
        $prev = self::snapshot($connection);
        self::setAuthAudit($connection);
        try {
            return $callback();
        } finally {
            self::restore($prev, $connection);
        }
    }

    /**
     * Execute callback bound to a specific tenant school_id and restore prior context in finally.
     */
    public static function runForTenant(int $schoolId, callable $callback, ?string $connection = null): mixed
    {
        $prev = self::snapshot($connection);
        self::setTenant($schoolId, $connection);
        try {
            return $callback();
        } finally {
            self::restore($prev, $connection);
        }
    }
}
