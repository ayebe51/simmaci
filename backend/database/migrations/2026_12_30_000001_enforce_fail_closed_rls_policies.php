<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const RLS_TABLES = [
        'schools',
        'teachers',
        'students',
        'sk_documents',
        'activity_logs',
        'ppdb_periods',
        'ppdb_registrations',
    ];

    /**
     * Subfase P0.3 (Implementation Plan V2 — DEC-03 Opsi A):
     * Enforce FAIL-CLOSED BY DEFAULT Row-Level Security with FORCE ROW LEVEL SECURITY,
     * explicit USING / WITH CHECK policies per DML operation, anti-crash tenant cast,
     * and SECURITY DEFINER boolean global identity lookup (no NULL bypass).
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // 1. Fail-closed GUC helper functions (never crash with SQLSTATE 22P02 on invalid input,
        //    never treat missing/NULL context as super admin).
        DB::statement("
            CREATE OR REPLACE FUNCTION public.simmaci_current_tenant_id()
            RETURNS bigint
            LANGUAGE sql
            STABLE
            AS \$\$
                SELECT CASE
                    WHEN current_setting('app.tenant_mode', true) = 'tenant'
                     AND current_setting('app.current_school_id', true) ~ '^[1-9][0-9]*$'
                    THEN current_setting('app.current_school_id', true)::bigint
                    ELSE NULL
                END;
            \$\$;
        ");

        DB::statement("
            CREATE OR REPLACE FUNCTION public.simmaci_is_privileged_context()
            RETURNS boolean
            LANGUAGE sql
            STABLE
            AS \$\$
                SELECT COALESCE(
                    current_setting('app.tenant_mode', true) = 'privileged'
                    AND COALESCE(current_setting('app.current_school_id', true), '') = '',
                    false
                );
            \$\$;
        ");

        DB::statement("
            CREATE OR REPLACE FUNCTION public.simmaci_is_public_read_context()
            RETURNS boolean
            LANGUAGE sql
            STABLE
            AS \$\$
                SELECT COALESCE(
                    current_setting('app.tenant_mode', true) = 'public_read'
                    AND COALESCE(current_setting('app.current_school_id', true), '') = '',
                    false
                );
            \$\$;
        ");

        DB::statement("
            CREATE OR REPLACE FUNCTION public.simmaci_is_public_ppdb_context()
            RETURNS boolean
            LANGUAGE sql
            STABLE
            AS \$\$
                SELECT COALESCE(
                    current_setting('app.tenant_mode', true) = 'public_ppdb'
                    AND COALESCE(current_setting('app.current_school_id', true), '') = '',
                    false
                );
            \$\$;
        ");

        DB::statement("
            CREATE OR REPLACE FUNCTION public.simmaci_is_auth_audit_context()
            RETURNS boolean
            LANGUAGE sql
            STABLE
            AS \$\$
                SELECT COALESCE(
                    current_setting('app.tenant_mode', true) = 'auth_audit'
                    AND COALESCE(current_setting('app.current_school_id', true), '') = '',
                    false
                );
            \$\$;
        ");

        // 2. SECURITY DEFINER boolean-only global identity check for NIM & NUPTK conflicts.
        //    Works under FORCE ROW LEVEL SECURITY even for non-superuser NOBYPASSRLS roles
        //    without exposing any cross-tenant PII and without relying on NULL bypass.
        DB::statement("
            CREATE OR REPLACE FUNCTION public.teacher_identifier_exists(
                p_column text,
                p_value text,
                p_exclude_id bigint DEFAULT NULL
            )
            RETURNS boolean
            LANGUAGE plpgsql
            VOLATILE
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS \$\$
            DECLARE
                v_prev_mode text;
                v_prev_school text;
                v_exists boolean := false;
            BEGIN
                IF p_value IS NULL OR BTRIM(p_value) = '' THEN
                    RETURN false;
                END IF;

                v_prev_mode := current_setting('app.tenant_mode', true);
                v_prev_school := current_setting('app.current_school_id', true);

                BEGIN
                    PERFORM set_config('app.tenant_mode', 'privileged', false);
                    PERFORM set_config('app.current_school_id', '', false);

                    IF p_column = 'nomor_induk_maarif' THEN
                        SELECT EXISTS (
                            SELECT 1
                            FROM public.teachers
                            WHERE nomor_induk_maarif = p_value
                              AND deleted_at IS NULL
                              AND (p_exclude_id IS NULL OR id <> p_exclude_id)
                        ) INTO v_exists;
                    ELSIF p_column = 'nuptk' THEN
                        SELECT EXISTS (
                            SELECT 1
                            FROM public.teachers
                            WHERE nuptk = p_value
                              AND deleted_at IS NULL
                              AND (p_exclude_id IS NULL OR id <> p_exclude_id)
                        ) INTO v_exists;
                    ELSE
                        RAISE EXCEPTION 'Unsupported identifier column: %', p_column;
                    END IF;
                EXCEPTION WHEN OTHERS THEN
                    IF v_prev_mode IS NULL THEN
                        RESET app.tenant_mode;
                    ELSE
                        PERFORM set_config('app.tenant_mode', v_prev_mode, false);
                    END IF;
                    IF v_prev_school IS NULL THEN
                        RESET app.current_school_id;
                    ELSE
                        PERFORM set_config('app.current_school_id', v_prev_school, false);
                    END IF;
                    RAISE;
                END;

                IF v_prev_mode IS NULL THEN
                    RESET app.tenant_mode;
                ELSE
                    PERFORM set_config('app.tenant_mode', v_prev_mode, false);
                END IF;
                IF v_prev_school IS NULL THEN
                    RESET app.current_school_id;
                ELSE
                    PERFORM set_config('app.current_school_id', v_prev_school, false);
                END IF;

                RETURN v_exists;
            END;
            \$\$;
        ");

        // 3. Drop ALL pre-existing policies on the 7 RLS tables dynamically so no legacy
        //    permissive/fail-open policy can survive and OR-bypass our fail-closed rules.
        DB::statement("
            DO \$\$
            DECLARE
                r record;
            BEGIN
                FOR r IN
                    SELECT tablename, policyname
                    FROM pg_policies
                    WHERE schemaname = 'public'
                      AND tablename IN (
                          'schools', 'teachers', 'students', 'sk_documents',
                          'activity_logs', 'ppdb_periods', 'ppdb_registrations'
                      )
                LOOP
                    EXECUTE format('DROP POLICY IF EXISTS %I ON public.%I', r.policyname, r.tablename);
                END LOOP;
            END
            \$\$;
        ");

        // 4. Enable AND FORCE Row-Level Security on all 7 tables.
        foreach (self::RLS_TABLES as $table) {
            DB::statement("ALTER TABLE public.{$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE public.{$table} FORCE ROW LEVEL SECURITY");
        }

        // 5. Explicit Fail-Closed Policies (USING + WITH CHECK per command)

        // 5a. ppdb_periods:
        // - Global periods (school_id IS NULL) are readable by valid tenants & public PPDB,
        //   NEVER readable by missing/orphan/invalid context, and ONLY writable by privileged super admins.
        // - Tenant periods are strictly isolated and protected against tenant reassignment.
        DB::statement("
            CREATE POLICY p03_ppdb_periods_select ON public.ppdb_periods
            FOR SELECT
            USING (
                public.simmaci_is_privileged_context()
                OR (
                    school_id IS NULL
                    AND (
                        public.simmaci_current_tenant_id() IS NOT NULL
                        OR public.simmaci_is_public_ppdb_context()
                    )
                )
                OR (school_id IS NOT NULL AND school_id = public.simmaci_current_tenant_id())
                OR (public.simmaci_is_public_ppdb_context() AND is_active = true)
            )
        ");
        DB::statement("
            CREATE POLICY p03_ppdb_periods_insert ON public.ppdb_periods
            FOR INSERT
            WITH CHECK (
                public.simmaci_is_privileged_context()
                OR (school_id IS NOT NULL AND school_id = public.simmaci_current_tenant_id())
            )
        ");
        DB::statement("
            CREATE POLICY p03_ppdb_periods_update ON public.ppdb_periods
            FOR UPDATE
            USING (
                public.simmaci_is_privileged_context()
                OR (school_id IS NOT NULL AND school_id = public.simmaci_current_tenant_id())
            )
            WITH CHECK (
                public.simmaci_is_privileged_context()
                OR (school_id IS NOT NULL AND school_id = public.simmaci_current_tenant_id())
            )
        ");
        DB::statement("
            CREATE POLICY p03_ppdb_periods_delete ON public.ppdb_periods
            FOR DELETE
            USING (
                public.simmaci_is_privileged_context()
                OR (school_id IS NOT NULL AND school_id = public.simmaci_current_tenant_id())
            )
        ");

        // 5b. ppdb_registrations:
        // - Strict tenant isolation for all CRUD; public PPDB context may only SELECT (status check) and INSERT.
        DB::statement("
            CREATE POLICY p03_ppdb_registrations_select ON public.ppdb_registrations
            FOR SELECT
            USING (
                public.simmaci_is_privileged_context()
                OR (school_id IS NOT NULL AND school_id = public.simmaci_current_tenant_id())
                OR public.simmaci_is_public_ppdb_context()
            )
        ");
        DB::statement("
            CREATE POLICY p03_ppdb_registrations_insert ON public.ppdb_registrations
            FOR INSERT
            WITH CHECK (
                public.simmaci_is_privileged_context()
                OR (school_id IS NOT NULL AND school_id = public.simmaci_current_tenant_id())
                OR (public.simmaci_is_public_ppdb_context() AND school_id IS NOT NULL)
            )
        ");
        DB::statement("
            CREATE POLICY p03_ppdb_registrations_update ON public.ppdb_registrations
            FOR UPDATE
            USING (
                public.simmaci_is_privileged_context()
                OR (school_id IS NOT NULL AND school_id = public.simmaci_current_tenant_id())
            )
            WITH CHECK (
                public.simmaci_is_privileged_context()
                OR (school_id IS NOT NULL AND school_id = public.simmaci_current_tenant_id())
            )
        ");
        DB::statement("
            CREATE POLICY p03_ppdb_registrations_delete ON public.ppdb_registrations
            FOR DELETE
            USING (
                public.simmaci_is_privileged_context()
                OR (school_id IS NOT NULL AND school_id = public.simmaci_current_tenant_id())
            )
        ");

        // 5c. Core tenant tables: teachers, students, sk_documents
        foreach (['teachers', 'students', 'sk_documents'] as $table) {
            DB::statement("
                CREATE POLICY p03_{$table}_select ON public.{$table}
                FOR SELECT
                USING (
                    public.simmaci_is_privileged_context()
                    OR (school_id IS NOT NULL AND school_id = public.simmaci_current_tenant_id())
                    OR public.simmaci_is_public_read_context()
                )
            ");
            DB::statement("
                CREATE POLICY p03_{$table}_insert ON public.{$table}
                FOR INSERT
                WITH CHECK (
                    public.simmaci_is_privileged_context()
                    OR (school_id IS NOT NULL AND school_id = public.simmaci_current_tenant_id())
                )
            ");
            DB::statement("
                CREATE POLICY p03_{$table}_update ON public.{$table}
                FOR UPDATE
                USING (
                    public.simmaci_is_privileged_context()
                    OR (school_id IS NOT NULL AND school_id = public.simmaci_current_tenant_id())
                )
                WITH CHECK (
                    public.simmaci_is_privileged_context()
                    OR (school_id IS NOT NULL AND school_id = public.simmaci_current_tenant_id())
                )
            ");
            DB::statement("
                CREATE POLICY p03_{$table}_delete ON public.{$table}
                FOR DELETE
                USING (
                    public.simmaci_is_privileged_context()
                    OR (school_id IS NOT NULL AND school_id = public.simmaci_current_tenant_id())
                )
            ");
        }

        // 5d. schools: operators read/update own school only; public read/ppdb/auth_audit SELECT only
        DB::statement("
            CREATE POLICY p03_schools_select ON public.schools
            FOR SELECT
            USING (
                public.simmaci_is_privileged_context()
                OR id = public.simmaci_current_tenant_id()
                OR public.simmaci_is_public_read_context()
                OR public.simmaci_is_public_ppdb_context()
                OR public.simmaci_is_auth_audit_context()
            )
        ");
        DB::statement("
            CREATE POLICY p03_schools_insert ON public.schools
            FOR INSERT
            WITH CHECK (public.simmaci_is_privileged_context())
        ");
        DB::statement("
            CREATE POLICY p03_schools_update ON public.schools
            FOR UPDATE
            USING (
                public.simmaci_is_privileged_context()
                OR id = public.simmaci_current_tenant_id()
            )
            WITH CHECK (
                public.simmaci_is_privileged_context()
                OR id = public.simmaci_current_tenant_id()
            )
        ");
        DB::statement("
            CREATE POLICY p03_schools_delete ON public.schools
            FOR DELETE
            USING (public.simmaci_is_privileged_context())
        ");

        // 5e. activity_logs: strict tenant isolation; auth_audit mode allows INSERT only
        DB::statement("
            CREATE POLICY p03_activity_logs_select ON public.activity_logs
            FOR SELECT
            USING (
                public.simmaci_is_privileged_context()
                OR (school_id IS NOT NULL AND school_id = public.simmaci_current_tenant_id())
            )
        ");
        DB::statement("
            CREATE POLICY p03_activity_logs_insert ON public.activity_logs
            FOR INSERT
            WITH CHECK (
                public.simmaci_is_privileged_context()
                OR (school_id IS NOT NULL AND school_id = public.simmaci_current_tenant_id())
                OR public.simmaci_is_auth_audit_context()
            )
        ");
        DB::statement("
            CREATE POLICY p03_activity_logs_update ON public.activity_logs
            FOR UPDATE
            USING (
                public.simmaci_is_privileged_context()
                OR (school_id IS NOT NULL AND school_id = public.simmaci_current_tenant_id())
            )
            WITH CHECK (
                public.simmaci_is_privileged_context()
                OR (school_id IS NOT NULL AND school_id = public.simmaci_current_tenant_id())
            )
        ");
        DB::statement("
            CREATE POLICY p03_activity_logs_delete ON public.activity_logs
            FOR DELETE
            USING (
                public.simmaci_is_privileged_context()
                OR (school_id IS NOT NULL AND school_id = public.simmaci_current_tenant_id())
            )
        ");

        // 6. Grant least-privilege runtime permissions to `simmaci_app` if provisioned on this server.
        DB::statement("
            DO \$\$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'simmaci_app') THEN
                    GRANT USAGE ON SCHEMA public TO simmaci_app;
                    GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO simmaci_app;
                    GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO simmaci_app;
                    GRANT EXECUTE ON FUNCTION public.simmaci_current_tenant_id() TO simmaci_app;
                    GRANT EXECUTE ON FUNCTION public.simmaci_is_privileged_context() TO simmaci_app;
                    GRANT EXECUTE ON FUNCTION public.simmaci_is_public_read_context() TO simmaci_app;
                    GRANT EXECUTE ON FUNCTION public.simmaci_is_public_ppdb_context() TO simmaci_app;
                    GRANT EXECUTE ON FUNCTION public.simmaci_is_auth_audit_context() TO simmaci_app;
                    GRANT EXECUTE ON FUNCTION public.teacher_identifier_exists(text, text, bigint) TO simmaci_app;
                    ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO simmaci_app;
                    ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO simmaci_app;
                END IF;
            END
            \$\$;
        ");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Remove P0.3 policies and NO FORCE RLS, restoring pre-P0.3 policy state cleanly without touching data.
        DB::statement("
            DO \$\$
            DECLARE
                r record;
            BEGIN
                FOR r IN
                    SELECT tablename, policyname
                    FROM pg_policies
                    WHERE schemaname = 'public'
                      AND tablename IN (
                          'schools', 'teachers', 'students', 'sk_documents',
                          'activity_logs', 'ppdb_periods', 'ppdb_registrations'
                      )
                LOOP
                    EXECUTE format('DROP POLICY IF EXISTS %I ON public.%I', r.policyname, r.tablename);
                END LOOP;
            END
            \$\$;
        ");

        foreach (self::RLS_TABLES as $table) {
            DB::statement("ALTER TABLE public.{$table} NO FORCE ROW LEVEL SECURITY");
        }

        // Restore prior policies
        foreach (['teachers', 'students', 'sk_documents'] as $table) {
            DB::statement("
                CREATE POLICY tenant_isolation_{$table} ON public.{$table}
                USING (
                    current_setting('app.current_school_id', true) IS NULL
                    OR school_id = (NULLIF(current_setting('app.current_school_id', true), '')::bigint)
                )
            ");
        }

        DB::statement("
            CREATE POLICY tenant_isolation_schools ON public.schools
            USING (
                current_setting('app.current_school_id', true) IS NULL
                OR current_setting('app.current_school_id', true) = ''
                OR id = (NULLIF(current_setting('app.current_school_id', true), '')::bigint)
            )
        ");

        DB::statement("
            CREATE POLICY tenant_isolation_activity_logs ON public.activity_logs
            USING (
                current_setting('app.current_school_id', true) IS NULL
                OR current_setting('app.current_school_id', true) = ''
                OR school_id = (NULLIF(current_setting('app.current_school_id', true), '')::bigint)
            )
        ");

        DB::statement("
            CREATE POLICY tenant_isolation_ppdb_periods ON public.ppdb_periods
            USING (
                current_setting('app.current_school_id', true) IS NULL
                OR current_setting('app.current_school_id', true) = ''
                OR school_id IS NULL
                OR school_id = (NULLIF(current_setting('app.current_school_id', true), '')::bigint)
            )
        ");

        DB::statement("
            CREATE POLICY tenant_isolation_ppdb_registrations ON public.ppdb_registrations
            USING (
                current_setting('app.current_school_id', true) IS NULL
                OR current_setting('app.current_school_id', true) = ''
                OR school_id = (NULLIF(current_setting('app.current_school_id', true), '')::bigint)
            )
        ");

        DB::statement('DROP FUNCTION IF EXISTS public.teacher_identifier_exists(text, text, bigint)');
        DB::statement('DROP FUNCTION IF EXISTS public.simmaci_is_auth_audit_context()');
        DB::statement('DROP FUNCTION IF EXISTS public.simmaci_is_public_ppdb_context()');
        DB::statement('DROP FUNCTION IF EXISTS public.simmaci_is_public_read_context()');
        DB::statement('DROP FUNCTION IF EXISTS public.simmaci_is_privileged_context()');
        DB::statement('DROP FUNCTION IF EXISTS public.simmaci_current_tenant_id()');
    }
};
