<?php

namespace Tests\Unit\Services;

use App\Models\User;
use App\Services\RlsContext;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RlsContextTest extends TestCase
{
    #[Test]
    public function user_has_global_tenant_access_matches_super_admin_and_admin_yayasan(): void
    {
        $superAdmin = new User(['role' => 'super_admin']);
        $adminYayasan = new User(['role' => 'admin_yayasan']);
        $operator = new User(['role' => 'operator', 'school_id' => 1]);
        $other = new User(['role' => 'teacher']);

        $this->assertTrue($superAdmin->hasGlobalTenantAccess());
        $this->assertTrue($adminYayasan->hasGlobalTenantAccess());
        $this->assertFalse($operator->hasGlobalTenantAccess());
        $this->assertFalse($other->hasGlobalTenantAccess());
    }

    #[Test]
    public function rls_context_scoped_wrappers_execute_cleanly_on_non_pgsql_driver(): void
    {
        $this->assertSame('ok-priv', RlsContext::runAsPrivileged(fn () => 'ok-priv'));
        $this->assertSame('ok-read', RlsContext::runAsPublicRead(fn () => 'ok-read'));
        $this->assertSame('ok-ppdb', RlsContext::runAsPublicPpdb(fn () => 'ok-ppdb'));
        $this->assertSame('ok-auth', RlsContext::runAsAuthAudit(fn () => 'ok-auth'));
        $this->assertSame('ok-tenant', RlsContext::runForTenant(5, fn () => 'ok-tenant'));
        RlsContext::setOrphanOperator();
        RlsContext::clear();
    }

    #[Test]
    public function fail_closed_rls_migration_enforces_force_rls_with_check_and_security_definer(): void
    {
        $path = database_path('migrations/2026_12_30_000001_enforce_fail_closed_rls_policies.php');
        $this->assertFileExists($path);

        $sql = file_get_contents($path);
        $this->assertNotFalse($sql);

        $this->assertStringContainsString('FORCE ROW LEVEL SECURITY', $sql);
        $this->assertStringContainsString('WITH CHECK', $sql);
        $this->assertStringContainsString('SECURITY DEFINER', $sql);
        $this->assertStringContainsString('SET search_path = public, pg_temp', $sql);
        $this->assertStringContainsString('public.teacher_identifier_exists', $sql);
        $this->assertStringContainsString('public.simmaci_current_tenant_id()', $sql);
        $this->assertStringContainsString('public.simmaci_is_privileged_context()', $sql);
    }
}
