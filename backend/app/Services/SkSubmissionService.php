<?php

namespace App\Services;

use App\Http\Requests\SkDocument\StoreSkPemberhentianRequest;
use App\Jobs\NotifyAdminsOfSkSubmission;
use App\Jobs\ProcessBulkSkSubmission;
use App\Models\ActivityLog;
use App\Models\ApprovalHistory;
use App\Models\Notification;
use App\Models\School;
use App\Models\SkDocument;
use App\Models\Teacher;
use App\Models\User;
use App\Support\ErrorSanitizer;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class SkSubmissionService
{
    public function __construct(
        private NormalizationService $normalizationService,
        private DashboardCacheService $dashboardCacheService,
        private StrictDateValidationService $strictDateValidationService,
    ) {}

    /**
     * Submit single SK request (individual).
     * Returns ['status' => int, 'body' => mixed].
     */
    public function submitRequest(array $data, array $rawInput, User $user): array
    {
        try {
            if (($data['jenis_sk'] ?? '') === 'SK Pemberhentian') {
                $pemberhentianRequest = app(StoreSkPemberhentianRequest::class);
                $pemberhentianRequest->merge($rawInput);
                $pemberhentianRequest->validateResolved();
            }

            $originalUnitKerja = $data['unit_kerja'];
            $originalNama = $data['nama'];

            $data['unit_kerja'] = $this->normalizationService->normalizeSchoolName($data['unit_kerja']);
            $data['nama'] = $this->normalizationService->normalizeTeacherName($data['nama']);

            $normalizationChanges = [];
            if ($originalUnitKerja !== $data['unit_kerja']) {
                $normalizationChanges['unit_kerja'] = [
                    'original' => $originalUnitKerja,
                    'normalized' => $data['unit_kerja'],
                ];
            }
            if ($originalNama !== $data['nama']) {
                $normalizationChanges['nama'] = [
                    'original' => $originalNama,
                    'normalized' => $data['nama'],
                ];
            }

            if ($user->role === 'operator' && $user->school_id === null) {
                return [
                    'status' => 400,
                    'body' => ['message' => 'Akun operator belum terhubung ke sekolah. Hubungi administrator.'],
                ];
            }

            $school = School::whereRaw('LOWER(nama) = LOWER(?)', [$data['unit_kerja']])->first();
            $schoolId = $school?->id;

            if ($user->role === 'operator') {
                $schoolId = $user->school_id;
            }
            $data['school_id'] = $schoolId;

            if ($school === null && $schoolId !== null) {
                $school = School::find($schoolId);
            }

            $data['nama'] = $this->normalizationService->enrichNameFromTeacher($data['nama'], $schoolId);

            $isIncidental = in_array($data['jenis_sk'] ?? '', ['SK Pemberhentian', 'SK Perubahan Status'], true);
            $detectedJenjang = $this->detectJenjang($school, $data['unit_kerja']);
            if (! $isIncidental && in_array($detectedJenjang, ['MI', 'SD', 'MTS', 'SMP', 'MA', 'SMA', 'SMK'])) {
                $isUnlocked = $school && $school->sk_submission_unlocked === true;
                $isLegacyException = stripos($data['unit_kerja'], 'sidaurip') !== false
                    || stripos($data['unit_kerja'], 'mergawati') !== false;

                if (! $isUnlocked && ! $isLegacyException) {
                    return [
                        'status' => 422,
                        'body' => [
                            'message' => "Pengajuan SK untuk jenjang {$detectedJenjang} saat ini sudah ditutup per 1 Juli 2026. "
                                . 'Hubungi LP Ma\'arif NU Cilacap untuk mendapatkan izin pengajuan.',
                        ],
                    ];
                }
            }

            if ($this->isPns($data)) {
                $nomorSk = SkDocument::generateNomorSk();
                $sk = SkDocument::create([
                    'nomor_sk'             => $nomorSk,
                    'nama'                 => $data['nama'],
                    'jenis_sk'             => $data['jenis_sk'],
                    'unit_kerja'           => $data['unit_kerja'],
                    'school_id'            => $schoolId,
                    'surat_permohonan_url' => $data['surat_permohonan_url'],
                    'status'               => 'rejected',
                    'rejection_reason'     => 'PTK berstatus PNS tidak dapat mengajukan SK melalui yayasan.',
                    'created_by'           => $user->email,
                    'tanggal_penetapan'    => $data['tanggal_penetapan'] ?? now()->format('Y-m-d'),
                ]);

                return [
                    'status' => 422,
                    'body' => [
                        'message' => 'Pengajuan ditolak: PTK berstatus PNS tidak dapat mengajukan SK melalui yayasan.',
                        'sk'      => $sk,
                    ],
                ];
            }

            $nowYear = (int) now()->format('Y');
            $activeTahunAjaran = "{$nowYear}/" . ($nowYear + 1);

            $existingPending = SkDocument::where('nama', $data['nama'])
                ->where('jenis_sk', $data['jenis_sk'])
                ->where('school_id', $schoolId)
                ->whereIn('status', ['pending', 'draft'])
                ->where(function ($q) use ($activeTahunAjaran) {
                    $q->where('tahun_ajaran', $activeTahunAjaran)
                      ->orWhereNull('tahun_ajaran');
                })
                ->first();

            if ($existingPending) {
                return [
                    'status' => 422,
                    'body' => [
                        'message' => "Pengajuan SK untuk \"{$data['nama']}\" ({$data['jenis_sk']}) sudah ada dan sedang menunggu persetujuan (No: {$existingPending->nomor_sk}). Tidak bisa mengajukan duplikat untuk tahun ajaran yang sama.",
                        'existing_nomor_sk' => $existingPending->nomor_sk,
                    ],
                ];
            }

            $teacher = null;
            $isPerubahanStatus = ($data['jenis_sk'] ?? '') === 'SK Perubahan Status';

            if (!empty($data['teacher_id'])) {
                $teacher = Teacher::where('id', $data['teacher_id'])->where('school_id', $schoolId)->first();
            }

            $normalizedNuptk = $this->normalizationService->normalizeNuptk($data['nuptk'] ?? null);

            if (!$teacher && !empty($normalizedNuptk)) {
                $teacher = Teacher::where('nuptk', $normalizedNuptk)->first();
            } elseif (!$teacher && !empty($data['nip'])) {
                $teacher = Teacher::where('nip', $data['nip'])->first();
            } elseif (!$teacher) {
                $teacher = Teacher::where('nama', $data['nama'])->where('school_id', $schoolId)->first();
                if (!$teacher) {
                    $bareName = mb_strtoupper(
                        trim($this->normalizationService->parseAcademicDegreesPublic($data['nama'])['name']),
                        'UTF-8'
                    );
                    if ($bareName !== '') {
                        $teacher = Teacher::where(function ($q) use ($bareName) {
                            $q->whereRaw('UPPER(nama) = ?', [$bareName])
                              ->orWhereRaw('UPPER(nama) LIKE ?', [$bareName . ',%']);
                        })
                        ->where('school_id', $schoolId)
                        ->first();
                    }
                }
            }

            $teacherData = [
                'nama' => trim($data['nama']),
                'nuptk' => $normalizedNuptk,
                'nip' => !empty($data['nip']) ? trim($data['nip']) : null,
                'unit_kerja' => trim($data['unit_kerja']),
                'school_id' => $schoolId,
                'jabatan' => $data['jabatan'] ?? null,
                'status' => $data['status_kepegawaian'] ?? 'Draft',
                'is_verified' => false,
            ];

            if ($isPerubahanStatus && $teacher) {
                unset($teacherData['status']);
                $teacherData['nama'] = $teacher->nama;
            }

            $skLamaId = $data['sk_lama_id'] ?? null;
            $nomorSkLama = $data['nomor_sk_lama'] ?? null;
            if ($isPerubahanStatus && empty($skLamaId) && $teacher) {
                $activeOldSk = SkDocument::withoutTenantScope()
                    ->where('teacher_id', $teacher->id)
                    ->whereIn('status', ['approved', 'Approved', 'active', 'Active'])
                    ->latest('id')
                    ->first();
                if ($activeOldSk) {
                    $skLamaId = $activeOldSk->id;
                    $nomorSkLama = $nomorSkLama ?: $activeOldSk->nomor_sk;
                }
            }

            if (!empty($data['tempat_lahir'])) {
                $teacherData['tempat_lahir'] = $this->normalizationService->normalizePlaceOfBirth($data['tempat_lahir']);
            }
            if (!empty($data['tanggal_lahir'])) {
                $teacherData['tanggal_lahir'] = $data['tanggal_lahir'];
            }
            if (!empty($data['pendidikan_terakhir'])) {
                $teacherData['pendidikan_terakhir'] = $data['pendidikan_terakhir'];
            }
            if (!empty($data['tmt'])) {
                $teacherData['tmt'] = $data['tmt'];
            }
            if (!empty($data['nomor_induk_maarif'])) {
                $existingWithNim = Teacher::where('nomor_induk_maarif', $data['nomor_induk_maarif'])->first();
                if ($existingWithNim) {
                    $isSameTeacher = ($teacher && $teacher->id === $existingWithNim->id) ||
                        ($existingWithNim->nama === $teacherData['nama'] && $existingWithNim->school_id === $schoolId);

                    if ($isSameTeacher) {
                        $teacherData['nomor_induk_maarif'] = $data['nomor_induk_maarif'];
                    }
                } else {
                    $teacherData['nomor_induk_maarif'] = $data['nomor_induk_maarif'];
                }
            }

            $nomorSk = SkDocument::generateNomorSk();

            DB::beginTransaction();
            try {
                if ($teacher) {
                    $teacher->update($teacherData);
                } else {
                    $teacher = Teacher::create($teacherData);
                }

                try {
                    $sk = SkDocument::create([
                        'nomor_sk'                      => $nomorSk,
                        'teacher_id'                    => $teacher->id,
                        'nama'                          => $data['nama'],
                        'jenis_sk'                      => $data['jenis_sk'],
                        'unit_kerja'                    => $data['unit_kerja'],
                        'school_id'                     => $schoolId,
                        'jabatan'                       => $data['jabatan'] ?? null,
                        'surat_permohonan_url'          => $data['surat_permohonan_url'],
                        'nomor_permohonan'              => $data['nomor_surat_permohonan'] ?? null,
                        'tanggal_permohonan'            => $data['tanggal_surat_permohonan'] ?? null,
                        'status'                        => 'pending',
                        'created_by'                    => $user->email,
                        'tanggal_penetapan'             => $data['tanggal_penetapan'] ?? now()->format('Y-m-d'),
                        'tahun_ajaran'                  => $activeTahunAjaran,
                        'alasan_pemberhentian'          => $data['alasan_pemberhentian'] ?? null,
                        'keterangan_pemberhentian'      => $data['keterangan_pemberhentian'] ?? null,
                        'tanggal_efektif_pemberhentian' => $data['tanggal_efektif_pemberhentian'] ?? null,
                        'sk_lama_id'                    => $skLamaId,
                        'nomor_sk_lama'                 => $nomorSkLama,
                        'gelar_baru'                    => $data['gelar_baru'] ?? null,
                    ]);
                } catch (UniqueConstraintViolationException $e) {
                    DB::rollBack();
                    $nomorSk = SkDocument::generateNomorSk();
                    DB::beginTransaction();
                    if ($teacher->exists) {
                        $teacher->update($teacherData);
                    } else {
                        $teacher = Teacher::create($teacherData);
                    }
                    $sk = SkDocument::create([
                        'nomor_sk'                      => $nomorSk,
                        'teacher_id'                    => $teacher->id,
                        'nama'                          => $data['nama'],
                        'jenis_sk'                      => $data['jenis_sk'],
                        'unit_kerja'                    => $data['unit_kerja'],
                        'school_id'                     => $schoolId,
                        'jabatan'                       => $data['jabatan'] ?? null,
                        'surat_permohonan_url'          => $data['surat_permohonan_url'],
                        'nomor_permohonan'              => $data['nomor_surat_permohonan'] ?? null,
                        'tanggal_permohonan'            => $data['tanggal_surat_permohonan'] ?? null,
                        'status'                        => 'pending',
                        'created_by'                    => $user->email,
                        'tanggal_penetapan'             => $data['tanggal_penetapan'] ?? now()->format('Y-m-d'),
                        'tahun_ajaran'                  => $activeTahunAjaran,
                        'alasan_pemberhentian'          => $data['alasan_pemberhentian'] ?? null,
                        'keterangan_pemberhentian'      => $data['keterangan_pemberhentian'] ?? null,
                        'tanggal_efektif_pemberhentian' => $data['tanggal_efektif_pemberhentian'] ?? null,
                        'sk_lama_id'                    => $skLamaId,
                        'nomor_sk_lama'                 => $nomorSkLama,
                        'gelar_baru'                    => $data['gelar_baru'] ?? null,
                    ]);
                }

                $logProperties = [];
                if (!empty($normalizationChanges)) {
                    $logProperties['normalization'] = $normalizationChanges;
                }

                ActivityLog::create([
                    'description' => "Pengajuan SK Individual: {$data['nama']} ({$data['unit_kerja']})",
                    'event' => 'submit_sk_request',
                    'log_name' => 'sk',
                    'subject_id' => $sk->id,
                    'subject_type' => get_class($sk),
                    'causer_id' => $user->id,
                    'causer_type' => get_class($user),
                    'school_id' => $schoolId,
                    'properties' => $logProperties,
                ]);

                ApprovalHistory::create([
                    'school_id'     => $schoolId,
                    'document_id'   => $sk->id,
                    'document_type' => 'sk_document',
                    'action'        => 'submit',
                    'from_status'   => null,
                    'to_status'     => 'pending',
                    'performed_by'  => $user->id,
                    'performed_at'  => now(),
                    'comment'       => null,
                    'metadata'      => [
                        'performed_by_name' => $user->name,
                        'performed_by_role' => $user->role,
                    ],
                ]);

                DB::commit();
            } catch (QueryException $e) {
                DB::rollBack();
                Log::error('SK submission transaction failed', [
                    'exception' => $e,
                    'teacher_data' => $teacherData,
                    'sk_data' => $data,
                ]);

                $errorCode = $e->getCode();
                $errorMessage = $e->getMessage();

                if ($errorCode == '23505') {
                    return ['status' => 422, 'body' => ['message' => 'Data guru sudah ada dengan identitas yang sama']];
                } elseif ($errorCode == '23503') {
                    if (strpos($errorMessage, 'teacher_id') !== false) {
                        return ['status' => 422, 'body' => ['message' => 'Data guru tidak valid. Silakan periksa kembali.']];
                    }
                    return ['status' => 422, 'body' => ['message' => 'Data sekolah tidak valid. Hubungi administrator.']];
                } elseif ($errorCode == '23502') {
                    return ['status' => 422, 'body' => ['message' => 'Field wajib tidak boleh kosong. Periksa formulir Anda.']];
                }

                throw $e;
            } catch (\Exception $e) {
                DB::rollBack();
                Log::error('SK submission failed', ['exception' => $e, 'data' => $data]);
                throw $e;
            }

            try {
                NotifyAdminsOfSkSubmission::dispatch(
                    skId: $sk->id,
                    nomorSk: $sk->nomor_sk,
                    jenisSk: $data['jenis_sk'],
                    nama: $data['nama'],
                    unitKerja: $data['unit_kerja'],
                    schoolId: $schoolId
                );
            } catch (\Exception $e) {
                Log::error('Failed to dispatch SK notification', ['exception' => $e, 'sk_id' => $sk->id]);
            }

            if ($schoolId) {
                $this->dashboardCacheService->invalidateForSchool($schoolId);
            }

            return ['status' => 201, 'body' => $sk];
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Unexpected error in submitRequest', [
                'exception'       => $e->getMessage(),
                'exception_class' => get_class($e),
                'file'            => $e->getFile(),
                'line'            => $e->getLine(),
                'user_id'         => $user->id,
                'user_role'       => $user->role,
                'school_id'       => $user->school_id,
                'jenis_sk'        => $rawInput['jenis_sk'] ?? null,
                'unit_kerja'      => $rawInput['unit_kerja'] ?? null,
            ]);

            return [
                'status' => 500,
                'body' => ['message' => 'Gagal menyimpan pengajuan. Silakan coba lagi atau hubungi administrator.'],
            ];
        }
    }

    /**
     * Submit bulk SK requests from Excel (sync for <= 3 rows, queued for > 3 rows).
     * Returns ['status' => int, 'body' => array].
     */
    public function bulkRequest(array $validated, array $rawInput, User $user): array
    {
        Log::info('Bulk SK Request Payload:', ['data' => $rawInput]);

        $detectedHeaders = data_get($rawInput, 'meta.detected_headers');
        if ($detectedHeaders !== null) {
            Log::info('Detected Headers from Frontend:', ['headers' => $detectedHeaders]);
        }

        $documents = $rawInput['documents'] ?? $validated['documents'];
        $dateErrors = $this->strictDateValidationService->validateRows(
            rows: $documents,
            excludedKeys: ['tanggal_permohonan']
        );
        if (!empty($dateErrors)) {
            return [
                'status' => 422,
                'body' => [
                    'success'     => false,
                    'source'      => 'excel',
                    'message'     => $this->strictDateValidationService->formatErrorMessage($dateErrors),
                    'errors'      => $dateErrors,
                    'date_errors' => $dateErrors,
                ],
            ];
        }

        $documentCount = count($documents);

        if ($documentCount <= 3) {
            return [
                'status' => 200,
                'body' => $this->processBulkRequestSync(
                    $documents,
                    $validated['surat_permohonan_url'],
                    $validated['nomor_permohonan'] ?? null,
                    $validated['tanggal_permohonan'] ?? null,
                    $user
                ),
            ];
        }

        ProcessBulkSkSubmission::dispatch(
            documents: $documents,
            suratPermohonanUrl: $validated['surat_permohonan_url'],
            userId: $user->id,
            userEmail: $user->email,
            userSchoolId: $user->school_id,
            userRole: $user->role,
            nomorPermohonan: $validated['nomor_permohonan'] ?? null,
            tanggalPermohonan: $validated['tanggal_permohonan'] ?? null
        );

        return [
            'status' => 202,
            'body' => [
                'success' => true,
                'message' => "Pengajuan {$documentCount} SK sedang diproses di background. Anda akan menerima notifikasi setelah selesai.",
                'queued'  => true,
                'count'   => $documentCount,
            ],
        ];
    }

    private function processBulkRequestSync(
        array $documents,
        string $suratPermohonanUrl,
        ?string $nomorPermohonan,
        ?string $tanggalPermohonan,
        User $user
    ): array {
        $created = 0;
        $skipped = 0;
        $rejectedRows = [];
        $schoolCache = [];
        $schoolObjectCache = [];
        $year = now()->year;

        $prefix = "REQ/{$year}/";
        $seq = SkDocument::withoutTenantScope()
            ->where('nomor_sk', 'like', $prefix . '%')
            ->pluck('nomor_sk')
            ->map(fn ($n) => (int) substr($n, strlen($prefix)))
            ->max() ?? 0;

        foreach ($documents as $doc) {
            try {
                if ($this->isPns($doc)) {
                    $seq++;
                    $nomorSk = 'REQ/' . $year . '/' . str_pad($seq, 4, '0', STR_PAD_LEFT);
                    $createdDoc = SkDocument::create([
                        'nomor_sk'         => $nomorSk,
                        'nama'             => $doc['nama'],
                        'jenis_sk'         => $doc['status_kepegawaian'] ?? $doc['status'] ?? $doc['jenis_sk'] ?? 'PNS',
                        'unit_kerja'       => $doc['unit_kerja'] ?? null,
                        'school_id'        => $user->role === 'operator' ? $user->school_id : null,
                        'status'           => 'rejected',
                        'rejection_reason' => 'PTK berstatus PNS tidak dapat mengajukan SK melalui yayasan.',
                        'created_by'       => $user->email,
                        'tanggal_penetapan'=> now()->format('Y-m-d'),
                    ]);
                    ApprovalHistory::create([
                        'school_id'     => $createdDoc->school_id,
                        'document_id'   => $createdDoc->id,
                        'document_type' => 'sk_document',
                        'action'        => 'reject',
                        'from_status'   => 'pending',
                        'to_status'     => 'rejected',
                        'performed_by'  => $user->id,
                        'performed_at'  => now(),
                        'comment'       => 'Ditolak otomatis oleh sistem',
                        'metadata'      => ['rejection_reason' => 'PTK berstatus PNS tidak dapat mengajukan SK melalui yayasan.'],
                    ]);
                    $skipped++;
                    $rejectedRows[] = [
                        'nama'   => $doc['nama'] ?? 'unknown',
                        'alasan' => 'PTK berstatus PNS tidak dapat mengajukan SK melalui yayasan.',
                    ];
                    continue;
                }

                $doc['unit_kerja'] = $this->normalizationService->normalizeSchoolName($doc['unit_kerja'] ?? null);
                $doc['nama'] = $this->normalizationService->normalizeTeacherName($doc['nama']);

                $schoolIdForEnrich = $user->role === 'operator' ? $user->school_id : null;
                $doc['nama'] = $this->normalizationService->enrichNameFromTeacher($doc['nama'], $schoolIdForEnrich);

                $schoolId = null;
                if ($user->role === 'operator') {
                    $schoolId = $user->school_id;
                    if (empty(trim((string) ($doc['unit_kerja'] ?? '')))) {
                        if (!isset($schoolCache['__operator__'])) {
                            $schoolCache['__operator__'] = School::find($schoolId)?->nama;
                        }
                        $doc['unit_kerja'] = $schoolCache['__operator__'];
                    }
                } elseif (isset($doc['unit_kerja'])) {
                    if (!isset($schoolCache[$doc['unit_kerja']])) {
                        $schoolCache[$doc['unit_kerja']] = School::where('nama', 'ILIKE', $doc['unit_kerja'])->value('id');
                    }
                    $schoolId = $schoolCache[$doc['unit_kerja']];
                }

                if ($user->role === 'operator') {
                    $schoolForCheck = $schoolId
                        ? ($schoolObjectCache[$schoolId] ?? ($schoolObjectCache[$schoolId] = School::find($schoolId)))
                        : null;
                    $detectedJenjangBulk = $this->detectJenjang($schoolForCheck, $doc['unit_kerja'] ?? '');
                    if (in_array($detectedJenjangBulk, ['MI', 'SD', 'MTS', 'SMP', 'MA', 'SMA', 'SMK'])) {
                        $isUnlockedBulk = $schoolForCheck && $schoolForCheck->sk_submission_unlocked === true;
                        $isLegacyExceptionBulk = stripos($doc['unit_kerja'] ?? '', 'sidaurip') !== false
                            || stripos($doc['unit_kerja'] ?? '', 'mergawati') !== false;
                        if (! $isUnlockedBulk && ! $isLegacyExceptionBulk) {
                            $skipped++;
                            $rejectedRows[] = [
                                'nama'   => $doc['nama'] ?? 'unknown',
                                'alasan' => "Pengajuan SK untuk jenjang {$detectedJenjangBulk} ditutup per 1 Juli 2026. Hubungi LP Ma'arif NU Cilacap.",
                            ];
                            continue;
                        }
                    }
                }

                $nowYear = (int) now()->format('Y');
                $activeTahunAjaranBulk = "{$nowYear}/" . ($nowYear + 1);
                $jenisSk = $doc['status_kepegawaian'] ?? $doc['status'] ?? $doc['jenis_sk'] ?? 'GTY';

                $existingPending = SkDocument::where('nama', $doc['nama'])
                    ->where('jenis_sk', $jenisSk)
                    ->where('school_id', $schoolId)
                    ->whereIn('status', ['pending', 'draft'])
                    ->where(function ($q) use ($activeTahunAjaranBulk) {
                        $q->where('tahun_ajaran', $activeTahunAjaranBulk)
                          ->orWhereNull('tahun_ajaran');
                    })
                    ->first();

                if ($existingPending) {
                    $seq++;
                    $nomorSk = 'REQ/' . $year . '/' . str_pad($seq, 4, '0', STR_PAD_LEFT);
                    $createdDoc = SkDocument::create([
                        'nomor_sk'         => $nomorSk,
                        'nama'             => $doc['nama'],
                        'jenis_sk'         => $jenisSk,
                        'unit_kerja'       => $doc['unit_kerja'] ?? null,
                        'school_id'        => $schoolId,
                        'status'           => 'rejected',
                        'rejection_reason' => "Pengajuan sedang menunggu persetujuan (No: {$existingPending->nomor_sk}).",
                        'created_by'       => $user->email,
                        'tanggal_penetapan'=> now()->format('Y-m-d'),
                    ]);
                    ApprovalHistory::create([
                        'school_id'     => $schoolId,
                        'document_id'   => $createdDoc->id,
                        'document_type' => 'sk_document',
                        'action'        => 'reject',
                        'from_status'   => 'pending',
                        'to_status'     => 'rejected',
                        'performed_by'  => $user->id,
                        'performed_at'  => now(),
                        'comment'       => 'Ditolak otomatis oleh sistem',
                        'metadata'      => ['rejection_reason' => "Pengajuan sedang menunggu persetujuan (No: {$existingPending->nomor_sk})."],
                    ]);
                    $skipped++;
                    $rejectedRows[] = [
                        'nama'   => $doc['nama'] ?? 'unknown',
                        'alasan' => "Pengajuan sedang menunggu persetujuan (No: {$existingPending->nomor_sk}).",
                    ];
                    continue;
                }

                $teacherData = ['nama' => $doc['nama'], 'school_id' => $schoolId];

                foreach ([
                    'nuptk', 'nip', 'nomor_induk_maarif', 'unit_kerja',
                    'tempat_lahir', 'tanggal_lahir', 'pendidikan_terakhir',
                    'tmt', 'kecamatan', 'status',
                ] as $field) {
                    if (isset($doc[$field]) && $doc[$field] !== '' && $doc[$field] !== null) {
                        $teacherData[$field] = $doc[$field];
                    }
                }

                foreach (['tanggal_lahir', 'tmt'] as $dateField) {
                    if (isset($teacherData[$dateField]) && is_string($teacherData[$dateField])) {
                        $parsed = $this->strictDateValidationService->parseAndNormalize($teacherData[$dateField]);
                        if (!$parsed) {
                            $parsed = $this->normalizationService->parseIndonesianDate($teacherData[$dateField]);
                        }
                        $teacherData[$dateField] = $parsed;
                    }
                }

                if (isset($teacherData['nuptk'])) {
                    $teacherData['nuptk'] = $this->normalizationService->normalizeNuptk((string) $teacherData['nuptk']);
                }

                if (!empty($teacherData['tempat_lahir'])) {
                    $teacherData['tempat_lahir'] = $this->normalizationService->normalizePlaceOfBirth($teacherData['tempat_lahir']);
                }

                if (isset($teacherData['status'])) {
                    $tmtForStatus = isset($teacherData['tmt']) ? Carbon::parse($teacherData['tmt']) : null;
                    $teacherNameForStatus = $teacherData['nama'] ?? null;
                    $teacherData['status'] = $this->normalizationService->normalizeEmploymentStatus($teacherData['status'], $tmtForStatus, $teacherNameForStatus);
                }

                if (!empty($teacherData['nomor_induk_maarif'])) {
                    $existingNimTeacher = Teacher::withoutTenantScope()
                        ->where('nomor_induk_maarif', $teacherData['nomor_induk_maarif'])
                        ->whereNull('deleted_at')
                        ->first();

                    if ($existingNimTeacher) {
                        $excelBareName = mb_strtoupper(trim($this->normalizationService->parseAcademicDegreesPublic($teacherData['nama'])['name']), 'UTF-8');
                        $dbBareName = mb_strtoupper(trim($this->normalizationService->parseAcademicDegreesPublic($existingNimTeacher->nama)['name']), 'UTF-8');
                        $isSamePerson = ($excelBareName !== '' && $dbBareName !== '' && $excelBareName === $dbBareName)
                            && ($existingNimTeacher->school_id == $schoolId);

                        if (!$isSamePerson) {
                            $seq++;
                            $nomorSk = 'REQ/' . $year . '/' . str_pad($seq, 4, '0', STR_PAD_LEFT);
                            SkDocument::create([
                                'nomor_sk'         => $nomorSk,
                                'nama'             => $doc['nama'],
                                'jenis_sk'         => $doc['status_kepegawaian'] ?? $doc['status'] ?? $doc['jenis_sk'] ?? 'GTY',
                                'unit_kerja'       => $doc['unit_kerja'] ?? null,
                                'school_id'        => $schoolId,
                                'status'           => 'rejected',
                                'rejection_reason' => "NIM {$teacherData['nomor_induk_maarif']} sudah digunakan oleh guru lain ({$existingNimTeacher->nama}).",
                                'created_by'       => $user->email,
                                'tanggal_penetapan'=> now()->format('Y-m-d'),
                            ]);
                            ApprovalHistory::create([
                                'school_id'     => $schoolId,
                                'document_id'   => SkDocument::withoutTenantScope()->where('nomor_sk', $nomorSk)->value('id'),
                                'document_type' => 'sk_document',
                                'action'        => 'reject',
                                'from_status'   => 'pending',
                                'to_status'     => 'rejected',
                                'performed_by'  => $user->id,
                                'performed_at'  => now(),
                                'comment'       => 'Ditolak otomatis oleh sistem',
                                'metadata'      => ['rejection_reason' => 'NIM sudah digunakan guru lain.'],
                            ]);
                            $skipped++;
                            $rejectedRows[] = [
                                'nama'   => $doc['nama'] ?? 'unknown',
                                'alasan' => "NIM {$teacherData['nomor_induk_maarif']} sudah digunakan oleh guru lain ({$existingNimTeacher->nama}).",
                            ];
                            continue;
                        }
                    }
                }

                $teacher = null;
                if (!empty($teacherData['nuptk'])) {
                    $teacher = Teacher::where('nuptk', $teacherData['nuptk'])->first();
                }

                if (!$teacher && !empty($teacherData['nip'])) {
                    $teacher = Teacher::where('nip', $teacherData['nip'])->first();
                }

                if (!$teacher && !empty($teacherData['nomor_induk_maarif'])) {
                    $teacher = Teacher::where('nomor_induk_maarif', $teacherData['nomor_induk_maarif'])->first();
                }

                if ($teacher) {
                    $excelBareName = mb_strtoupper(trim($this->normalizationService->parseAcademicDegreesPublic($teacherData['nama'])['name']), 'UTF-8');
                    $dbBareName = mb_strtoupper(trim($this->normalizationService->parseAcademicDegreesPublic($teacher->nama)['name']), 'UTF-8');

                    if ($excelBareName !== '' && $dbBareName !== '') {
                        similar_text($excelBareName, $dbBareName, $percent);
                        if ($percent < 60) {
                            $teacher = null;
                        }
                    }
                }

                if (!$teacher) {
                    $teacher = Teacher::where('nama', $teacherData['nama'])
                        ->where('school_id', $schoolId)
                        ->first();

                    if (!$teacher) {
                        $bareName = mb_strtoupper(
                            trim($this->normalizationService->parseAcademicDegreesPublic($teacherData['nama'])['name']),
                            'UTF-8'
                        );
                        if ($bareName !== '') {
                            $teacher = Teacher::where(function ($q) use ($bareName) {
                                $q->whereRaw('UPPER(nama) = ?', [$bareName])
                                  ->orWhereRaw('UPPER(nama) LIKE ?', [$bareName . ',%']);
                            })
                            ->where('school_id', $schoolId)
                            ->first();
                        }
                    }
                }

                if ($teacher) {
                    if (empty($teacherData['nomor_induk_maarif']) && !empty($teacher->nomor_induk_maarif)) {
                        $teacherData['nomor_induk_maarif'] = $teacher->nomor_induk_maarif;
                    }
                    if (empty($teacherData['tmt']) && !empty($teacher->tmt)) {
                        $teacherData['tmt'] = $teacher->tmt;
                    }

                    $finalNim = $teacherData['nomor_induk_maarif'] ?? $teacher->nomor_induk_maarif;
                    $finalTmt = $teacherData['tmt'] ?? $teacher->tmt;
                    $rawStatus = mb_strtolower(trim((string) ($doc['status_kepegawaian'] ?? $doc['status'] ?? $doc['jenis_sk'] ?? '')), 'UTF-8');
                    $isTendik = in_array($rawStatus, ['tendik', 'tenaga kependidikan', 'sk tenaga kependidikan'])
                        || str_contains($rawStatus, 'tendik');

                    if (!$isTendik && empty(trim((string) ($finalNim ?? ''))) && empty(trim((string) ($finalTmt ?? '')))) {
                        $seq++;
                        $nomorSk = 'REQ/' . $year . '/' . str_pad($seq, 4, '0', STR_PAD_LEFT);
                        SkDocument::create([
                            'nomor_sk'         => $nomorSk,
                            'nama'             => $doc['nama'],
                            'jenis_sk'         => $doc['status_kepegawaian'] ?? $doc['status'] ?? $doc['jenis_sk'] ?? 'GTY',
                            'unit_kerja'       => $doc['unit_kerja'] ?? null,
                            'school_id'        => $schoolId,
                            'status'           => 'rejected',
                            'rejection_reason' => 'Guru sudah terdaftar tetapi NIM dan TMT belum terisi. Lengkapi data guru terlebih dahulu.',
                            'created_by'       => $user->email,
                            'tanggal_penetapan'=> now()->format('Y-m-d'),
                        ]);
                        $skipped++;
                        $rejectedRows[] = [
                            'nama'   => $doc['nama'] ?? 'unknown',
                            'alasan' => 'Guru sudah terdaftar tetapi NIM dan TMT belum terisi. Lengkapi data guru terlebih dahulu.',
                        ];
                        continue;
                    }

                    $teacher->update($teacherData);
                } else {
                    $teacher = Teacher::create(array_merge(['status' => 'Draft', 'is_verified' => false], $teacherData));
                }

                $nowYearBulk = (int) now()->format('Y');
                $activeTahunAjaranBulk = "{$nowYearBulk}/" . ($nowYearBulk + 1);
                $jenisSk = $doc['status_kepegawaian'] ?? $doc['status'] ?? $doc['jenis_sk'] ?? 'GTY';

                $dupeBulk = SkDocument::where('nama', $doc['nama'])
                    ->where('jenis_sk', $jenisSk)
                    ->where('school_id', $schoolId)
                    ->whereIn('status', ['pending', 'draft'])
                    ->where(function ($q) use ($activeTahunAjaranBulk) {
                        $q->where('tahun_ajaran', $activeTahunAjaranBulk)
                          ->orWhereNull('tahun_ajaran');
                    })
                    ->first();

                if ($dupeBulk) {
                    $skipped++;
                    $rejectedRows[] = [
                        'nama'   => $doc['nama'] ?? 'unknown',
                        'alasan' => "Pengajuan SK sudah ada dan sedang menunggu persetujuan (No: {$dupeBulk->nomor_sk}). Duplikat tidak diperbolehkan untuk tahun ajaran yang sama.",
                    ];
                    continue;
                }

                $seq++;
                $nomorSk = 'REQ/' . $year . '/' . str_pad($seq, 4, '0', STR_PAD_LEFT);

                $rawJenisPengajuan = strtolower(trim($doc['jenis_pengajuan'] ?? ''));
                $jenisPengajuan = 'bulk';
                if (str_contains($rawJenisPengajuan, 'baru')) {
                    $jenisPengajuan = 'new';
                } elseif (str_contains($rawJenisPengajuan, 'perpanjangan')) {
                    $jenisPengajuan = 'renew';
                }

                try {
                    $sk = SkDocument::create([
                        'nomor_sk'             => $nomorSk,
                        'teacher_id'           => $teacher->id,
                        'nama'                 => $doc['nama'],
                        'jenis_sk'             => $jenisSk,
                        'jenis_pengajuan'      => $jenisPengajuan,
                        'unit_kerja'           => $doc['unit_kerja'] ?? null,
                        'school_id'            => $schoolId,
                        'surat_permohonan_url' => $suratPermohonanUrl,
                        'nomor_permohonan'     => $doc['nomor_permohonan'] ?? $nomorPermohonan ?? null,
                        'tanggal_permohonan'   => $doc['tanggal_permohonan'] ?? $tanggalPermohonan ?? null,
                        'status'               => 'pending',
                        'created_by'           => $user->email,
                        'tanggal_penetapan'    => now()->format('Y-m-d'),
                        'tahun_ajaran'         => $activeTahunAjaranBulk,
                    ]);

                    ApprovalHistory::create([
                        'school_id'     => $schoolId,
                        'document_id'   => $sk->id,
                        'document_type' => 'sk_document',
                        'action'        => 'submit',
                        'from_status'   => null,
                        'to_status'     => 'pending',
                        'performed_by'  => $user->id,
                        'performed_at'  => now(),
                        'comment'       => null,
                        'metadata'      => [
                            'performed_by_name' => $user->name,
                            'performed_by_role' => $user->role,
                            'bulk_submission'   => true,
                        ],
                    ]);
                } catch (UniqueConstraintViolationException $e) {
                    $nomorSk = SkDocument::generateNomorSk($year);
                    $seq = (int) explode('/', $nomorSk)[2];
                    $sk = SkDocument::create([
                        'nomor_sk'             => $nomorSk,
                        'teacher_id'           => $teacher->id,
                        'nama'                 => $doc['nama'],
                        'jenis_sk'             => $jenisSk,
                        'jenis_pengajuan'      => $jenisPengajuan,
                        'unit_kerja'           => $doc['unit_kerja'] ?? null,
                        'school_id'            => $schoolId,
                        'surat_permohonan_url' => $suratPermohonanUrl,
                        'nomor_permohonan'     => $doc['nomor_permohonan'] ?? $nomorPermohonan ?? null,
                        'tanggal_permohonan'   => $doc['tanggal_permohonan'] ?? $tanggalPermohonan ?? null,
                        'status'               => 'pending',
                        'created_by'           => $user->email,
                        'tanggal_penetapan'    => now()->format('Y-m-d'),
                        'tahun_ajaran'         => $activeTahunAjaranBulk,
                    ]);

                    ApprovalHistory::create([
                        'school_id'     => $schoolId,
                        'document_id'   => $sk->id,
                        'document_type' => 'sk_document',
                        'action'        => 'submit',
                        'from_status'   => null,
                        'to_status'     => 'pending',
                        'performed_by'  => $user->id,
                        'performed_at'  => now(),
                        'comment'       => null,
                        'metadata'      => [
                            'performed_by_name' => $user->name,
                            'performed_by_role' => $user->role,
                            'bulk_submission'   => true,
                        ],
                    ]);
                }
                $created++;
            } catch (\Throwable $e) {
                $skipped++;
                $rejectedRows[] = [
                    'nama'   => $doc['nama'] ?? 'unknown',
                    'alasan' => ErrorSanitizer::safeRowError($e, 'Gagal memproses pengajuan SK.'),
                ];
                Log::warning('bulkRequest: skip row', [
                    'nama'  => $doc['nama'] ?? 'unknown',
                    'error' => ErrorSanitizer::redact($e->getMessage()),
                ]);
            }
        }

        ActivityLog::create([
            'description' => "Bulk Pengajuan SK: {$created} permohonan dibuat" . ($skipped > 0 ? ", {$skipped} dilewati" : ''),
            'event'       => 'bulk_sk_request',
            'log_name'    => 'sk',
            'causer_id'   => $user->id,
            'causer_type' => get_class($user),
            'school_id'   => $user->school_id,
            'properties'  => ['rejected' => $rejectedRows],
        ]);

        $admins = User::whereIn('role', ['super_admin', 'admin_yayasan'])->get();
        $operatorSchoolName = $user->school_id
            ? (School::find($user->school_id)?->nama ?? 'Unknown')
            : 'Unknown';

        foreach ($admins as $admin) {
            try {
                Notification::create([
                    'user_id'   => $admin->id,
                    'school_id' => $user->school_id,
                    'type'      => 'sk_bulk_submitted',
                    'title'     => '📝 Pengajuan SK Kolektif Baru',
                    'message'   => "Pengajuan SK kolektif dari {$operatorSchoolName}: {$created} permohonan menunggu verifikasi" .
                        ($skipped > 0 ? ", {$skipped} dilewati." : '.'),
                    'is_read'   => false,
                    'metadata'  => [
                        'school_id' => $user->school_id,
                        'total'     => $created + $skipped,
                        'created'   => $created,
                        'skipped'   => $skipped,
                    ],
                ]);
            } catch (\Exception $e) {
                Log::error('processBulkRequestSync: Failed to notify admin', [
                    'admin_id' => $admin->id,
                    'error'    => $e->getMessage(),
                ]);
            }
        }

        $schoolId = $user->school_id;
        if ($schoolId) {
            $this->dashboardCacheService->invalidateForSchool($schoolId);
        }

        return [
            'success'  => true,
            'count'    => $created,
            'skipped'  => $skipped,
            'rejected' => $rejectedRows,
        ];
    }

    public function isPns(array $doc): bool
    {
        $status = strtolower(trim($doc['status_kepegawaian'] ?? $doc['status'] ?? ''));
        $nip    = preg_replace('/\D/', '', $doc['nip'] ?? '');

        $isPnsByStatus = (bool) preg_match('/^(pns|asn)\b/', $status);

        return $isPnsByStatus || strlen($nip) === 18;
    }

    public function detectJenjang(?School $school, string $namaUnitKerja): string
    {
        if ($school && $school->jenjang) {
            $jenjang = strtoupper($school->jenjang);
            if (!empty($jenjang)) {
                return $jenjang;
            }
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
