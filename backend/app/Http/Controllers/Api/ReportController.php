<?php

namespace App\Http\Controllers\Api;

use App\Exports\SkBelumMengajukanExport;
use App\Http\Controllers\Controller;
use App\Models\School;
use App\Models\SkDocument;
use App\Models\Teacher;
use App\Models\Student;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class ReportController extends Controller
{
    /**
     * GET /api/reports/sk — SK summary report
     */
    public function skReport(Request $request): JsonResponse
    {
        $query = SkDocument::with(['teacher', 'school']);

        if ($request->user()->isOperator()) {
            $query->forSchool($request->user()->school_id);
        } elseif ($request->school_id) {
            $query->forSchool($request->school_id);
        }

        if ($request->jenis_sk) $query->byJenis($request->jenis_sk);
        if ($request->status) $query->byStatus($request->status);
        if ($request->start_date) $query->where('created_at', '>=', $request->start_date);
        if ($request->end_date) $query->where('created_at', '<=', $request->end_date);

        $sks = $query->orderByDesc('created_at')->get();

        // Normalize status to canonical values for counting
        // approved/active/Approved/Active → approved
        // rejected/Rejected → rejected
        // pending → pending
        // draft → draft
        $approvedCount  = $sks->filter(fn($s) => in_array(strtolower($s->status), ['approved', 'active']))->count();
        $pendingCount   = $sks->filter(fn($s) => strtolower($s->status) === 'pending')->count();
        $rejectedCount  = $sks->filter(fn($s) => strtolower($s->status) === 'rejected')->count();
        $draftCount     = $sks->filter(fn($s) => strtolower($s->status) === 'draft')->count();

        $summary = [
            'total'    => $sks->count(),
            'approved' => $approvedCount,
            'pending'  => $pendingCount,
            'rejected' => $rejectedCount,
            'draft'    => $draftCount,
        ];

        // Group by jenis_sk — normalize to lowercase and strip "sk " prefix for matching
        // e.g. "SK GTY" → "gty", "SK GTT" → "gtt", "SK Tendik" → "tendik"
        $byJenis = $sks->groupBy(function ($item) {
            $raw = strtolower(trim($item->jenis_sk ?? ''));
            // Strip leading "sk " prefix
            return preg_replace('/^sk\s+/', '', $raw);
        })->map->count();

        $byType = [
            'gty'    => $byJenis->get('gty', 0),
            'gtt'    => $byJenis->get('gtt', 0),
            'kamad'  => $byJenis->filter(fn($v, $k) => str_contains($k, 'kamad') || str_contains($k, 'kepala'))->sum(),
            'tendik' => $byJenis->filter(fn($v, $k) => str_contains($k, 'tendik'))->sum(),
        ];

        return response()->json([
            'summary' => $summary,
            'byType' => $byType,
            'data' => $sks,
        ]);
    }

    /**
     * GET /api/reports/teachers — Teacher summary report
     *
     * Query params:
     *   search        — filter by nama / nuptk / nip
     *   status        — filter by status (GTY, GTT, PNS, etc.)
     *   kecamatan     — filter by kecamatan
     *   is_certified  — filter by certification (1 / 0)
     *   is_active     — filter by active status (1 / 0, default: all)
     *   school_id     — filter by school (super_admin only)
     */
    public function teacherReport(Request $request): JsonResponse
    {
        $query = Teacher::with('school:id,nama,kecamatan');

        // Tenant scoping
        if ($request->user()->isOperator()) {
            $query->forSchool($request->user()->school_id);
        } elseif ($request->filled('school_id')) {
            $query->forSchool($request->school_id);
        }

        // Default: only active teachers unless explicitly requested otherwise
        if ($request->filled('is_active')) {
            $query->where('is_active', (bool) $request->is_active);
        } else {
            $query->where('is_active', true);
        }

        // Filters
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('nama', 'ilike', "%{$search}%")
                  ->orWhere('nuptk', 'ilike', "%{$search}%")
                  ->orWhere('nip', 'ilike', "%{$search}%")
                  ->orWhere('nomor_induk_maarif', 'ilike', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('kecamatan')) {
            $query->where('kecamatan', $request->kecamatan);
        }

        if ($request->filled('is_certified')) {
            $query->where('is_certified', (bool) $request->is_certified);
        }

        $teachers = $query->select([
            'id', 'nama', 'nuptk', 'nip', 'nomor_induk_maarif', 'status',
            'unit_kerja', 'school_id', 'kecamatan', 'is_certified', 'is_active', 'updated_at'
        ])
        ->orderBy('nama')
        ->get();

        // Summary stats — computed via single SQL aggregations instead of hydrating all models & N+1 queries
        $allQuery = Teacher::where('is_active', true);
        if ($request->user()->isOperator()) {
            $allQuery->forSchool($request->user()->school_id);
        } elseif ($request->filled('school_id')) {
            $allQuery->forSchool($request->school_id);
        }

        $totalCount = (clone $allQuery)->count();

        $byStatus = (clone $allQuery)
            ->selectRaw("status, COUNT(*) as count")
            ->whereNotNull('status')
            ->groupBy('status')
            ->orderByDesc('count')
            ->pluck('count', 'status');

        $certCounts = (clone $allQuery)
            ->selectRaw("
                SUM(CASE WHEN is_certified = true THEN 1 ELSE 0 END) as certified,
                SUM(CASE WHEN is_certified = false OR is_certified IS NULL THEN 1 ELSE 0 END) as uncertified
            ")
            ->first();

        $byCertification = [
            'certified'   => (int) ($certCounts->certified ?? 0),
            'uncertified' => (int) ($certCounts->uncertified ?? 0),
        ];

        // Group by school via SQL join — avoids N+1 query per teacher row
        $bySchool = (clone $allQuery)
            ->leftJoin('schools', 'teachers.school_id', '=', 'schools.id')
            ->selectRaw("COALESCE(schools.nama, teachers.unit_kerja, 'Unknown') as school_name, COUNT(teachers.id) as count")
            ->groupBy('school_name')
            ->orderByDesc('count')
            ->limit(20)
            ->pluck('count', 'school_name');

        // Distinct kecamatan list for filter dropdown
        $kecamatanList = (clone $allQuery)
            ->whereNotNull('teachers.kecamatan')
            ->distinct()
            ->orderBy('teachers.kecamatan')
            ->pluck('teachers.kecamatan');

        return response()->json([
            'total'            => $totalCount,
            'filtered_total'   => $teachers->count(),
            'by_status'        => $byStatus,
            'by_certification' => $byCertification,
            'by_school'        => $bySchool,
            'kecamatan_list'   => $kecamatanList,
            'data'             => $teachers,
        ]);
    }

    /**
     * GET /api/reports/sk-per-sekolah — SK submission report grouped per school
     *
     * Only includes submissions that are NOT rejected (pending, approved, active, draft).
     * Intended for the printed PDF report of queued/active SK submissions per school.
     *
     * Query params:
     *   start_date  — filter by created_at (inclusive)
     *   end_date    — filter by created_at (inclusive, end of day)
     *   school_id   — filter by specific school (super_admin only)
     *   jenis_sk    — filter by SK type
     */
    public function skPerSekolah(Request $request): JsonResponse
    {
        $query = SkDocument::with(['school'])
            ->whereNotIn('status', ['rejected', 'Rejected'])
            ->whereHas('school', function ($q) {
                $q->whereRaw("LOWER(status_jamiyyah) LIKE '%jam%iyyah%'");
            });

        // Tenant scoping
        if ($request->user()->isOperator()) {
            $query->forSchool($request->user()->school_id);
        } elseif ($request->filled('school_id')) {
            $query->forSchool($request->school_id);
        }

        if ($request->filled('jenis_sk')) {
            $query->byJenis($request->jenis_sk);
        }

        if ($request->filled('start_date')) {
            $query->where('created_at', '>=', $request->start_date);
        }

        if ($request->filled('end_date')) {
            // Include the full end day
            $query->where('created_at', '<=', $request->end_date . ' 23:59:59');
        }

        $sks = $query->orderBy('unit_kerja')->orderByDesc('created_at')->get();

        // Group by school
        $grouped = $sks->groupBy(fn($sk) => $sk->school_id ?? 0)
            ->map(function ($items) {
                $first = $items->first();
                $school = $first->school;

                $byJenis = $items->groupBy(function ($item) {
                    $raw = strtolower(trim($item->jenis_sk ?? ''));
                    return preg_replace('/^sk\s+/', '', $raw);
                })->map->count();

                return [
                    'school_id'   => $first->school_id,
                    'nama_sekolah' => $school?->nama ?? $first->unit_kerja ?? 'Tidak Diketahui',
                    'kecamatan'   => $school?->kecamatan ?? '-',
                    'unit_kerja'  => $first->unit_kerja ?? $school?->nama ?? '-',
                    'total'       => $items->count(),
                    'pending'     => $items->filter(fn($s) => strtolower($s->status) === 'pending')->count(),
                    'approved'    => $items->filter(fn($s) => in_array(strtolower($s->status), ['approved', 'active']))->count(),
                    'draft'       => $items->filter(fn($s) => strtolower($s->status) === 'draft')->count(),
                    'gty'         => $byJenis->filter(fn($v, $k) => str_contains($k, 'gty') || str_contains($k, 'tetap yayasan'))->sum(),
                    'gtt'         => $byJenis->filter(fn($v, $k) => str_contains($k, 'gtt') || str_contains($k, 'tidak tetap'))->sum(),
                    'kamad'       => $byJenis->filter(fn($v, $k) => str_contains($k, 'kamad') || str_contains($k, 'kepala'))->sum(),
                    'tendik'      => $byJenis->filter(fn($v, $k) => str_contains($k, 'tendik'))->sum(),
                    'tanggal_awal' => $items->min('created_at'),
                    'tanggal_akhir' => $items->max('created_at'),
                    'items'       => $items->map(fn($sk) => [
                        'id'               => $sk->id,
                        'nomor_sk'         => $sk->nomor_sk,
                        'nama'             => $sk->nama,
                        'jenis_sk'         => $sk->jenis_sk,
                        'jabatan'          => $sk->jabatan,
                        'status'           => $sk->status,
                        'tanggal_penetapan' => $sk->tanggal_penetapan,
                        'created_at'       => $sk->created_at,
                    ])->values(),
                ];
            })
            ->values()
            ->sortBy('nama_sekolah')
            ->values();

        $summary = [
            'total_sekolah'   => $grouped->count(),
            'total_pengajuan' => $sks->count(),
            'pending'         => $sks->filter(fn($s) => strtolower($s->status) === 'pending')->count(),
            'approved'        => $sks->filter(fn($s) => in_array(strtolower($s->status), ['approved', 'active']))->count(),
            'draft'           => $sks->filter(fn($s) => strtolower($s->status) === 'draft')->count(),
        ];

        return response()->json([
            'summary' => $summary,
            'data'    => $grouped,
        ]);
    }

    /**
     * GET /api/reports/summary — Overall system summary
     */
    public function summary(): JsonResponse
    {
        $data = \Illuminate\Support\Facades\Cache::remember('reports:summary', 300, function () {
            return [
                'schools' => School::count(),
                'teachers' => Teacher::where('is_active', true)->count(),
                'students' => Student::where('status', 'Aktif')->count(),
                'sk_total' => SkDocument::count(),
                'sk_active' => SkDocument::whereIn('status', ['active', 'approved'])->count(),
                'sk_pending' => SkDocument::where('status', 'draft')->count(),
            ];
        });

        return response()->json($data);
    }

    /**
     * GET /api/reports/sk-belum-mengajukan
     *
     * Returns list of jam'iyyah schools that have NOT submitted SK documents.
     * Restricted to super_admin and admin_yayasan roles.
     *
     * Query params:
     *   jenjang    — filter by jenjang (RA, MI, MTs, MA)
     *   kecamatan  — filter by kecamatan
     *   search     — search by nama or NPSN (case-insensitive)
     *   start_date — period start (only SK submissions within this range count)
     *   end_date   — period end
     */
    public function skBelumMengajukan(Request $request): JsonResponse
    {
        // Inline role check — only super_admin and admin_yayasan
        if (!in_array($request->user()->role, ['super_admin', 'admin_yayasan'])) {
            return response()->json([
                'message' => 'Akses ditolak. Hanya super admin dan admin yayasan yang dapat mengakses laporan ini.',
            ], 403);
        }

        $query = DB::table('schools as s')
            ->leftJoin('sk_documents as sk', function ($join) use ($request) {
                $join->on('sk.school_id', '=', 's.id')
                    ->whereNull('sk.deleted_at')
                    ->whereNotIn('sk.status', ['rejected', 'Rejected']);

                // Period filter applies to sk_documents.created_at in the JOIN condition
                if ($request->filled('start_date')) {
                    $join->where('sk.created_at', '>=', $request->start_date);
                }
                if ($request->filled('end_date')) {
                    $join->where('sk.created_at', '<=', $request->end_date . ' 23:59:59');
                }
            })
            ->whereNull('sk.id')
            ->whereRaw("LOWER(s.status_jamiyyah) LIKE '%jam%iyyah%'")
            ->whereNull('s.deleted_at');

        // Optional filters
        if ($request->filled('jenjang')) {
            $query->where('s.jenjang', $request->jenjang);
        }

        if ($request->filled('kecamatan')) {
            $query->where('s.kecamatan', $request->kecamatan);
        }

        if ($request->filled('search')) {
            $search = strtolower($request->search);
            $query->where(function ($q) use ($search) {
                $q->whereRaw("LOWER(s.nama) LIKE ?", ["%{$search}%"])
                  ->orWhereRaw("LOWER(s.npsn) LIKE ?", ["%{$search}%"]);
            });
        }

        // Get distinct kecamatan values from the filtered results (before selecting specific columns)
        $kecamatanList = (clone $query)
            ->whereNotNull('s.kecamatan')
            ->distinct()
            ->orderBy('s.kecamatan')
            ->pluck('s.kecamatan')
            ->values()
            ->toArray();

        // Select the data
        $data = $query->select([
            's.id',
            's.nama',
            's.npsn',
            's.jenjang',
            's.kecamatan',
            's.kepala_madrasah',
            's.telepon',
        ])
            ->orderBy('s.nama', 'asc')
            ->get();

        return response()->json([
            'total' => $data->count(),
            'kecamatan_list' => $kecamatanList,
            'data' => $data,
        ]);
    }

    /**
     * GET /api/reports/sk-belum-mengajukan/export
     *
     * Generates Excel file of jam'iyyah schools without SK submissions.
     * Same filters as skBelumMengajukan apply.
     */
    public function exportSkBelumMengajukan(Request $request): Response|BinaryFileResponse|JsonResponse
    {
        // Inline role check — only super_admin and admin_yayasan
        if (!in_array($request->user()->role, ['super_admin', 'admin_yayasan'])) {
            return response()->json([
                'message' => 'Akses ditolak. Hanya super admin dan admin yayasan yang dapat mengakses laporan ini.',
            ], 403);
        }

        try {
            $export = new SkBelumMengajukanExport(
                $request->input('jenjang'),
                $request->input('kecamatan'),
                $request->input('search'),
                $request->input('start_date'),
                $request->input('end_date'),
            );

            $filename = 'Laporan_Belum_Mengajukan_SK_' . now()->format('Y-m-d') . '.xlsx';
            $content = Excel::raw($export, \Maatwebsite\Excel\Excel::XLSX);

            return response($content, 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => "attachment; filename=\"{$filename}\"",
                'Content-Length' => strlen($content),
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('[ReportController] exportSkBelumMengajukan failed', \App\Support\ErrorSanitizer::logContext($e, $request));

            return response()->json([
                'message' => 'Gagal menghasilkan file Excel. Silakan coba lagi.',
            ], 500);
        }
    }

    /**
     * POST /api/reports/sk-belum-mengajukan/blast
     *
     * Creates a WA blast for schools that have not submitted SKs.
     * Uses the exact same filters as skBelumMengajukan.
     */
    public function blastSkBelumMengajukan(Request $request, \App\Services\WaBlastService $waBlastService): JsonResponse
    {
        // Inline role check â€” only super_admin and admin_yayasan
        if (!in_array($request->user()->role, ['super_admin', 'admin_yayasan'])) {
            return response()->json([
                'message' => 'Akses ditolak. Hanya super admin dan admin yayasan yang dapat mengakses fitur ini.',
            ], 403);
        }

        $query = DB::table('schools as s')
            ->leftJoin('sk_documents as sk', function ($join) use ($request) {
                $join->on('sk.school_id', '=', 's.id')
                    ->whereNull('sk.deleted_at')
                    ->whereNotIn('sk.status', ['rejected', 'Rejected']);

                if ($request->filled('start_date')) {
                    $join->where('sk.created_at', '>=', $request->start_date);
                }
                if ($request->filled('end_date')) {
                    $join->where('sk.created_at', '<=', $request->end_date . ' 23:59:59');
                }
            })
            ->whereNull('sk.id')
            ->whereRaw("LOWER(s.status_jamiyyah) LIKE '%jam%iyyah%'")
            ->whereNull('s.deleted_at');

        // Optional filters
        if ($request->filled('jenjang')) {
            $query->where('s.jenjang', $request->jenjang);
        }
        if ($request->filled('kecamatan')) {
            $query->where('s.kecamatan', $request->kecamatan);
        }
        if ($request->filled('search')) {
            $search = strtolower($request->search);
            $query->where(function ($q) use ($search) {
                $q->whereRaw("LOWER(s.nama) LIKE ?", ["%{$search}%"])
                  ->orWhereRaw("LOWER(s.npsn) LIKE ?", ["%{$search}%"]);
            });
        }

        $schoolIds = $query->pluck('s.id')->toArray();

        if (empty($schoolIds)) {
            return response()->json([
                'message' => 'Tidak ada madrasah yang memenuhi kriteria untuk di-blast.',
            ], 400);
        }

        $messageTemplate = "Assalamu'alaikum warahmatullahi wabarakatuh.

Yth. Kepala Madrasah/Sekolah Jam'iyyah LP Ma'arif NU Cilacap

Berdasarkan data yang kami miliki, hingga saat ini madrasah/sekolah Bapak/Ibu belum mengajukan SK (Surat Keputusan) sesuai ketentuan yang berlaku.

Sehubungan dengan hal tersebut, kami mohon kepada Bapak/Ibu untuk segera mengajukan berkas permohonan SK agar proses administrasi dan pendataan kelembagaan dapat berjalan dengan baik.

Kami berharap berkas pengajuan dapat segera dikirimkan paling lambat sesuai jadwal yang telah ditentukan. Apabila berkas sudah dikirimkan, mohon abaikan pesan ini.

Untuk informasi lebih lanjut, silakan menghubungi admin LP Ma'arif NU Cilacap.

Atas perhatian dan kerja sama Bapak/Ibu, kami sampaikan terima kasih.

Wassalamu'alaikum warahmatullahi wabarakatuh.

Hormat kami,

LP Ma'arif NU Cilacap";

        try {
            $blast = $waBlastService->createBlast([
                'title' => 'Pengingat Belum Mengajukan SK',
                'recipient_category' => 'kepala_sekolah',
                'school_ids' => $schoolIds,
                'message_body' => $messageTemplate,
            ], $request->user()->id);

            return response()->json([
                'message' => 'WA Blast berhasil dibuat.',
                'data' => $blast,
            ], 201);
        } catch (\Exception $e) {
            $correlationId = \App\Support\ErrorSanitizer::correlationId($request);
            \Illuminate\Support\Facades\Log::error('[REPORT_WA_BLAST_ERROR] Blast creation failed', \App\Support\ErrorSanitizer::logContext($e, $request, [
                'correlation_id' => $correlationId,
            ]));
            return response()->json([
                'success'        => false,
                'message'        => 'Terjadi kesalahan saat membuat WA Blast. Silakan coba lagi.',
                'error_code'     => 'REPORT_WA_BLAST_ERROR',
                'correlation_id' => $correlationId,
            ], 500);
        }
    }

    /**
     * GET /api/reports/summary — High-level summary report with 5-minute caching
     */
    public function summaryReport(Request $request): JsonResponse
    {
        $role = $request->user()?->role ?? 'guest';
        $schoolId = $request->user()?->school_id ?? ($request->school_id ?? 'global');
        $cacheKey = "report:summary:{$role}:{$schoolId}";

        $data = \Illuminate\Support\Facades\Cache::remember($cacheKey, 300, function () use ($request) {
            $teacherQuery = Teacher::where('is_active', true);
            $studentQuery = Student::where('status', 'Aktif');
            $skQuery = SkDocument::query();

            if ($request->user() && $request->user()->isOperator()) {
                $sId = $request->user()->school_id;
                $teacherQuery->where('school_id', $sId);
                $studentQuery->where('school_id', $sId);
                $skQuery->where('school_id', $sId);
            } elseif ($request->filled('school_id')) {
                $teacherQuery->where('school_id', $request->school_id);
                $studentQuery->where('school_id', $request->school_id);
                $skQuery->where('school_id', $request->school_id);
            }

            return [
                'total_schools'  => School::whereNull('deleted_at')->count(),
                'total_teachers' => $teacherQuery->count(),
                'total_students' => $studentQuery->count(),
                'total_sks'      => $skQuery->count(),
                'sks_by_status'  => $skQuery->select('status', DB::raw('count(*) as count'))
                    ->groupBy('status')
                    ->pluck('count', 'status')
                    ->toArray(),
            ];
        });

        return response()->json([
            'success' => true,
            'data'    => $data,
        ]);
    }
}
