<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureFilamentAdminEnabled;
use App\Http\Requests\SkDocument\SubmitSkRequest;
use App\Models\School;
use App\Models\Teacher;
use App\Models\User;
use App\Services\NormalizationService;
use App\Services\TeacherImportPreviewService;
use App\Support\ErrorSanitizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\PersonalAccessToken;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class Phase2SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    // ── P2.1: Error Sanitization, Correlation ID & Unhandled API Exception ──

    #[Test]
    public function error_sanitizer_redacts_secrets_dsns_and_tokens(): void
    {
        $raw = 'SQLSTATE[08006] pgsql://sim_user:SuperSecretPass123@10.0.4.7:5432/sim_maarif '
            . 'Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.secret.sig '
            . 'password=my_pg_pass token=99|abcdefghijklmnopqrstuvwx';

        $redacted = ErrorSanitizer::redact($raw);

        $this->assertStringNotContainsString('SuperSecretPass123', $redacted);
        $this->assertStringNotContainsString('eyJhbGciOiJIUzI1NiJ9', $redacted);
        $this->assertStringNotContainsString('my_pg_pass', $redacted);
        $this->assertStringNotContainsString('99|abcdefghijklmnopqrstuvwx', $redacted);
        $this->assertStringContainsString('[REDACTED]', $redacted);
    }

    #[Test]
    public function api_responses_always_include_correlation_id_and_sanitize_unhandled_exceptions(): void
    {
        Route::middleware('api')->get('/api/_test/p21-crash', function () {
            throw new \RuntimeException('SQLSTATE[42P01] password=SecretDbPass relation "secret_table" at /var/www/html/app/Secret.php');
        });

        $incomingId = 'p21-corr-12345678';
        $response = $this->withHeader('X-Correlation-ID', $incomingId)
            ->getJson('/api/_test/p21-crash');

        $response->assertStatus(500)
            ->assertHeader('X-Correlation-ID', $incomingId)
            ->assertJson([
                'success' => false,
                'error_code' => 'INTERNAL_ERROR',
                'correlation_id' => $incomingId,
            ]);

        $body = $response->getContent();
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringNotContainsString('SecretDbPass', $body);
        $this->assertStringNotContainsString('/var/www/html', $body);
    }

    #[Test]
    public function health_and_warmup_do_not_expose_raw_exception_messages(): void
    {
        $warmupSource = file_get_contents(base_path('routes/warmup.php'));
        $this->assertIsString($warmupSource);
        $this->assertStringNotContainsString("'unavailable: ' . \$e->getMessage()", $warmupSource);
        $this->assertStringNotContainsString("app()->isProduction() ? 'Gagal memproses pemanasan koneksi.' : \$e->getMessage()", $warmupSource);
    }

    // ── P2.2: Sanctum PAT TTL, Filament Production Gate & CSP ──────────────

    #[Test]
    public function login_enforces_role_based_sanctum_token_expiration(): void
    {
        $school = School::factory()->create();

        $operator = User::factory()->create([
            'email' => 'op-ttl@simmaci.test',
            'password' => 'SecretPass123!',
            'role' => 'operator',
            'school_id' => $school->id,
            'is_active' => true,
        ]);

        $admin = User::factory()->create([
            'email' => 'admin-ttl@simmaci.test',
            'password' => 'SecretPass123!',
            'role' => 'super_admin',
            'school_id' => null,
            'is_active' => true,
        ]);

        $opLogin = $this->postJson('/api/auth/login', [
            'email' => $operator->email,
            'password' => 'SecretPass123!',
        ])->assertStatus(200);

        $adminLogin = $this->postJson('/api/auth/login', [
            'email' => $admin->email,
            'password' => 'SecretPass123!',
        ])->assertStatus(200);

        $opToken = PersonalAccessToken::findToken($opLogin->json('data.token'));
        $adminToken = PersonalAccessToken::findToken($adminLogin->json('data.token'));

        $this->assertNotNull($opToken?->expires_at);
        $this->assertNotNull($adminToken?->expires_at);

        $opMinutes = (int) round(now()->diffInMinutes($opToken->expires_at, false));
        $adminMinutes = (int) round(now()->diffInMinutes($adminToken->expires_at, false));

        $this->assertGreaterThanOrEqual(1435, $opMinutes);
        $this->assertLessThanOrEqual(1445, $opMinutes);
        $this->assertGreaterThanOrEqual(475, $adminMinutes);
        $this->assertLessThanOrEqual(485, $adminMinutes);
    }

    #[Test]
    public function expired_sanctum_token_is_rejected_with_401(): void
    {
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $newToken = $user->createToken('auth-token', ['*'], now()->subMinute());

        $this->withHeader('Authorization', 'Bearer ' . $newToken->plainTextToken)
            ->getJson('/api/auth/me')
            ->assertStatus(401);
    }

    #[Test]
    public function filament_admin_middleware_returns_404_when_disabled(): void
    {
        config(['app.filament_admin_enabled' => false]);
        $middleware = new EnsureFilamentAdminEnabled();

        $this->expectException(NotFoundHttpException::class);
        $middleware->handle(Request::create('/admin', 'GET'), fn () => response('ok'));
    }

    #[Test]
    public function nginx_csp_configs_remove_unsafe_eval_and_include_report_only_stage(): void
    {
        $backendConf = file_get_contents(base_path('docker/nginx/backend.conf'));
        $frontendSecurityConf = file_get_contents(dirname(base_path()) . '/nginx/security-headers.conf');

        $this->assertIsString($backendConf);
        $this->assertIsString($frontendSecurityConf);

        $this->assertStringNotContainsString("'unsafe-eval'", $backendConf);
        $this->assertStringNotContainsString("'unsafe-eval'", $frontendSecurityConf);
        $this->assertDoesNotMatchRegularExpression("/script-src[^;]*'unsafe-inline'/", $frontendSecurityConf);
        $this->assertStringContainsString('Content-Security-Policy-Report-Only', $backendConf);
        $this->assertStringContainsString('Content-Security-Policy-Report-Only', $frontendSecurityConf);
    }

    // ── P2.3: NUPTK Normalization, FormRequest & Read-Only Audit ───────────

    #[Test]
    public function normalization_service_normalizes_nuptk_consistently(): void
    {
        $svc = app(NormalizationService::class);

        $this->assertNull($svc->normalizeNuptk(null));
        $this->assertNull($svc->normalizeNuptk(''));
        $this->assertNull($svc->normalizeNuptk("   \t  "));
        $this->assertNull($svc->normalizeNuptk('-'));
        $this->assertNull($svc->normalizeNuptk('_'));
        $this->assertNull($svc->normalizeNuptk('0'));
        $this->assertNull($svc->normalizeNuptk('0000'));
        $this->assertSame('1234567890123456', $svc->normalizeNuptk("  '1234-5678 9012.3456  "));
        $this->assertSame('ABC123', $svc->normalizeNuptk('  ABC123  '));
    }

    #[Test]
    public function teacher_store_and_import_commit_convert_placeholder_nuptk_to_null(): void
    {
        $school = School::factory()->create();
        $operator = User::factory()->create([
            'role' => 'operator',
            'school_id' => $school->id,
            'is_active' => true,
        ]);

        $resp = $this->actingAs($operator, 'sanctum')
            ->postJson('/api/teachers', [
                'nama' => 'Guru Placeholder Nuptk',
                'nuptk' => '-',
            ]);
        $resp->assertStatus(201);
        $this->assertDatabaseHas('teachers', [
            'nama' => 'GURU PLACEHOLDER NUPTK',
            'nuptk' => null,
        ]);

        $commitResp = $this->actingAs($operator, 'sanctum')
            ->postJson('/api/teachers/import/commit', [
                'teachers' => [[
                    'action' => 'INSERT',
                    'payload' => [
                        'nama' => 'Guru Commit Placeholder',
                        'school_id' => $school->id,
                        'nuptk' => '0',
                    ],
                ]],
            ]);
        $commitResp->assertStatus(200);
        $this->assertDatabaseHas('teachers', [
            'nama' => 'Guru Commit Placeholder',
            'nuptk' => null,
        ]);
    }

    #[Test]
    public function teacher_store_and_update_normalize_nuptk_and_ignore_soft_deleted_records(): void
    {
        $school = School::factory()->create();
        $operator = User::factory()->create([
            'role' => 'operator',
            'school_id' => $school->id,
            'is_active' => true,
        ]);

        // Soft-deleted teacher holding NUPTK 1111222233334444 should NOT block new active teacher
        $deletedTeacher = Teacher::factory()->create([
            'school_id' => $school->id,
            'nuptk' => '1111222233334444',
        ]);
        $deletedTeacher->delete();

        // Creating with formatted NUPTK matching soft-deleted record succeeds and stores normalized value
        $createResp = $this->actingAs($operator, 'sanctum')
            ->postJson('/api/teachers', [
                'nama' => 'Guru Aktif Baru',
                'nuptk' => " '1111-2222 3333 4444 ",
            ]);

        $createResp->assertStatus(201);
        $this->assertDatabaseHas('teachers', [
            'nama' => 'GURU AKTIF BARU',
            'nuptk' => '1111222233334444',
            'deleted_at' => null,
        ]);

        // Creating a second active teacher with the same NUPTK (even with spaces/dashes) must fail 422
        $dupResp = $this->actingAs($operator, 'sanctum')
            ->postJson('/api/teachers', [
                'nama' => 'Guru Duplikat',
                'nuptk' => '1111 2222 3333 4444',
            ]);

        $dupResp->assertStatus(422)
            ->assertJsonValidationErrors(['nuptk']);
    }

    #[Test]
    public function teachers_audit_nuptk_command_is_read_only_and_reports_anomalies_and_duplicates(): void
    {
        $schoolA = School::factory()->create();
        $schoolB = School::factory()->create();

        // Bypass Eloquent mutators/factories to seed raw edge cases
        DB::table('teachers')->insert([
            [
                'school_id' => $schoolA->id,
                'nama' => 'Guru Trim Dup A',
                'nuptk' => ' 9999888877776666 ',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'school_id' => $schoolB->id,
                'nama' => 'Guru Trim Dup B',
                'nuptk' => '9999888877776666',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'school_id' => $schoolA->id,
                'nama' => 'Guru Empty NUPTK',
                'nuptk' => '',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'school_id' => $schoolA->id,
                'nama' => 'Guru Invalid NUPTK',
                'nuptk' => 'INVALID',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $exitCode = Artisan::call('teachers:audit-nuptk', [
            '--json' => true,
            '--fail-on-issues' => true,
        ]);

        $this->assertSame(1, $exitCode);
        $report = json_decode(Artisan::output(), true);

        $this->assertTrue($report['read_only']);
        $this->assertSame(1, $report['nuptk']['empty_count']);
        $this->assertSame(1, $report['nuptk']['untrimmed_count']);
        $this->assertSame(1, $report['nuptk']['invalid_format_count']);
        $this->assertSame(1, $report['nuptk']['duplicate_groups_count']);
        $this->assertTrue($report['nuptk']['duplicate_groups'][0]['cross_tenant']);

        // Confirm read-only: untrimmed row was NOT modified
        $this->assertDatabaseHas('teachers', [
            'nama' => 'Guru Trim Dup A',
            'nuptk' => ' 9999888877776666 ',
        ]);
    }

    #[Test]
    public function submit_sk_request_and_import_preview_normalize_placeholder_nuptk_to_null(): void
    {
        $school = School::factory()->create(['nama' => 'MI Uji Nuptk']);
        $operator = User::factory()->create([
            'role' => 'operator',
            'school_id' => $school->id,
            'unit' => 'MI Uji Nuptk',
            'is_active' => true,
        ]);

        // 1. SubmitSkRequest::prepareForValidation() normalizes placeholder NUPTK & preserves valid NUPTK
        foreach (['-', '0', '_', '0000000000000000'] as $placeholder) {
            $formRequest = SubmitSkRequest::create('/api/sk/submit', 'POST', [
                'nama' => 'Guru Uji SK',
                'nuptk' => $placeholder,
                'jenis_sk' => 'GTY',
                'unit_kerja' => 'MI Uji Nuptk',
                'surat_permohonan_url' => 'uploads/surat.pdf',
            ]);
            $formRequest->setContainer(app());
            $formRequest->setRedirector(app('redirect'));
            $formRequest->validateResolved();

            $this->assertNull($formRequest->validated()['nuptk'], "Placeholder '{$placeholder}' should normalize to null");
        }

        // 2. TeacherImportPreviewService converts zero-only & dashed NUPTK to null instead of passing ctype_digit('0')
        $previewService = app(TeacherImportPreviewService::class);
        $preview = $previewService->preview([
            [
                'nama' => 'Guru Preview Zero',
                'nuptk' => '0000000000000000',
                'unit_kerja' => 'MI Uji Nuptk',
            ],
            [
                'nama' => 'Guru Preview Dashed',
                'nuptk' => '1234-5678-9012-3456',
                'unit_kerja' => 'MI Uji Nuptk',
            ],
        ], $operator);

        $this->assertSame(200, $preview['status']);
        $this->assertArrayNotHasKey('nuptk', $preview['body']['previews'][0]['payload']);
        $this->assertSame('1234567890123456', $preview['body']['previews'][1]['payload']['nuptk']);
    }
}
