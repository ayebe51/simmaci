<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\NotifyAdminsOfSkSubmission;
use App\Models\ActivityLog;
use App\Models\ApprovalHistory;
use App\Models\Notification;
use App\Models\School;
use App\Models\SkDocument;
use App\Models\Teacher;
use App\Models\User;
use App\Http\Requests\SkDocument\BatchUpdateStatusRequest;
use App\Http\Requests\SkDocument\BulkSkRequest;
use App\Http\Requests\SkDocument\StoreSkPemberhentianRequest;
use App\Http\Requests\SkDocument\SubmitSkRequest;
use App\Services\DashboardCacheService;
use App\Services\NormalizationService;
use App\Services\SkBatchApprovalService;
use App\Services\SkSubmissionService;
use App\Services\SkPemberhentianService;
use App\Services\StrictDateValidationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SkDocumentController extends Controller
{
    private StrictDateValidationService $strictDateValidationService;
    private \App\Services\SkPerubahanStatusService $perubahanStatusService;

    public function __construct(
        private NormalizationService $normalizationService,
        private DashboardCacheService $dashboardCacheService,
        private SkPemberhentianService $pemberhentianService,
        ?\App\Services\SkPerubahanStatusService $perubahanStatusService = null,
        ?StrictDateValidationService $strictDateValidationService = null,
    ) {
        $this->perubahanStatusService = $perubahanStatusService ?? app(\App\Services\SkPerubahanStatusService::class);
        $this->strictDateValidationService = $strictDateValidationService ?? app(StrictDateValidationService::class);
    }

    public function index(Request $request): JsonResponse
    {
        $query = SkDocument::select([
                'id', 'nomor_sk', 'nama', 'jenis_sk', 'status',
                'unit_kerja', 'created_at', 'school_id', 'teacher_id',
                'nomor_permohonan', 'tanggal_permohonan', 'surat_permohonan_url', 'file_url',
                'tanggal_penetapan', 'tahun_ajaran',
            ])
            ->with(['teacher' => function ($q) {
                $q->withoutGlobalScope(\App\Models\Scopes\TenantScope::class)
                  ->select(['id', 'nomor_induk_maarif', 'tmt', 'tempat_lahir', 'tanggal_lahir', 'pendidikan_terakhir']);
            }, 'school' => function ($q) {
                $q->select(['id', 'nama', 'kecamatan', 'alamat']);
            }]);

        if ($request->search) {
            $query->where(function ($q) use ($request) {
                $q->where('nama', 'ilike', "%{$request->search}%")
                  ->orWhere('unit_kerja', 'ilike', "%{$request->search}%")
                  ->orWhere('nomor_sk', 'ilike', "%{$request->search}%")
                  ->orWhereHas('school', function ($sq) use ($request) {
                      $sq->where('nama', 'ilike', "%{$request->search}%");
                  });
            });
        }
        if ($request->status && $request->status !== 'all') {
            // For the SK Generator, we source from 'pending' requests
            if ($request->status === 'unverified') {
                $query->whereIn('status', ['pending', 'draft']);
            } else {
                $query->byStatus($request->status);
            }
        }
        if ($request->jenis_sk && $request->jenis_sk !== 'all') {
            $query->byJenis($request->jenis_sk);
        }

        if ($request->boolean('unprinted_only')) {
            $query->where(function($q) {
                $q->whereNull('file_url')
                  ->orWhere('file_url', '')
                  ->orWhere('nomor_sk', 'like', 'REQ/%')
                  ->orWhere('nomor_sk', 'like', 'DRAFT-%');
            });
        }

        if ($request->boolean('exclude_req_nomor')) {
            $query->where('nomor_sk', 'not like', 'REQ/%')
                  ->where('nomor_sk', 'not like', 'DRAFT-%');
        }

        // --- Tenant Isolation ---
        $user = $request->user();
        if ($user->role === 'operator' && $user->school_id) {
            $query->where('school_id', $user->school_id);
        } elseif ($request->school_id) {
            $query->where('school_id', $request->school_id);
        }

        $sortBy = in_array($request->sort_by, ['id', 'created_at', 'updated_at', 'nomor_sk']) ? $request->sort_by : 'created_at';
        $sortDir = strtolower($request->sort_dir ?? 'desc'); // Ubah default jadi desc agar yang terbaru tampil di atas
        
        $perPage = min(max(1, $request->integer('per_page', 25)), 100);
        $paginated = $query
            ->orderByRaw("CASE WHEN nomor_sk LIKE 'REQ/%' OR nomor_sk LIKE 'DRAFT-%' THEN 1 ELSE 0 END ASC")
            ->orderBy($sortBy, $sortDir)
            ->orderBy('id', $sortDir)
            ->paginate($perPage);

        // Enrich NIM and TMT: for items whose teacher has no nomor_induk_maarif or tmt,
        // resolve matching teachers using SQL-level case-insensitive comparison
        // scoped to the same school_id (avoids loading all teachers into PHP memory).
        $items = collect($paginated->items());
        $missingDataItems = $items->filter(fn($sk) =>
            (empty($sk->teacher?->nomor_induk_maarif) || empty($sk->teacher?->tmt)) && !empty($sk->nama)
        );

        if ($missingDataItems->isNotEmpty()) {
            $missingDataIds = $missingDataItems->pluck('id')->values()->toArray();

            // SQL-level enrichment: JOIN teachers on normalized name + same school_id
            $enrichedRows = DB::table('sk_documents as sd')
                ->join('teachers as t', function ($join) {
                    $join->on(DB::raw('LOWER(TRIM(t.nama))'), '=', DB::raw('LOWER(TRIM(sd.nama))'))
                        ->on('t.school_id', '=', 'sd.school_id')
                        ->whereNull('t.deleted_at');
                })
                ->whereIn('sd.id', $missingDataIds)
                ->select('sd.id', 't.nomor_induk_maarif', 't.tmt', 't.tempat_lahir', 't.tanggal_lahir', 't.pendidikan_terakhir')
                ->get()
                ->keyBy('id');

            foreach ($missingDataItems as $sk) {
                if (isset($enrichedRows[$sk->id])) {
                    $row = $enrichedRows[$sk->id];
                    if ($sk->teacher) {
                        if (empty($sk->teacher->nomor_induk_maarif) && !empty($row->nomor_induk_maarif)) {
                            $sk->teacher->nomor_induk_maarif = $row->nomor_induk_maarif;
                        }
                        if (empty($sk->teacher->tmt) && !empty($row->tmt)) {
                            $sk->teacher->tmt = $row->tmt;
                        }
                        if (empty($sk->teacher->tempat_lahir) && !empty($row->tempat_lahir)) {
                            $sk->teacher->tempat_lahir = $row->tempat_lahir;
                        }
                        if (empty($sk->teacher->tanggal_lahir) && !empty($row->tanggal_lahir)) {
                            $sk->teacher->tanggal_lahir = $row->tanggal_lahir;
                        }
                        if (empty($sk->teacher->pendidikan_terakhir) && !empty($row->pendidikan_terakhir)) {
                            $sk->teacher->pendidikan_terakhir = $row->pendidikan_terakhir;
                        }
                    } else {
                        $sk->setRelation('teacher', new Teacher([
                            'nomor_induk_maarif' => $row->nomor_induk_maarif,
                            'tmt' => $row->tmt,
                            'tempat_lahir' => $row->tempat_lahir,
                            'tanggal_lahir' => $row->tanggal_lahir,
                            'pendidikan_terakhir' => $row->pendidikan_terakhir,
                        ]));
                    }
                }
            }
        }

        // Hide internal fields from response - school_id and teacher_id are used
        // for joins/scoping but should not be exposed in the list response.
        // Teacher relation should only expose nomor_induk_maarif.
        // Also compute is_guru_baru: TMT < 1 tahun AND belum punya NIM AND pengajuan manual
        $oneYearAgo = now()->subYear()->toDateString();

        foreach ($paginated as $sk) {
            $sk->makeHidden(['school_id']);
            $tmt = $sk->teacher?->tmt;
            $nim = $sk->teacher?->nomor_induk_maarif;
            $isManual = empty($sk->surat_permohonan_url);
            
            $isGuruBaru = !empty($tmt) && $tmt > $oneYearAgo && empty($nim) && $isManual;
            $sk->setAttribute('is_guru_baru', $isGuruBaru);
        }

        return response()->json($paginated);
    }

    public function show(SkDocument $skDocument): JsonResponse
    {
        return response()->json($skDocument->load('teacher', 'school'));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nomor_sk' => 'required|string',
            'jenis_sk' => 'required|string',
            'teacher_id' => 'nullable|exists:teachers,id',
            'nama' => 'required|string',
            'jabatan' => 'nullable|string',
            'unit_kerja' => 'nullable|string',
            'tanggal_penetapan' => 'required|string',
            'status' => 'nullable|string',
            'file_url' => 'nullable|string',
            'surat_permohonan_url' => 'nullable|string',
            'qr_code' => 'nullable|string',
        ]);

        $user = $request->user();
        $isOperator = $user?->isOperator();

        if ($isOperator) {
            $data['school_id'] = $user->school_id;
            $data['status'] = 'draft';
        } else {
            // Auto-resolve school_id
            if (isset($data['unit_kerja'])) {
                $school = School::where('nama', $data['unit_kerja'])->first();
                $data['school_id'] = $school?->id;
            }
        }

        $data['created_by'] = $user?->email;
        $data['status'] = $isOperator ? 'draft' : ($data['status'] ?? 'draft');

        // Upsert: update if nomor_sk exists
        $existing = SkDocument::withoutTenantScope()->where('nomor_sk', $data['nomor_sk'])->first();
        if ($existing) {
            if ($isOperator && (int) $existing->school_id !== (int) $user->school_id) {
                return response()->json([
                    'message' => 'Akses ditolak: Dokumen SK dengan nomor ini milik madrasah lain.',
                ], 403);
            }
            if ($isOperator) {
                unset($data['status'], $data['school_id']);
            }
            $existing->update($data);
            return response()->json($existing->fresh());
        }

        $sk = SkDocument::create($data);

        ActivityLog::log(
            description: ($data['unit_kerja'] ?? 'Unknown School') . " - Pengajuan SK Baru: {$data['nomor_sk']}",
            event: 'submit_sk',
            logName: 'sk',
            subject: $sk,
            causer: $request->user(),
            schoolId: $sk->school_id
        );

        // Create approval history for initial submission
        ApprovalHistory::create([
            'school_id'         => $sk->school_id,
            'document_id'       => $sk->id,
            'document_type'     => 'sk_document',
            'action'            => 'submit',
            'from_status'       => null,
            'to_status'         => $data['status'] ?? 'draft',
            'performed_by'      => $request->user()->id,
            'performed_at'      => now(),
            'comment'           => null,
            'metadata'          => [
                'performed_by_name' => $request->user()->name,
                'performed_by_role' => $request->user()->role,
            ],
        ]);

        return response()->json($sk, 201);
    }

    public function update(Request $request, SkDocument $skDocument): JsonResponse
    {
        try {
            $user = $request->user();
            if ($user && ! in_array($user->role, ['super_admin', 'admin_yayasan'], true)) {
                if ((int) $skDocument->school_id !== (int) $user->school_id) {
                    return response()->json([
                        'message' => 'Akses ditolak: Anda tidak memiliki akses ke dokumen SK madrasah lain.',
                    ], 403);
                }
            }

            $request->validate([
                'ijazah_url' => 'nullable|string|max:500',
            ]);

            // Operators are not allowed to approve, reject, or self-activate SK documents
            $newStatus = $request->input('status');
            if (
                $newStatus !== null
                && in_array($newStatus, ['approved', 'rejected', 'active'])
                && $request->user()->role === 'operator'
            ) {
                return response()->json([
                    'message' => 'Anda tidak memiliki izin untuk menyetujui, menolak, atau mengaktifkan pengajuan SK.',
                ], 403);
            }

            $oldStatus = $skDocument->status;

            $updateData = $request->only([
                'nomor_sk', 'jenis_sk', 'teacher_id', 'nama', 'jabatan',
                'unit_kerja', 'tanggal_penetapan', 'status', 'file_url', 'qr_code',
                'revision_status', 'revision_reason', 'revision_data',
                'ijazah_url', 'tahun_ajaran',
            ]);

            if ($user && $user->role === 'operator') {
                unset($updateData['status'], $updateData['school_id']);
            }

            $skDocument->update($updateData);

            // Auto-activate: Jika nomor SK sudah resmi (bukan REQ/ atau DRAFT-) dan file PDF sudah ada,
            // serta status masih 'approved', otomatis naikkan ke 'active'.
            // Ini memastikan konsistensi data — SK yang sudah diterbitkan tidak stuck di status 'approved'.
            $currentNomor = $skDocument->nomor_sk;
            $isNomorResmi = !str_starts_with($currentNomor, 'REQ/')
                         && !str_starts_with($currentNomor, 'DRAFT-');
            if (
                $isNomorResmi
                && !empty($skDocument->file_url)
                && $skDocument->status === 'approved'
                && $skDocument->jenis_sk !== 'SK Pemberhentian'
            ) {
                $skDocument->update(['status' => 'active']);
            }

            ActivityLog::log(
                description: "SK {$skDocument->nomor_sk} diperbarui" .
                    ($oldStatus !== $skDocument->status ? " (status: {$oldStatus} → {$skDocument->status})" : ''),
                event: 'update_sk',
                logName: 'sk',
                subject: $skDocument,
                causer: $request->user(),
                schoolId: $skDocument->school_id
            );

            // Send notification to operator when status changes to approved or rejected
            $newStatus = $skDocument->status;
            if ($oldStatus !== $newStatus && in_array($newStatus, ['approved', 'rejected'])) {
                $targetUser = $this->findSkOperator($skDocument);
                if ($targetUser) {
                    $isApproved = $newStatus === 'approved';
                    $rejectionReason = $request->input('rejection_reason') ?? $skDocument->rejection_reason;
                    Notification::create([
                        'user_id'   => $targetUser->id,
                        'school_id' => $skDocument->school_id,
                        'type'      => $isApproved ? 'sk_approved' : 'sk_rejected',
                        'title'     => $isApproved ? '✅ SK Disetujui' : '❌ SK Ditolak',
                        'message'   => "SK No. {$skDocument->nomor_sk} untuk {$skDocument->nama} telah " .
                            ($isApproved ? 'disetujui dan siap diterbitkan.' : 'ditolak.' .
                            ($rejectionReason ? " Alasan: {$rejectionReason}" : '')),
                        'is_read'   => false,
                        'metadata'  => [
                            'sk_id'            => $skDocument->id,
                            'nomor_sk'         => $skDocument->nomor_sk,
                            'rejection_reason' => $rejectionReason,
                        ],
                    ]);
                }

                if ($newStatus === 'rejected') {
                    $rejectionReason = $request->input('rejection_reason') ?? $skDocument->rejection_reason;
                    \App\Jobs\NotifyHeadmasterOfSkRejection::dispatch(
                        $skDocument->id,
                        $skDocument->nomor_sk,
                        $skDocument->nama,
                        $skDocument->jenis_sk,
                        $rejectionReason,
                        $skDocument->school_id
                    );
                }
            }

            // Create approval history record when status changes to approved or rejected
            if ($oldStatus !== $newStatus && in_array($newStatus, ['approved', 'rejected'])) {
                $rejectionReason = $request->input('rejection_reason') ?? $skDocument->rejection_reason;
                ApprovalHistory::create([
                    'school_id'         => $skDocument->school_id,
                    'document_id'       => $skDocument->id,
                    'document_type'     => 'sk_document',
                    'action'            => $newStatus === 'approved' ? 'approve' : 'reject',
                    'from_status'       => $oldStatus,
                    'to_status'         => $newStatus,
                    'performed_by'      => $request->user()->id,
                    'performed_at'      => now(),
                    'comment'           => $rejectionReason,
                    'metadata'          => [
                        'performed_by_name' => $request->user()->name,
                        'performed_by_role' => $request->user()->role,
                        'rejection_reason'  => $rejectionReason,
                    ],
                ]);
            }

            // Trigger deaktivasi guru untuk SK Pemberhentian yang disetujui
            if ($oldStatus !== $newStatus
                && $newStatus === 'approved'
                && $skDocument->jenis_sk === 'SK Pemberhentian'
            ) {
                $freshSk = $skDocument->fresh()->load('teacher');
                $this->pemberhentianService->onApproved($freshSk, $request->user());
            }

            // Trigger perubahan status untuk SK Perubahan Status yang disetujui
            if ($oldStatus !== $newStatus
                && $newStatus === 'approved'
                && $skDocument->jenis_sk === 'SK Perubahan Status'
            ) {
                $freshSk = $skDocument->fresh()->load('teacher');
                $this->perubahanStatusService->onApproved($freshSk, $request->user());
            }

            // Sync profil kepala madrasah ke tabel schools setelah SK Kamad disetujui
            if ($oldStatus !== $newStatus && $newStatus === 'approved' && $skDocument->school_id) {
                $this->maybeSyncHeadmasterProfile($skDocument->fresh()->load('teacher'));
            }

            // Invalidate dashboard cache when SK status changes
            if ($oldStatus !== $skDocument->status && $skDocument->school_id) {
                $this->dashboardCacheService->invalidateForSchool($skDocument->school_id);
            }

            return response()->json($skDocument->fresh());
        } catch (\Illuminate\Database\QueryException $e) {
            if ($e->getCode() == '23505') { // Postgres Unique violation
                \Illuminate\Support\Facades\Log::warning('[SkDocument] Duplicate nomor_sk on update', \App\Support\ErrorSanitizer::logContext($e, $request));
                return response()->json([
                    'message' => 'Gagal memperbarui SK. Nomor SK sudah digunakan oleh dokumen lain.',
                ], 400);
            }
            throw $e;
        }
    }

    public function destroy(Request $request, SkDocument $skDocument): JsonResponse
    {
        $user = $request->user();
        if ($user && ! in_array($user->role, ['super_admin', 'admin_yayasan'], true)) {
            if ((int) $skDocument->school_id !== (int) $user->school_id) {
                return response()->json([
                    'message' => 'Akses ditolak: Anda tidak memiliki izin untuk menghapus atau mengarsipkan dokumen SK madrasah lain.',
                ], 403);
            }
        }

        $skDocument->update(['status' => 'archived', 'archived_at' => now()]);

        ActivityLog::log(
            description: "SK {$skDocument->nomor_sk} ({$skDocument->nama}) diarsipkan",
            event: 'archive_sk',
            logName: 'sk',
            subject: $skDocument,
            causer: $request->user(),
            schoolId: $skDocument->school_id
        );

        return response()->json(['success' => true]);
    }

    /**
     * POST /api/sk-documents/bulk — Batch create
     */
    public function bulkCreate(Request $request): JsonResponse
    {
        $request->validate([
            'documents' => 'required|array',
            'documents.*.nomor_sk' => 'required|string',
            'documents.*.nama' => 'required|string',
            'documents.*.jenis_sk' => 'required|string',
            'documents.*.tanggal_penetapan' => 'required|string',
        ]);

        $created = 0;
        $errors = [];
        $schoolCache = [];
        // Cache teacher lookups per school to avoid redundant queries
        $teacherCache = [];

        foreach ($request->documents as $doc) {
            try {
                $schoolId = null;
                if (isset($doc['unit_kerja'])) {
                    $schoolId = $schoolCache[$doc['unit_kerja']]
                        ?? ($schoolCache[$doc['unit_kerja']] = School::where('nama', $doc['unit_kerja'])->value('id'));
                }

                // Resolve teacher_id by matching name (case-insensitive, trimmed) within the same school.
                // This ensures TTL/TMT/NIM are available when the SK document is displayed.
                $teacherId = null;
                if (!empty($doc['nama']) && $schoolId) {
                    $cacheKey = $schoolId . '|' . mb_strtolower(trim($doc['nama']));
                    if (!array_key_exists($cacheKey, $teacherCache)) {
                        $teacherCache[$cacheKey] = Teacher::withoutGlobalScope(\App\Models\Scopes\TenantScope::class)
                            ->whereRaw('LOWER(TRIM(nama)) = ?', [mb_strtolower(trim($doc['nama']))])
                            ->where('school_id', $schoolId)
                            ->whereNull('deleted_at')
                            ->value('id');
                    }
                    $teacherId = $teacherCache[$cacheKey];
                }

                $existing = SkDocument::where('nomor_sk', $doc['nomor_sk'])->first();
                if (! $existing) {
                    SkDocument::create(array_merge($doc, [
                        'school_id' => $schoolId,
                        'teacher_id' => $teacherId,
                        'status' => $doc['status'] ?? 'active',
                        'created_by' => $request->user()->email,
                    ]));
                    $created++;
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('[SkDocument] bulkCreate row failed', \App\Support\ErrorSanitizer::logContext($e, $request, [
                    'nomor' => $doc['nomor_sk'] ?? null,
                ]));
                $errors[] = ['nomor' => $doc['nomor_sk'], 'error' => \App\Support\ErrorSanitizer::safeRowError($e, 'Gagal menyimpan dokumen SK.')];
            }
        }

        ActivityLog::log(
            description: "Bulk import SK: {$created} dokumen dibuat" . (count($errors) ? ', ' . count($errors) . ' gagal' : ''),
            event: 'bulk_create_sk',
            logName: 'sk',
            causer: $request->user()
        );

        return response()->json(['count' => $created, 'errors' => $errors]);
    }

    /**
     * PATCH /api/sk-documents/batch-status — Batch approve / reject
     */
    public function batchUpdateStatus(BatchUpdateStatusRequest $request, SkBatchApprovalService $service): JsonResponse
    {
        $validated = $request->validated();

        return response()->json($service->batchUpdateStatus(
            $validated['ids'],
            $validated['status'],
            $validated['rejection_reason'] ?? null,
            $request->user()
        ));
    }

    /**
     * GET /api/sk-documents/revisions
     */
    public function revisions(Request $request): JsonResponse
    {
        $query = SkDocument::withRevisions()->with('teacher');

        $revisions = $query->orderByDesc('created_at')->take(100)->get();

        return response()->json($revisions);
    }

    /**
     * POST /api/sk-documents/submit-request
     * Submit single SK request (individual)
*/
    public function submitRequest(Request $request, ?SkSubmissionService $service = null): JsonResponse
    {
        $formRequest = new SubmitSkRequest();
        $validated = $request->validate($formRequest->rules());
        $service ??= app(SkSubmissionService::class);
        $result = $service->submitRequest($validated, $request->all(), $request->user());

        return response()->json($result['body'], $result['status']);
    }

    /**
     * POST /api/sk-documents/bulk-request
     * Submit bulk SK requests from Excel
     */
    public function bulkRequest(Request $request, ?SkSubmissionService $service = null): JsonResponse
    {
        $formRequest = new BulkSkRequest();
        $validated = $request->validate($formRequest->rules(), $formRequest->messages());
        $service ??= app(SkSubmissionService::class);
        $result = $service->bulkRequest($validated, $request->all(), $request->user());

        return response()->json($result['body'], $result['status']);
    }


    /**
     * GET /api/sk-documents/count
     */
    public function countByStatus(Request $request): JsonResponse
    {
        $query = SkDocument::query();

        if ($request->status) {
            $query->byStatus($request->status);
        }
        if ($request->jenis_sk) {
            $query->byJenis($request->jenis_sk);
        }

        return response()->json(['count' => $query->count()]);
    }

    /**
     * Generate the next available REQ/{year}/NNNN nomor_sk.
     *
     * Uses MAX() to find the current highest sequence in one query, then
     * returns the next value. The caller should catch UniqueConstraintViolation
     * and call this again if a race condition occurs.
     */
    public static function nextNomorSk(int $year): string
    {
        $maxSeq = SkDocument::withoutTenantScope()
            ->whereYear('created_at', $year)
            ->where('nomor_sk', 'like', "REQ/{$year}/%")
            ->pluck('nomor_sk')
            ->map(fn($n) => (int) substr($n, strlen("REQ/{$year}/")))
            ->max() ?? 0;

        return 'REQ/' . $year . '/' . str_pad($maxSeq + 1, 4, '0', STR_PAD_LEFT);
    }

    /**
     * POST /api/sk-documents/reserve-nomor
     *
     * Atomically fetch the current MAX nomor urut SK resmi (format NNNN/...)
     * for the given year and return the next starting sequence number.
     *
     * Uses a PostgreSQL advisory lock so that concurrent requests from different
     * browser sessions cannot read the same MAX simultaneously.
     *
     * The frontend MUST call this right before starting a generation batch,
     * NOT on page mount — to ensure the freshest MAX is used.
     *
     * Request body: { year?: number, count?: number }
     * Response:     { next_nomor: number, next_nomor_str: string, year: number }
     */
    public function reserveNomor(Request $request): JsonResponse
    {
        $year  = (int) ($request->input('year') ?? now()->year);
        $count = max(1, (int) ($request->input('count') ?? 1));

        // PostgreSQL advisory lock key derived from year — prevents concurrent reads
        // of the same MAX value. The lock is released automatically when the
        // transaction ends (even on error).
        $lockKey = 20260000 + $year; // e.g. 20262026

        $nextSeq = DB::transaction(function () use ($year, $lockKey) {
            // Acquire session-level advisory lock (blocks concurrent reads of the same MAX value).
            // Only available on PostgreSQL — skip silently on other drivers (e.g. SQLite in tests).
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("SELECT pg_advisory_xact_lock(?)", [$lockKey]);
            }

            // Fetch all official nomor SK for this year, extract sequence in PHP.
            // Avoids SPLIT_PART / regex casting which can throw on unexpected formats.
            $nomorList = SkDocument::withoutTenantScope()
                ->whereNull('deleted_at')
                ->where('nomor_sk', 'like', "%/{$year}")
                ->whereRaw("nomor_sk NOT LIKE 'REQ/%'")
                ->pluck('nomor_sk');

            $maxSeq = $nomorList->map(function ($nomor) {
                $parts = explode('/', $nomor);
                $first = $parts[0] ?? '';
                return is_numeric($first) ? (int) $first : 0;
            })->max() ?? 0;

            return $maxSeq + 1;
        });

        return response()->json([
            'next_nomor'     => $nextSeq,
            'next_nomor_str' => str_pad($nextSeq, 4, '0', STR_PAD_LEFT),
            'year'           => $year,
            'reserved_count' => $count,
        ]);
    }

    /**
     * Find the operator user who submitted the SK.
     * Primary: lookup by email in created_by field.
     * Fallback: find active operator for the same school.
     */
    private function findSkOperator(SkDocument $sk): ?User
    {
        // Primary: lookup by email stored in created_by
        if (!empty($sk->created_by)) {
            $user = User::where('email', $sk->created_by)->first();
            if ($user) return $user;
        }

        // Fallback: find active operator for the same school
        if ($sk->school_id) {
            return User::where('role', 'operator')
                ->where('school_id', $sk->school_id)
                ->first();
        }

        return null;
    }

    /**
     * Detects whether a submission document belongs to a PNS/ASN civil servant.
     *
     * Detection criteria (either is sufficient):
     *   1. status_kepegawaian or status field is exactly "pns" or "asn" (case-insensitive),
     *      OR starts with "pns" / "asn" as a whole word (e.g. "PNS Aktif").
     *      "Non PNS" / "Non-PNS" are explicitly NOT treated as PNS.
     *   2. nip field contains exactly 18 digits (standard Indonesian PNS NIP format)
     *
     * SK for PNS is issued by the government, not by LP Ma'arif NU.
     * PNS submissions must be rejected at intake to prevent erroneous SK issuance.
     */
    private function isPns(array $doc): bool
    {
        $status = strtolower(trim($doc['status_kepegawaian'] ?? $doc['status'] ?? ''));
        $nip    = preg_replace('/\D/', '', $doc['nip'] ?? '');

        // Match "pns" or "asn" as a whole word at the START of the status string.
        // This correctly rejects "pns", "pns aktif", "asn" but accepts "non pns", "non-pns".
        $isPnsByStatus = (bool) preg_match('/^(pns|asn)\b/', $status);

        return $isPnsByStatus || strlen($nip) === 18;
    }

    /**
     * Jika SK yang baru disetujui adalah SK Kepala Madrasah (jenis_sk mengandung 'kamad'),
     * update otomatis profil kepala madrasah di tabel schools:
     *   - kepala_madrasah        ← nama guru dari SK
     *   - kepala_nim             ← nomor_induk_maarif guru (jika ada)
     *   - kepala_nuptk           ← nuptk guru (jika ada)
     *   - kepala_jabatan_mulai   ← tanggal_penetapan SK
     *   - kepala_jabatan_selesai ← tanggal_penetapan + 4 tahun
     */
    private function maybeSyncHeadmasterProfile(\App\Models\SkDocument $sk): void
    {
        // Hanya untuk SK Kamad / Kepala Madrasah (semua varian: kamad, kamad_nonpns, kamad_pns, kamad_plt, kepala madrasah, dll.)
        $jenis = strtolower($sk->jenis_sk ?? '');
        if (!str_contains($jenis, 'kamad') && !str_contains($jenis, 'kepala')) {
            return;
        }

        if (!$sk->school_id || !$sk->tanggal_penetapan) {
            return;
        }

        $school = \App\Models\School::find($sk->school_id);
        if (!$school) {
            return;
        }

        // Hitung jabatan_selesai = tanggal_penetapan + 4 tahun
        try {
            $mulai   = \Carbon\Carbon::parse($sk->tanggal_penetapan);
            $selesai = $mulai->copy()->addYears(4);
        } catch (\Throwable) {
            return;
        }

        // Ambil NIM, NUPTK, dan No WA dari relasi teacher jika tersedia
        $teacher = $sk->relationLoaded('teacher') ? $sk->teacher : \App\Models\Teacher::find($sk->teacher_id);

        $school->update([
            'kepala_madrasah'        => $sk->nama,
            'kepala_nim'             => ($teacher?->nomor_induk_maarif) ?: $school->kepala_nim,
            'kepala_nuptk'           => ($teacher?->nuptk) ?: $school->kepala_nuptk,
            'kepala_whatsapp'        => ($teacher?->phone_number) ?: $school->kepala_whatsapp,
            'kepala_jabatan_mulai'   => $mulai->toDateString(),
            'kepala_jabatan_selesai' => $selesai->toDateString(),
        ]);

        \Log::info("Headmaster profile synced for school #{$sk->school_id} from SK #{$sk->id}", [
            'nama'            => $sk->nama,
            'jabatan_mulai'   => $mulai->toDateString(),
            'jabatan_selesai' => $selesai->toDateString(),
        ]);
    }

    /**
     * Helper to detect jenjang from school name if not available in DB
     */
    private function detectJenjang(?School $school, string $namaUnitKerja): string
    {
        if ($school && $school->jenjang) {
            $jenjang = strtoupper($school->jenjang);
            if (!empty($jenjang)) return $jenjang;
        }

        $nama = strtoupper($namaUnitKerja);
        if (preg_match('/\bMI\b|MADRASAH IBTIDAIYAH|IBTIDAIYAH/', $nama)) return 'MI';
        if (preg_match('/\bSD\b|SEKOLAH DASAR/', $nama)) return 'SD';
        if (preg_match('/MTS|MT S|MADRASAH TSANAWIYAH|TSANAWIYAH/', $nama)) return 'MTS';
        if (preg_match('/\bSMP\b|SEKOLAH MENENGAH PERTAMA/', $nama)) return 'SMP';
        if (preg_match('/\bMA\b\s|MADRASAH ALIYAH/', $nama)) return 'MA';
        if (preg_match('/\bSMA\b|SEKOLAH MENENGAH ATAS/', $nama)) return 'SMA';
        if (preg_match('/\bSMK\b|SEKOLAH MENENGAH KEJURUAN/', $nama)) return 'SMK';
        if (preg_match('/\bRA\b|\bR A\b|RAUDHATUL|RAUDATUL|TK\b|TAMAN KANAK|PAUD\b|\bBA\b|BUSTHANUL|BUSTANUL/', $nama)) return 'RA';

        return 'UNKNOWN';
    }
}

