<?php

namespace App\Services;

use App\Models\Teacher;
use App\Models\User;
use App\Support\ErrorSanitizer;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TeacherImportCommitService
{
    private NormalizationService $normalizationService;

    public function __construct(
        protected StrictDateValidationService $strictDateValidationService,
        ?NormalizationService $normalizationService = null,
    ) {
        $this->normalizationService = $normalizationService ?? app(NormalizationService::class);
    }

    /**
     * Commit verified teacher import rows with canonical Cache locks, PostgreSQL
     * transaction-scoped advisory locks, strict identity resolution, and atomic rollback.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function commit(array $teachers, ?User $user): array
    {
        $isOperator = (bool) $user?->isOperator();
        $operatorSchoolId = (int) ($user?->school_id ?? 0);

        $commitValidation = $this->strictDateValidationService->validateCommitRows(
            $teachers,
            $user?->id,
            $user?->school_id
        );
        $dateErrors = $commitValidation['errors'];
        if (! empty($dateErrors)) {
            return [
                'status' => 422,
                'body' => [
                    'success' => false,
                    'message' => $this->strictDateValidationService->formatErrorMessage($dateErrors),
                    'errors' => $dateErrors,
                    'date_errors' => $dateErrors,
                ],
            ];
        }

        $normalizedByIndex = $commitValidation['normalized_by_index'];
        $lockTargets = $this->resolveCommitLockTargets($teachers, $isOperator, $operatorSchoolId);

        try {
            return $this->withCommitLocks($lockTargets, function () use (
                $teachers,
                $user,
                $isOperator,
                $operatorSchoolId,
                $normalizedByIndex,
                $lockTargets
            ): array {
                $created = 0;
                $updated = 0;

                if (DB::getDriverName() === 'sqlite' && config('database.connections.sqlite.database') !== ':memory:') {
                    DB::statement('PRAGMA busy_timeout = 10000');
                }

                DB::beginTransaction();
                try {
                    if (DB::getDriverName() === 'pgsql') {
                        $pgLockTimeoutSec = max(1, (int) config('app.import_commit_lock_block_seconds', 15));
                        DB::statement("SET LOCAL lock_timeout = '{$pgLockTimeoutSec}s'");

                        foreach ($lockTargets['school_ids'] as $sid) {
                            $advisoryKey = 7100000000 + (int) $sid;
                            DB::statement('SELECT pg_advisory_xact_lock(?)', [$advisoryKey]);
                        }
                        foreach ($lockTargets['nims'] as $nimKey) {
                            DB::statement("SELECT pg_advisory_xact_lock(7101, hashtext('teacher_nim:' || CAST(? AS text)))", [$nimKey]);
                        }
                        foreach ($lockTargets['nuptks'] as $nuptkKey) {
                            DB::statement("SELECT pg_advisory_xact_lock(7102, hashtext('teacher_nuptk:' || CAST(? AS text)))", [$nuptkKey]);
                        }
                    }

                    foreach ($teachers as $idx => $row) {
                        $payload = $row['payload'] ?? [];
                        $action = $row['action'] ?? 'INSERT';
                        $targetId = $row['target_id'] ?? null;

                        if (array_key_exists('nuptk', $payload)) {
                            $payload['nuptk'] = $this->normalizationService->normalizeNuptk(
                                $payload['nuptk'] !== null ? (string) $payload['nuptk'] : null
                            );
                        }

                        if (! empty($normalizedByIndex[$idx])) {
                            foreach ($normalizedByIndex[$idx] as $dateKey => $isoDate) {
                                $payload[$dateKey] = $isoDate;
                            }
                        }

                        if ($isOperator) {
                            $payload['school_id'] = $operatorSchoolId;
                            unset($payload['is_verified'], $payload['is_sk_generated'], $payload['deleted_at']);
                        }

                        if ($action === 'INSERT' || ($action === 'MANUAL' && ! $targetId)) {
                            $resolution = $this->resolveExistingTeacherForCommit($payload, $isOperator, $operatorSchoolId);

                            if ($resolution['status'] === 'forbidden') {
                                DB::rollBack();
                                return [
                                    'status' => 403,
                                    'body' => ['success' => false, 'message' => $resolution['message']],
                                ];
                            }

                            if ($resolution['status'] === 'conflict') {
                                DB::rollBack();
                                return [
                                    'status' => 422,
                                    'body' => ['success' => false, 'message' => $resolution['message']],
                                ];
                            }

                            if ($resolution['status'] === 'found' && $resolution['teacher'] instanceof Teacher) {
                                $existingTeacher = $resolution['teacher'];
                                $updatePayload = $payload;
                                if ($isOperator) {
                                    unset($updatePayload['school_id']);
                                }
                                if (! empty($existingTeacher->nomor_induk_maarif)) {
                                    unset($updatePayload['nomor_induk_maarif']);
                                }
                                $existingTeacher->update($updatePayload);
                                $updated++;
                            } else {
                                Teacher::create($payload);
                                $created++;
                            }
                        } elseif ($action === 'UPDATE' || ($action === 'MANUAL' && $targetId)) {
                            $teacher = Teacher::withoutTenantScope()->find($targetId);
                            if ($teacher) {
                                if ($isOperator && (int) $teacher->school_id !== $operatorSchoolId) {
                                    DB::rollBack();
                                    return [
                                        'status' => 403,
                                        'body' => [
                                            'success' => false,
                                            'message' => 'Akses ditolak: Anda tidak memiliki wewenang memperbarui data guru madrasah lain.',
                                        ],
                                    ];
                                }

                                $incomingNim = isset($payload['nomor_induk_maarif']) ? trim((string) $payload['nomor_induk_maarif']) : '';
                                if ($incomingNim !== '' && ! empty($teacher->nomor_induk_maarif) && $teacher->nomor_induk_maarif !== $incomingNim) {
                                    DB::rollBack();
                                    return [
                                        'status' => 422,
                                        'body' => [
                                            'success' => false,
                                            'message' => "Konflik identitas: NIM guru eksisting ({$teacher->nomor_induk_maarif}) tidak boleh ditimpa menjadi {$incomingNim}.",
                                        ],
                                    ];
                                }

                                if ($incomingNim !== '' && $incomingNim !== (string) $teacher->nomor_induk_maarif) {
                                    if ($this->existsOtherTeacherWithIdentifier('nomor_induk_maarif', $incomingNim, (int) $teacher->id)) {
                                        DB::rollBack();
                                        return [
                                            'status' => 422,
                                            'body' => [
                                                'success' => false,
                                                'message' => "Konflik identitas: NIM {$incomingNim} sudah terdaftar pada madrasah/guru lain dan tidak dapat ditimpa.",
                                            ],
                                        ];
                                    }
                                }

                                $incomingNuptk = isset($payload['nuptk']) ? trim((string) $payload['nuptk']) : '';
                                if ($incomingNuptk !== '' && $incomingNuptk !== (string) $teacher->nuptk) {
                                    if ($this->existsOtherTeacherWithIdentifier('nuptk', $incomingNuptk, (int) $teacher->id)) {
                                        DB::rollBack();
                                        return [
                                            'status' => 422,
                                            'body' => [
                                                'success' => false,
                                                'message' => "Konflik identitas: NUPTK {$incomingNuptk} sudah terdaftar pada madrasah/guru lain.",
                                            ],
                                        ];
                                    }
                                }

                                if (isset($payload['nama'])) {
                                    unset($payload['nama']);
                                }
                                if ($isOperator) {
                                    unset($payload['school_id']);
                                }
                                $teacher->update($payload);
                                $updated++;
                            }
                        }
                    }

                    DB::commit();

                    return [
                        'status' => 200,
                        'body' => [
                            'success' => true,
                            'summary' => "Berhasil: $created Ditambahkan, $updated Diperbarui.",
                        ],
                    ];
                } catch (\Throwable $e) {
                    if (DB::transactionLevel() > 0) {
                        DB::rollBack();
                    }

                    if ($this->isLockTimeoutException($e)) {
                        Log::warning('TeacherImportCommitService lock timeout inside transaction', [
                            'user_id' => $user?->id,
                            'school_id' => $user?->school_id,
                            'exception' => get_class($e),
                            'message' => ErrorSanitizer::redact($e->getMessage()),
                        ]);

                        return [
                            'status' => 409,
                            'body' => [
                                'success' => false,
                                'message' => 'Sistem sedang memproses data untuk madrasah terkait. Silakan coba beberapa saat lagi.',
                                'code' => 'LOCK_TIMEOUT',
                            ],
                        ];
                    }

                    if ($this->isUniqueConstraintViolation($e)) {
                        Log::warning('TeacherImportCommitService unique constraint conflict', [
                            'user_id' => $user?->id,
                            'school_id' => $user?->school_id,
                            'exception' => get_class($e),
                            'message' => ErrorSanitizer::redact($e->getMessage()),
                        ]);

                        return [
                            'status' => 422,
                            'body' => [
                                'success' => false,
                                'message' => 'Konflik identitas: NIM atau NUPTK sudah terdaftar pada madrasah lain dan tidak dapat diduplikasi.',
                            ],
                        ];
                    }

                    Log::error('TeacherImportCommitService failed', [
                        'user_id' => $user?->id,
                        'school_id' => $user?->school_id,
                        'exception' => get_class($e),
                        'message' => ErrorSanitizer::redact($e->getMessage()),
                        'file' => $e->getFile(),
                        'line' => $e->getLine(),
                    ]);

                    return [
                        'status' => 500,
                        'body' => [
                            'success' => false,
                            'message' => 'Terjadi kesalahan saat menyimpan data guru. Seluruh perubahan telah dibatalkan. Silakan coba lagi atau hubungi administrator.',
                        ],
                    ];
                }
            });
        } catch (LockTimeoutException $e) {
            Log::warning('TeacherImportCommitService cache lock timeout', [
                'user_id' => $user?->id,
                'school_id' => $user?->school_id,
                'schools' => $lockTargets['school_ids'],
                'message' => ErrorSanitizer::redact($e->getMessage()),
            ]);

            return [
                'status' => 409,
                'body' => [
                    'success' => false,
                    'message' => 'Sistem sedang memproses data untuk madrasah terkait. Silakan coba beberapa saat lagi.',
                    'code' => 'LOCK_TIMEOUT',
                ],
            ];
        }
    }

    /**
     * @return array{school_ids: array<int, int>, nims: array<int, string>, nuptks: array<int, string>}
     */
    private function resolveCommitLockTargets(array $rows, bool $isOperator, int $operatorSchoolId): array
    {
        $schoolIds = [];
        $nims = [];
        $nuptks = [];

        if ($isOperator) {
            $schoolIds[$operatorSchoolId] = $operatorSchoolId;
        } else {
            $targetIdsToResolve = [];
            foreach ($rows as $row) {
                $payload = is_array($row['payload'] ?? null) ? $row['payload'] : [];
                $hasPayloadSchool = isset($payload['school_id']) && is_numeric($payload['school_id']);
                $targetId = $row['target_id'] ?? null;
                if (! $hasPayloadSchool && is_numeric($targetId)) {
                    $targetIdsToResolve[(int) $targetId] = (int) $targetId;
                }
            }

            $targetSchoolMap = [];
            if (! empty($targetIdsToResolve)) {
                $targetSchoolMap = Teacher::withoutTenantScope()
                    ->whereIn('id', array_values($targetIdsToResolve))
                    ->pluck('school_id', 'id')
                    ->all();
            }

            foreach ($rows as $row) {
                $payload = is_array($row['payload'] ?? null) ? $row['payload'] : [];
                $targetId = $row['target_id'] ?? null;

                if (isset($payload['school_id']) && is_numeric($payload['school_id'])) {
                    $sid = (int) $payload['school_id'];
                } elseif (is_numeric($targetId) && array_key_exists((int) $targetId, $targetSchoolMap) && $targetSchoolMap[(int) $targetId] !== null) {
                    $sid = (int) $targetSchoolMap[(int) $targetId];
                } else {
                    $sid = 0;
                }
                $schoolIds[$sid] = $sid;
            }

            if (empty($schoolIds)) {
                $schoolIds[0] = 0;
            }
        }

        foreach ($rows as $row) {
            $payload = is_array($row['payload'] ?? null) ? $row['payload'] : [];
            $nim = isset($payload['nomor_induk_maarif']) ? trim((string) $payload['nomor_induk_maarif']) : '';
            if ($nim !== '') {
                $nims[$nim] = $nim;
            }
            $nuptk = isset($payload['nuptk'])
                ? ($this->normalizationService->normalizeNuptk((string) $payload['nuptk']) ?? '')
                : '';
            if ($nuptk !== '') {
                $nuptks[$nuptk] = $nuptk;
            }
        }

        $sortedSchools = array_values($schoolIds);
        sort($sortedSchools, SORT_NUMERIC);

        $sortedNims = array_values($nims);
        sort($sortedNims, SORT_STRING);

        $sortedNuptks = array_values($nuptks);
        sort($sortedNuptks, SORT_STRING);

        return [
            'school_ids' => $sortedSchools,
            'nims' => $sortedNims,
            'nuptks' => $sortedNuptks,
        ];
    }

    private function withCommitLocks(array $lockTargets, callable $callback): mixed
    {
        $storeName = config('cache.default');
        if ($storeName === 'array' && DB::getDriverName() === 'sqlite' && config('database.connections.sqlite.database') !== ':memory:') {
            $storeName = 'file';
        }

        $cacheRepo = Cache::store($storeName);
        $ttlSeconds = max(60, (int) config('app.import_commit_lock_ttl_seconds', 90));
        $blockSeconds = max(1, (int) config('app.import_commit_lock_block_seconds', 15));

        $lockKeys = [];
        foreach ($lockTargets['school_ids'] ?? [] as $sid) {
            $lockKeys[] = "teacher_import_commit:school:{$sid}";
        }
        foreach ($lockTargets['nims'] ?? [] as $nim) {
            $lockKeys[] = "teacher_import_commit:nim:{$nim}";
        }
        foreach ($lockTargets['nuptks'] ?? [] as $nuptk) {
            $lockKeys[] = "teacher_import_commit:nuptk:{$nuptk}";
        }

        $acquiredLocks = [];

        try {
            foreach ($lockKeys as $lockKey) {
                $lock = $cacheRepo->lock($lockKey, $ttlSeconds);
                $lock->block($blockSeconds);
                $acquiredLocks[] = $lock;
            }

            return $callback();
        } finally {
            foreach (array_reverse($acquiredLocks) as $lock) {
                try {
                    $lock->release();
                } catch (\Throwable) {
                    // Best-effort release
                }
            }
        }
    }

    private function isUniqueConstraintViolation(\Throwable $e): bool
    {
        if ($e instanceof UniqueConstraintViolationException) {
            return true;
        }

        $current = $e;
        while ($current !== null) {
            $code = (string) $current->getCode();
            if ($code === '23505') {
                return true;
            }
            if (($current instanceof \PDOException || $current instanceof QueryException)
                && is_array($current->errorInfo ?? null)
                && ($current->errorInfo[0] ?? null) === '23505'
            ) {
                return true;
            }
            $current = $current->getPrevious();
        }

        return false;
    }

    private function isLockTimeoutException(\Throwable $e): bool
    {
        $current = $e;
        while ($current !== null) {
            if ($current instanceof LockTimeoutException) {
                return true;
            }
            $code = (string) $current->getCode();
            if ($code === '55P03') {
                return true;
            }
            if (($current instanceof \PDOException || $current instanceof QueryException)
                && is_array($current->errorInfo ?? null)
                && ($current->errorInfo[0] ?? null) === '55P03'
            ) {
                return true;
            }
            $current = $current->getPrevious();
        }

        return false;
    }

    private function existsOtherTeacherWithIdentifier(string $column, string $value, ?int $excludeTeacherId = null): bool
    {
        if (! in_array($column, ['nomor_induk_maarif', 'nuptk'], true)) {
            return false;
        }

        $mainQuery = Teacher::withoutTenantScope()->where($column, $value);
        if ($excludeTeacherId !== null) {
            $mainQuery->where('id', '!=', $excludeTeacherId);
        }
        if ($mainQuery->exists()) {
            return true;
        }

        if (DB::getDriverName() === 'pgsql') {
            $row = DB::selectOne(
                'SELECT public.teacher_identifier_exists(?, ?, ?) AS exists_flag',
                [$column, $value, $excludeTeacherId]
            );

            return (bool) ($row?->exists_flag ?? false);
        }

        return false;
    }

    /**
     * @return array{status: 'found'|'not_found'|'conflict'|'forbidden', teacher: ?Teacher, message: ?string}
     */
    private function resolveExistingTeacherForCommit(array $payload, bool $isOperator, int $operatorSchoolId): array
    {
        $schoolId = isset($payload['school_id']) && $payload['school_id'] !== '' ? (int) $payload['school_id'] : null;
        $nim = isset($payload['nomor_induk_maarif']) && trim((string) $payload['nomor_induk_maarif']) !== '' ? trim((string) $payload['nomor_induk_maarif']) : null;
        $nuptk = isset($payload['nuptk']) && trim((string) $payload['nuptk']) !== '' ? trim((string) $payload['nuptk']) : null;
        $nip = isset($payload['nip']) && trim((string) $payload['nip']) !== '' ? trim((string) $payload['nip']) : null;
        $nama = isset($payload['nama']) && trim((string) $payload['nama']) !== '' ? trim((string) $payload['nama']) : null;
        $dob = isset($payload['tanggal_lahir']) && trim((string) $payload['tanggal_lahir']) !== '' ? trim((string) $payload['tanggal_lahir']) : null;

        if ($nim !== null) {
            $sameSchoolQuery = Teacher::withoutTenantScope()->where('nomor_induk_maarif', $nim);
            if ($schoolId !== null) {
                $sameSchoolQuery->where('school_id', $schoolId);
            } else {
                $sameSchoolQuery->whereNull('school_id');
            }
            if ($found = $sameSchoolQuery->first()) {
                return ['status' => 'found', 'teacher' => $found, 'message' => null];
            }

            if ($this->existsOtherTeacherWithIdentifier('nomor_induk_maarif', $nim)) {
                return [
                    'status' => 'conflict',
                    'teacher' => null,
                    'message' => "Konflik identitas: NIM {$nim} sudah terdaftar pada madrasah lain dan tidak dapat ditimpa.",
                ];
            }

            return ['status' => 'not_found', 'teacher' => null, 'message' => null];
        }

        if ($nuptk !== null) {
            $q = Teacher::withoutTenantScope()->where('nuptk', $nuptk);
            if ($schoolId !== null) {
                $q->where('school_id', $schoolId);
            } else {
                $q->whereNull('school_id');
            }
            if ($found = $q->first()) {
                if ($isOperator && (int) $found->school_id !== $operatorSchoolId) {
                    return [
                        'status' => 'forbidden',
                        'teacher' => null,
                        'message' => 'Akses ditolak: Anda tidak memiliki wewenang memperbarui data guru madrasah lain.',
                    ];
                }
                return ['status' => 'found', 'teacher' => $found, 'message' => null];
            }

            if ($this->existsOtherTeacherWithIdentifier('nuptk', $nuptk)) {
                return [
                    'status' => 'conflict',
                    'teacher' => null,
                    'message' => "Konflik identitas: NUPTK {$nuptk} sudah terdaftar pada madrasah lain.",
                ];
            }

            return ['status' => 'not_found', 'teacher' => null, 'message' => null];
        }

        if ($nip !== null) {
            $q = Teacher::withoutTenantScope()->where('nip', $nip);
            if ($schoolId !== null) {
                $q->where('school_id', $schoolId);
            } else {
                $q->whereNull('school_id');
            }
            if ($found = $q->first()) {
                if ($isOperator && (int) $found->school_id !== $operatorSchoolId) {
                    return [
                        'status' => 'forbidden',
                        'teacher' => null,
                        'message' => 'Akses ditolak: Anda tidak memiliki wewenang memperbarui data guru madrasah lain.',
                    ];
                }
                return ['status' => 'found', 'teacher' => $found, 'message' => null];
            }

            return ['status' => 'not_found', 'teacher' => null, 'message' => null];
        }

        if ($nama !== null && $schoolId !== null) {
            $sameNameCandidates = Teacher::withoutTenantScope()
                ->where('school_id', $schoolId)
                ->whereRaw('LOWER(nama) = LOWER(?)', [$nama])
                ->get();

            if ($sameNameCandidates->isEmpty()) {
                return ['status' => 'not_found', 'teacher' => null, 'message' => null];
            }

            if ($dob === null) {
                return [
                    'status' => 'conflict',
                    'teacher' => null,
                    'message' => "Identitas guru '{$nama}' ambigu: sudah terdapat guru dengan nama sama di madrasah ini tanpa NIM/NUPTK/NIP atau Tanggal Lahir pembeda. Lengkapi NIM atau Tanggal Lahir terlebih dahulu.",
                ];
            }

            $exactDobMatches = $sameNameCandidates->filter(fn (Teacher $t) => $t->tanggal_lahir === $dob);
            if ($exactDobMatches->count() === 1) {
                return ['status' => 'found', 'teacher' => $exactDobMatches->first(), 'message' => null];
            }
            if ($exactDobMatches->count() > 1) {
                return [
                    'status' => 'conflict',
                    'teacher' => null,
                    'message' => "Identitas guru '{$nama}' ambigu: ditemukan lebih dari satu guru dengan nama dan tanggal lahir sama di madrasah ini. Gunakan NIM untuk membedakan.",
                ];
            }

            $hasMissingDobCandidate = $sameNameCandidates->contains(fn (Teacher $t) => empty($t->tanggal_lahir));
            if ($hasMissingDobCandidate) {
                return [
                    'status' => 'conflict',
                    'teacher' => null,
                    'message' => "Identitas guru '{$nama}' ambigu: terdapat guru eksisting bernama sama tanpa Tanggal Lahir di madrasah ini. Lengkapi NIM untuk menghindari bentrok data.",
                ];
            }

            return ['status' => 'not_found', 'teacher' => null, 'message' => null];
        }

        return ['status' => 'not_found', 'teacher' => null, 'message' => null];
    }
}
