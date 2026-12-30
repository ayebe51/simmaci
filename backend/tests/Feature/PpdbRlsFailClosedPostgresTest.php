<?php

namespace Tests\Feature;

use App\Services\RlsContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Full PostgreSQL 16 Fail-Closed RLS Matrix Verification (Subfase P0.3 — DEC-03 Opsi A).
 *
 * Executes directly against a real PostgreSQL 16 engine using a dedicated
 * NOSUPERUSER NOBYPASSRLS role (`simmaci_p03_test_app`) with FORCE ROW LEVEL SECURITY.
 */
class PpdbRlsFailClosedPostgresTest extends TestCase
{
    private const APP_ROLE = 'simmaci_p03_test_app';
    private const APP_CONN = 'pgsql_rls_nonsuper_test';

    private int $schoolAId = 0;
    private int $schoolBId = 0;
    private int $globalPeriodId = 0;
    private int $periodAId = 0;
    private int $periodBId = 0;
    private int $regAId = 0;
    private int $regBId = 0;
    private int $teacherAId = 0;
    private int $teacherBId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('P0.3 Fail-Closed RLS Matrix requires an active PostgreSQL 16 connection.');
        }

        $this->provisionNonSuperuserRoleAndSeed();
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            try {
                DB::purge(self::APP_CONN);
            } catch (\Throwable) {
            }

            // Clean up seeded test rows using superuser/owner default connection
            RlsContext::runAsPrivileged(function (): void {
                if ($this->regAId || $this->regBId) {
                    DB::table('ppdb_registrations')->whereIn('id', array_filter([$this->regAId, $this->regBId]))->delete();
                }
                if ($this->globalPeriodId || $this->periodAId || $this->periodBId) {
                    DB::table('ppdb_periods')->whereIn('id', array_filter([$this->globalPeriodId, $this->periodAId, $this->periodBId]))->delete();
                }
                if ($this->teacherAId || $this->teacherBId) {
                    DB::table('teachers')->whereIn('id', array_filter([$this->teacherAId, $this->teacherBId]))->delete();
                }
                if ($this->schoolAId || $this->schoolBId) {
                    DB::table('schools')->whereIn('id', array_filter([$this->schoolAId, $this->schoolBId]))->delete();
                }
            });
        }

        parent::tearDown();
    }

    private function provisionNonSuperuserRoleAndSeed(): void
    {
        $appPass = 'p03_ephemeral_nonsuper_pass_2026';

        DB::statement("
            DO \$\$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '" . self::APP_ROLE . "') THEN
                    CREATE ROLE " . self::APP_ROLE . " LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE PASSWORD '{$appPass}';
                ELSE
                    ALTER ROLE " . self::APP_ROLE . " LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE PASSWORD '{$appPass}';
                END IF;
            END
            \$\$;
        ");

        DB::statement('GRANT USAGE ON SCHEMA public TO ' . self::APP_ROLE);
        DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO ' . self::APP_ROLE);
        DB::statement('GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO ' . self::APP_ROLE);
        DB::statement('GRANT EXECUTE ON FUNCTION public.simmaci_current_tenant_id() TO ' . self::APP_ROLE);
        DB::statement('GRANT EXECUTE ON FUNCTION public.simmaci_is_privileged_context() TO ' . self::APP_ROLE);
        DB::statement('GRANT EXECUTE ON FUNCTION public.simmaci_is_public_read_context() TO ' . self::APP_ROLE);
        DB::statement('GRANT EXECUTE ON FUNCTION public.simmaci_is_public_ppdb_context() TO ' . self::APP_ROLE);
        DB::statement('GRANT EXECUTE ON FUNCTION public.simmaci_is_auth_audit_context() TO ' . self::APP_ROLE);
        DB::statement('GRANT EXECUTE ON FUNCTION public.teacher_identifier_exists(text, text, bigint) TO ' . self::APP_ROLE);

        $baseCfg = config('database.connections.pgsql');
        $baseCfg['username'] = self::APP_ROLE;
        $baseCfg['password'] = $appPass;
        config(['database.connections.' . self::APP_CONN => $baseCfg]);
        DB::purge(self::APP_CONN);

        // Seed fixture data under privileged context
        RlsContext::runAsPrivileged(function (): void {
            $now = now();
            $this->schoolAId = DB::table('schools')->insertGetId([
                'nama' => 'MI Ma\'arif RLS Tenant A ' . uniqid(),
                'nsm' => '11123301' . random_int(1000, 9999),
                'npsn' => (string) random_int(20300001, 20399999),
                'jenjang' => 'MI',
                'kecamatan' => 'Cilacap Tengah',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->schoolBId = DB::table('schools')->insertGetId([
                'nama' => 'MI Ma\'arif RLS Tenant B ' . uniqid(),
                'nsm' => '11123302' . random_int(1000, 9999),
                'npsn' => (string) random_int(20400001, 20499999),
                'jenjang' => 'MI',
                'kecamatan' => 'Majenang',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->globalPeriodId = DB::table('ppdb_periods')->insertGetId([
                'school_id' => null,
                'academic_year' => '2026/2027',
                'wave_name' => 'Gelombang Global P03',
                'start_date' => '2026-01-01',
                'end_date' => '2026-12-31',
                'quota' => 100,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->periodAId = DB::table('ppdb_periods')->insertGetId([
                'school_id' => $this->schoolAId,
                'academic_year' => '2026/2027',
                'wave_name' => 'Gelombang Tenant A',
                'start_date' => '2026-01-01',
                'end_date' => '2026-12-31',
                'quota' => 50,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->periodBId = DB::table('ppdb_periods')->insertGetId([
                'school_id' => $this->schoolBId,
                'academic_year' => '2026/2027',
                'wave_name' => 'Gelombang Tenant B',
                'start_date' => '2026-01-01',
                'end_date' => '2026-12-31',
                'quota' => 50,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->regAId = DB::table('ppdb_registrations')->insertGetId(
                $this->ppdbRegistrationRow($this->schoolAId, $this->periodAId, 'PPDB-P03-A-', '3301010101010001', 'Siswa Tenant A', 'L')
            );

            $this->regBId = DB::table('ppdb_registrations')->insertGetId(
                $this->ppdbRegistrationRow($this->schoolBId, $this->periodBId, 'PPDB-P03-B-', '3301010101010002', 'Siswa Tenant B', 'P')
            );

            $this->teacherAId = DB::table('teachers')->insertGetId([
                'school_id' => $this->schoolAId,
                'nama' => 'Guru Tenant A',
                'nomor_induk_maarif' => '990100001',
                'nuptk' => '1122334455667701',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->teacherBId = DB::table('teachers')->insertGetId([
                'school_id' => $this->schoolBId,
                'nama' => 'Guru Tenant B',
                'nomor_induk_maarif' => '990100002',
                'nuptk' => '1122334455667702',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    private function ppdbRegistrationRow(
        int $schoolId,
        int $periodId,
        string $prefix,
        string $nik,
        string $nama,
        string $gender = 'L'
    ): array {
        $now = now();

        return [
            'registration_number' => $prefix . uniqid(),
            'school_id' => $schoolId,
            'period_id' => $periodId,
            'track' => 'reguler',
            'nik' => $nik,
            'nama_lengkap' => $nama,
            'jenis_kelamin' => $gender,
            'tempat_lahir' => 'Cilacap',
            'tanggal_lahir' => '2014-05-10',
            'asal_sekolah' => 'TK Ma\'arif 01',
            'no_whatsapp' => '081234567890',
            'alamat' => 'Jl. Pendidikan No. 1',
            'kecamatan' => 'Cilacap Tengah',
            'kelurahan' => 'Sidanegara',
            'status' => 'submitted',
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    private function appDb(): \Illuminate\Database\ConnectionInterface
    {
        return DB::connection(self::APP_CONN);
    }

    private function assertRlsDenied(callable $fn, string $message): void
    {
        try {
            $fn();
            $this->fail($message);
        } catch (QueryException $e) {
            $sqlState = $e->errorInfo[0] ?? (string) $e->getCode();
            $this->assertSame('42501', $sqlState, "Expected PostgreSQL RLS violation 42501, got {$sqlState}: {$e->getMessage()}");
        }
    }

    #[Test]
    public function non_superuser_role_has_nobypassrls_and_all_7_tables_have_force_rls(): void
    {
        $role = $this->appDb()->selectOne("SELECT rolsuper, rolbypassrls FROM pg_roles WHERE rolname = ?", [self::APP_ROLE]);
        $this->assertFalse((bool) $role->rolsuper);
        $this->assertFalse((bool) $role->rolbypassrls);

        $tables = ['schools', 'teachers', 'students', 'sk_documents', 'activity_logs', 'ppdb_periods', 'ppdb_registrations'];
        foreach ($tables as $tbl) {
            $meta = $this->appDb()->selectOne("
                SELECT c.relrowsecurity, c.relforcerowsecurity
                FROM pg_class c
                JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = 'public' AND c.relname = ?
            ", [$tbl]);

            $this->assertTrue((bool) $meta->relrowsecurity, "Table {$tbl} must have ENABLE ROW LEVEL SECURITY");
            $this->assertTrue((bool) $meta->relforcerowsecurity, "Table {$tbl} must have FORCE ROW LEVEL SECURITY");
        }
    }

    #[Test]
    public function missing_invalid_and_orphan_contexts_fail_closed_without_crash(): void
    {
        $contexts = [
            'missing_null' => fn () => RlsContext::clear(self::APP_CONN),
            'orphan_operator' => fn () => RlsContext::setOrphanOperator(self::APP_CONN),
            'invalid_alpha' => fn () => $this->appDb()->select("SELECT set_config('app.tenant_mode', 'tenant', false), set_config('app.current_school_id', 'abc', false)"),
            'invalid_negative' => fn () => $this->appDb()->select("SELECT set_config('app.tenant_mode', 'tenant', false), set_config('app.current_school_id', '-5', false)"),
            'invalid_zero' => fn () => $this->appDb()->select("SELECT set_config('app.tenant_mode', 'tenant', false), set_config('app.current_school_id', '0', false)"),
            'unknown_mode' => fn () => $this->appDb()->select("SELECT set_config('app.tenant_mode', 'root', false), set_config('app.current_school_id', ?, false)", [(string) $this->schoolAId]),
        ];

        foreach ($contexts as $label => $applyContext) {
            $applyContext();

            $this->assertSame(0, $this->appDb()->table('ppdb_periods')->count(), "{$label}: ppdb_periods must return 0 rows");
            $this->assertSame(0, $this->appDb()->table('ppdb_registrations')->count(), "{$label}: ppdb_registrations must return 0 rows");
            $this->assertSame(0, $this->appDb()->table('teachers')->count(), "{$label}: teachers must return 0 rows");
            $this->assertSame(0, $this->appDb()->table('schools')->count(), "{$label}: schools must return 0 rows");

            $this->assertRlsDenied(
                fn () => $this->appDb()->table('ppdb_periods')->insert([
                    'school_id' => $this->schoolAId,
                    'academic_year' => '2026/2027',
                    'wave_name' => 'Unauthorized',
                    'start_date' => '2026-01-01',
                    'end_date' => '2026-12-31',
                    'quota' => 10,
                ]),
                "{$label}: INSERT into ppdb_periods must be denied"
            );

            $this->assertRlsDenied(
                fn () => $this->appDb()->table('ppdb_registrations')->insert(
                    $this->ppdbRegistrationRow($this->schoolAId, $this->periodAId, 'PPDB-FAIL-', '3301999999999999', 'Blocked', 'L')
                ),
                "{$label}: INSERT into ppdb_registrations must be denied"
            );
        }
    }

    #[Test]
    public function valid_tenant_operator_can_read_global_ppdb_period_but_cannot_mutate_global_or_other_tenant(): void
    {
        RlsContext::setTenant($this->schoolAId, self::APP_CONN);

        // SELECT: sees Global + Tenant A, NEVER Tenant B
        $visiblePeriodIds = $this->appDb()->table('ppdb_periods')
            ->whereIn('id', [$this->globalPeriodId, $this->periodAId, $this->periodBId])
            ->pluck('id')
            ->all();
        sort($visiblePeriodIds);
        $expected = [$this->globalPeriodId, $this->periodAId];
        sort($expected);
        $this->assertSame($expected, $visiblePeriodIds);

        // INSERT own tenant period -> ALLOWED
        $newId = $this->appDb()->table('ppdb_periods')->insertGetId([
            'school_id' => $this->schoolAId,
            'academic_year' => '2026/2027',
            'wave_name' => 'Gelombang A Baru',
            'start_date' => '2026-02-01',
            'end_date' => '2026-03-01',
            'quota' => 25,
        ]);
        $this->assertGreaterThan(0, $newId);

        // INSERT global period (school_id = NULL) -> DENIED (42501)
        $this->assertRlsDenied(
            fn () => $this->appDb()->table('ppdb_periods')->insert([
                'school_id' => null,
                'academic_year' => '2026/2027',
                'wave_name' => 'Illegal Global By Operator',
                'start_date' => '2026-02-01',
                'end_date' => '2026-03-01',
                'quota' => 25,
            ]),
            'Operator must NOT be able to insert global ppdb_periods (school_id IS NULL)'
        );

        // INSERT Tenant B period -> DENIED (42501)
        $this->assertRlsDenied(
            fn () => $this->appDb()->table('ppdb_periods')->insert([
                'school_id' => $this->schoolBId,
                'academic_year' => '2026/2027',
                'wave_name' => 'Illegal Cross Tenant',
                'start_date' => '2026-02-01',
                'end_date' => '2026-03-01',
                'quota' => 25,
            ]),
            'Operator A must NOT be able to insert Tenant B ppdb_periods'
        );

        // UPDATE global period or Tenant B period -> 0 rows affected
        $this->assertSame(0, $this->appDb()->table('ppdb_periods')->where('id', $this->globalPeriodId)->update(['quota' => 999]));
        $this->assertSame(0, $this->appDb()->table('ppdb_periods')->where('id', $this->periodBId)->update(['quota' => 999]));

        // UPDATE own period with tenant reassignment (A -> B or A -> NULL) -> DENIED (42501)
        $this->assertRlsDenied(
            fn () => $this->appDb()->table('ppdb_periods')->where('id', $newId)->update(['school_id' => $this->schoolBId]),
            'Operator A must NOT be able to reassign ppdb_periods to Tenant B'
        );
        $this->assertRlsDenied(
            fn () => $this->appDb()->table('ppdb_periods')->where('id', $newId)->update(['school_id' => null]),
            'Operator A must NOT be able to promote ppdb_periods to global (NULL)'
        );

        // DELETE global or Tenant B period -> 0 rows affected; DELETE own -> 1 row affected
        $this->assertSame(0, $this->appDb()->table('ppdb_periods')->where('id', $this->globalPeriodId)->delete());
        $this->assertSame(0, $this->appDb()->table('ppdb_periods')->where('id', $this->periodBId)->delete());
        $this->assertSame(1, $this->appDb()->table('ppdb_periods')->where('id', $newId)->delete());
    }

    #[Test]
    public function ppdb_registrations_strict_tenant_isolation_and_anti_reassignment(): void
    {
        RlsContext::setTenant($this->schoolAId, self::APP_CONN);

        $visibleRegIds = $this->appDb()->table('ppdb_registrations')
            ->whereIn('id', [$this->regAId, $this->regBId])
            ->pluck('id')
            ->all();
        $this->assertSame([$this->regAId], $visibleRegIds);

        // Cross-tenant INSERT -> DENIED
        $this->assertRlsDenied(
            fn () => $this->appDb()->table('ppdb_registrations')->insert(
                $this->ppdbRegistrationRow($this->schoolBId, $this->periodBId, 'PPDB-CROSS-', '3301010101010099', 'Cross Tenant', 'L')
            ),
            'Operator A must NOT insert ppdb_registrations for Tenant B'
        );

        // Cross-tenant UPDATE/DELETE -> 0 rows affected
        $this->assertSame(0, $this->appDb()->table('ppdb_registrations')->where('id', $this->regBId)->update(['status' => 'accepted']));
        $this->assertSame(0, $this->appDb()->table('ppdb_registrations')->where('id', $this->regBId)->delete());

        // Tenant reassignment A -> B -> DENIED (42501)
        $this->assertRlsDenied(
            fn () => $this->appDb()->table('ppdb_registrations')->where('id', $this->regAId)->update(['school_id' => $this->schoolBId]),
            'Operator A must NOT reassign ppdb_registrations to Tenant B'
        );

        // Own tenant UPDATE -> ALLOWED
        $this->assertSame(1, $this->appDb()->table('ppdb_registrations')->where('id', $this->regAId)->update(['status' => 'verified']));
    }

    #[Test]
    public function public_ppdb_context_can_insert_registration_but_cannot_update_delete_or_read_teachers(): void
    {
        RlsContext::setPublicPpdb(self::APP_CONN);

        // Can read global period & insert registration
        $this->assertGreaterThanOrEqual(1, $this->appDb()->table('ppdb_periods')->where('id', $this->globalPeriodId)->count());
        $insertedId = $this->appDb()->table('ppdb_registrations')->insertGetId(
            $this->ppdbRegistrationRow($this->schoolAId, $this->globalPeriodId, 'PPDB-PUB-', '3301010101010088', 'Pendaftar Publik', 'P')
        );
        $this->assertGreaterThan(0, $insertedId);

        // Cannot UPDATE or DELETE registrations, and CANNOT read teachers/students/sk_documents
        $this->assertSame(0, $this->appDb()->table('ppdb_registrations')->where('id', $insertedId)->update(['status' => 'accepted']));
        $this->assertSame(0, $this->appDb()->table('ppdb_registrations')->where('id', $insertedId)->delete());
        $this->assertSame(0, $this->appDb()->table('teachers')->count());

        // Cleanup inserted row via privileged context
        RlsContext::runAsPrivileged(
            fn () => $this->appDb()->table('ppdb_registrations')->where('id', $insertedId)->delete(),
            self::APP_CONN
        );
    }

    #[Test]
    public function super_admin_privileged_context_has_full_access_and_security_definer_detects_cross_tenant_nim_nuptk(): void
    {
        // 1. Under Tenant A, teachers table hides Tenant B, yet SECURITY DEFINER detects cross-tenant NIM & NUPTK
        RlsContext::setTenant($this->schoolAId, self::APP_CONN);
        $visibleTeachers = $this->appDb()->table('teachers')->whereIn('id', [$this->teacherAId, $this->teacherBId])->pluck('id')->all();
        $this->assertSame([$this->teacherAId], $visibleTeachers);

        $nimConflict = $this->appDb()->selectOne("SELECT public.teacher_identifier_exists('nomor_induk_maarif', '990100002', NULL) AS found");
        $nuptkConflict = $this->appDb()->selectOne("SELECT public.teacher_identifier_exists('nuptk', '1122334455667702', NULL) AS found");
        $noConflict = $this->appDb()->selectOne("SELECT public.teacher_identifier_exists('nomor_induk_maarif', '990199999', NULL) AS found");

        $this->assertTrue((bool) $nimConflict->found);
        $this->assertTrue((bool) $nuptkConflict->found);
        $this->assertFalse((bool) $noConflict->found);

        // Verify caller tenant context was strictly preserved after SECURITY DEFINER returned
        $afterVisible = $this->appDb()->table('teachers')->whereIn('id', [$this->teacherAId, $this->teacherBId])->pluck('id')->all();
        $this->assertSame([$this->teacherAId], $afterVisible);

        // 2. Privileged super admin context can manage global periods and both tenants
        RlsContext::setPrivileged(self::APP_CONN);
        $this->assertSame(3, $this->appDb()->table('ppdb_periods')->whereIn('id', [$this->globalPeriodId, $this->periodAId, $this->periodBId])->count());
        $this->assertSame(2, $this->appDb()->table('ppdb_registrations')->whereIn('id', [$this->regAId, $this->regBId])->count());
        $this->assertSame(1, $this->appDb()->table('ppdb_periods')->where('id', $this->globalPeriodId)->update(['quota' => 150]));
    }

    #[Test]
    public function http_public_auth_and_tenant_endpoints_work_under_nonsuperuser_force_rls(): void
    {
        // Create test operator A under owner connection before switching runtime connection to NOSUPERUSER role
        $operatorEmail = 'op-p03-' . uniqid() . '@example.test';
        $operatorId = RlsContext::runAsPrivileged(function () use ($operatorEmail): int {
            return DB::table('users')->insertGetId([
                'name' => 'Operator P03 Tenant A',
                'email' => $operatorEmail,
                'password' => bcrypt('SecretPass123!'),
                'role' => 'operator',
                'school_id' => $this->schoolAId,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $originalUser = config('database.connections.pgsql.username');
        $originalPass = config('database.connections.pgsql.password');

        try {
            // Switch Laravel default pgsql connection to NOSUPERUSER NOBYPASSRLS role
            config([
                'database.connections.pgsql.username' => self::APP_ROLE,
                'database.connections.pgsql.password' => 'p03_ephemeral_nonsuper_pass_2026',
            ]);
            DB::purge('pgsql');

            // 1. Auth login (writes activity_logs via rls_context:auth_audit)
            $loginResp = $this->postJson('/api/auth/login', [
                'email' => $operatorEmail,
                'password' => 'SecretPass123!',
            ]);
            $loginResp->assertStatus(200);
            $token = $loginResp->json('data.token');
            $this->assertNotEmpty($token);

            // 2. Public PPDB schools & portal stats & teacher verify
            $this->getJson('/api/ppdb/schools')->assertStatus(200);
            $this->getJson('/api/public/portal/stats')->assertStatus(200);
            $this->getJson('/api/verify/teacher/990100002')->assertStatus(200);

            // 3. Authenticated Operator A PPDB periods -> sees global + A, NOT B
            $periodsResp = $this->withHeader('Authorization', 'Bearer ' . $token)
                ->getJson('/api/ppdb/periods');
            $periodsResp->assertStatus(200);
            $returnedIds = collect($periodsResp->json('data.items'))->pluck('id')->all();
            $this->assertContains($this->globalPeriodId, $returnedIds);
            $this->assertContains($this->periodAId, $returnedIds);
            $this->assertNotContains($this->periodBId, $returnedIds);

            // 4. Authenticated Operator A teacher import commit with Tenant B's NIM -> HTTP 422 via SECURITY DEFINER
            $commitResp = $this->withHeader('Authorization', 'Bearer ' . $token)
                ->postJson('/api/teachers/import/commit', [
                    'teachers' => [
                        [
                            'action' => 'INSERT',
                            'payload' => [
                                'nama' => 'Guru Bentrok NIM',
                                'nomor_induk_maarif' => '990100002',
                                'tanggal_lahir' => '11 Agustus 1990',
                                'tmt' => '01 Juli 2020',
                            ],
                        ],
                    ],
                ]);
            $commitResp->assertStatus(422);
        } finally {
            config([
                'database.connections.pgsql.username' => $originalUser,
                'database.connections.pgsql.password' => $originalPass,
            ]);
            DB::purge('pgsql');

            RlsContext::runAsPrivileged(function () use ($operatorId): void {
                DB::table('personal_access_tokens')->where('tokenable_id', $operatorId)->delete();
                DB::table('activity_logs')->where('causer_id', $operatorId)->delete();
                DB::table('users')->where('id', $operatorId)->delete();
            });
        }
    }
}
