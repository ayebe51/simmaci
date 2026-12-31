<?php

namespace App\Services;

use App\Models\School;
use App\Models\Teacher;
use App\Models\User;
use App\Support\ErrorSanitizer;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class TeacherImportPreviewService
{
    public function __construct(
        protected NormalizationService $normalizationService,
        protected MatchingService $matchingService,
        protected StrictDateValidationService $strictDateValidationService,
    ) {}

    /**
     * Validate, normalize, match, and HMAC-sign teacher import preview rows.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function preview(array $teachers, ?User $user): array
    {
        $dateErrors = $this->strictDateValidationService->validateRows($teachers);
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

        $previews = [];
        $indexCounter = 0;

        foreach ($teachers as $row) {
            try {
                $parsedData = $this->parseImportRow($row, $user);
                if (empty($parsedData)) {
                    continue;
                }

                $nim = $parsedData['nomor_induk_maarif'] ?? null;
                $namaFile = $parsedData['nama'] ?? '';
                $unitFile = $parsedData['unit_kerja'] ?? '';

                $dbMatches = [];
                if ($nim) {
                    $dbMatches = Teacher::withoutTenantScope()
                        ->where('nomor_induk_maarif', $nim)
                        ->get()
                        ->toArray();
                }

                $potentialMatches = [];
                if (! empty($dbMatches)) {
                    $matchResult = $this->matchingService->determineStatus($dbMatches, $parsedData);
                } else {
                    $nameMatchQuery = Teacher::withoutTenantScope()->whereNull('nomor_induk_maarif');
                    if (! empty($parsedData['school_id'])) {
                        $nameMatchQuery->where('school_id', $parsedData['school_id']);
                    } else {
                        $prefix = substr($namaFile, 0, 4);
                        if (strlen($prefix) >= 3) {
                            $nameMatchQuery->whereRaw('LOWER(nama) LIKE ?', [strtolower($prefix) . '%']);
                        }
                    }
                    $potentialMatches = $nameMatchQuery->get()->toArray();
                    if (! empty($parsedData['tanggal_lahir'])) {
                        $incomingDob = $parsedData['tanggal_lahir'];
                        $potentialMatches = array_values(array_filter(
                            $potentialMatches,
                            fn (array $candidate) => empty($candidate['tanggal_lahir']) || $candidate['tanggal_lahir'] === $incomingDob
                        ));
                    }
                    $matchResult = $this->matchingService->determineStatusByName($potentialMatches, $parsedData);
                }

                $dbNama = '';
                $dbUnit = '';
                if ($matchResult['target_id']) {
                    $targetRow = collect($dbMatches)->firstWhere('id', $matchResult['target_id'])
                        ?? collect($potentialMatches)->firstWhere('id', $matchResult['target_id']);

                    if ($targetRow) {
                        $dbNama = $targetRow['nama'];
                        $dbUnit = $targetRow['unit_kerja'];
                    }
                } elseif (! empty($dbMatches) && $matchResult['status'] === 'TAKEOVER') {
                    $dbNama = $dbMatches[0]['nama'];
                    $dbUnit = $dbMatches[0]['unit_kerja'];
                } elseif (! empty($dbMatches) && $matchResult['status'] === 'KONFLIK') {
                    $dbNama = $dbMatches[0]['nama'] . ' (Ganda)';
                    $dbUnit = $dbMatches[0]['unit_kerja'];
                }

                $signature = $this->strictDateValidationService->signNormalizedDates(
                    $parsedData,
                    $user?->id,
                    $user?->school_id
                );

                $previews[] = [
                    'id' => $indexCounter++,
                    'nim' => $nim,
                    'nama_file' => $namaFile,
                    'nama_db' => $dbNama,
                    'unit_file' => $unitFile,
                    'unit_db' => $dbUnit,
                    'status' => $matchResult['status'],
                    'action' => $matchResult['action'],
                    'message' => $matchResult['message'],
                    'target_id' => $matchResult['target_id'],
                    'payload' => $parsedData,
                    'preview_date_signature' => $signature,
                ];
            } catch (\RuntimeException $e) {
                Log::error('TeacherImportPreviewService signing error', [
                    'user_id' => $user?->id,
                    'school_id' => $user?->school_id,
                    'message' => ErrorSanitizer::redact($e->getMessage()),
                ]);

                return [
                    'status' => 500,
                    'body' => [
                        'success' => false,
                        'message' => 'Konfigurasi keamanan import belum lengkap. Hubungi administrator.',
                    ],
                ];
            } catch (\Exception $e) {
                continue;
            }
        }

        return [
            'status' => 200,
            'body' => ['previews' => $previews],
        ];
    }

    public function parseImportRow(array $row, ?User $user): array
    {
        $allowedFields = [
            'nuptk', 'nama', 'nip', 'jenis_kelamin', 'tempat_lahir', 'tanggal_lahir',
            'pendidikan_terakhir', 'mapel', 'unit_kerja', 'school_id', 'status',
            'phone_number', 'email', 'is_active', 'is_verified',
            'is_certified', 'tmt', 'pdpkpnu', 'kecamatan', 'nomor_induk_maarif',
            'provinsi', 'kabupaten', 'kelurahan',
        ];

        $normalizedRow = [];
        foreach ($row as $key => $value) {
            $cleanKey = preg_replace('/[^a-z0-9]/', '_', trim(strtolower((string) $key)));
            $cleanKey = preg_replace('/_+/', '_', (string) $cleanKey);
            $cleanKey = trim((string) $cleanKey, '_');
            $normalizedRow[$cleanKey] = $value;
        }

        $nim = null;
        foreach ($normalizedRow as $k => $v) {
            if (str_contains($k, 'maarif') || (str_contains($k, 'nomor_induk') && ! str_contains($k, 'pegawai')) || (str_contains($k, 'nim') && ! str_contains($k, 'p'))) {
                $nim = $v;
                break;
            }
        }
        $nimNormalized = $nim ? $this->normalizationService->normalizeNim((string) $nim) : null;
        if ($nimNormalized !== null && ! ctype_digit($nimNormalized)) {
            $nimNormalized = null;
        }
        $normalizedRow['nomor_induk_maarif'] = $nimNormalized;

        $nuptk = null;
        foreach ($normalizedRow as $k => $v) {
            if (str_contains($k, 'nuptk') || str_contains($k, 'n_u_p_t_k') || str_contains($k, 'pegawai')) {
                $nuptk = $v;
                break;
            }
        }
        $nuptk = $this->normalizationService->normalizeNuptk($nuptk !== null ? (string) $nuptk : null);
        if ($nuptk !== null && preg_match('/^1134\d{5}$/', $nuptk)) {
            if (empty($normalizedRow['nomor_induk_maarif'])) {
                $normalizedRow['nomor_induk_maarif'] = $nuptk;
            }
            $nuptk = null;
        }
        if ($nuptk !== null && ! ctype_digit($nuptk)) {
            $nuptk = null;
        }
        $normalizedRow['nuptk'] = $nuptk;

        $nip = null;
        foreach ($normalizedRow as $k => $v) {
            if (str_contains($k, 'nip') || str_contains($k, 'niy') || str_contains($k, 'pegawai') || str_contains($k, 'n_i_y')) {
                $nip = $v;
                break;
            }
        }
        $normalizedRow['nip'] = $nip ? ltrim(trim((string) $nip), "'") : null;

        foreach ($normalizedRow as $k => $v) {
            if (str_contains($k, 'satminkal') || str_contains($k, 'unit_kerja')
                || str_contains($k, 'nama_sekolah') || str_contains($k, 'nama_madrasah')
                || str_contains($k, 'nama_lembaga') || str_contains($k, 'tempat_tugas')
                || str_contains($k, 'asal_sekolah') || str_contains($k, 'instansi')
                || $k === 'lembaga' || $k === 'madrasah' || $k === 'sekolah'
            ) {
                $normalizedRow['unit_kerja'] = $v;
                break;
            }
        }

        foreach ($normalizedRow as $k => $v) {
            if (str_contains($k, 'provinsi') || str_contains($k, 'propinsi')) {
                $normalizedRow['provinsi'] = $v;
                break;
            }
        }
        foreach ($normalizedRow as $k => $v) {
            if (str_contains($k, 'kab_kota') || str_contains($k, 'kabupaten')) {
                $normalizedRow['kabupaten'] = $v;
                break;
            }
        }
        foreach ($normalizedRow as $k => $v) {
            if (str_contains($k, 'kelurahan_desa') || str_contains($k, 'kelurahan')) {
                $normalizedRow['kelurahan'] = $v;
                break;
            }
        }
        foreach ($normalizedRow as $k => $v) {
            if (str_contains($k, 'no_hp') || str_contains($k, 'nomor_hp')) {
                $normalizedRow['phone_number'] = ltrim(trim((string) $v), "'");
                break;
            }
        }

        $schoolId = $normalizedRow['school_id'] ?? null;
        if ($user?->role === 'operator') {
            $schoolId = $user->school_id;
            if (empty(trim((string) ($normalizedRow['unit_kerja'] ?? '')))) {
                $operatorSchool = School::find($schoolId);
                $normalizedRow['unit_kerja'] = $operatorSchool?->nama;
            }
        } elseif (! $schoolId && isset($normalizedRow['unit_kerja'])) {
            $school = School::whereRaw('LOWER(nama) = LOWER(?)', [$normalizedRow['unit_kerja']])->first();
            $schoolId = $school?->id;
        }

        $sertifikasi = null;
        foreach ($normalizedRow as $k => $v) {
            if (str_contains($k, 'sertif') || str_contains($k, 'certified')) {
                $sertifikasi = $v;
                break;
            }
        }
        if ($sertifikasi !== null && $sertifikasi !== '') {
            $val = strtolower(trim((string) $sertifikasi));
            $normalizedRow['is_certified'] = in_array($val, ['sudah', 'ya', '1', 'true', 'yes', 'v'], true);
        }

        foreach ($normalizedRow as $k => $v) {
            if (str_contains($k, 'tempat_tanggal_lahir') || $k === 'ttl' || str_contains($k, 'tempat_tgl_lahir')) {
                $parts = explode(',', (string) $v);
                if (count($parts) >= 2) {
                    if (! isset($normalizedRow['tempat_lahir'])) {
                        $normalizedRow['tempat_lahir'] = trim($parts[0]);
                    }
                    if (! isset($normalizedRow['tanggal_lahir'])) {
                        $normalizedRow['tanggal_lahir'] = trim($parts[1]);
                    }
                }
                break;
            }
        }

        $tglLahirRaw = $normalizedRow['tanggal_lahir'] ?? $normalizedRow['tgl_lahir'] ?? null;
        if ($tglLahirRaw !== null && (string) $tglLahirRaw !== '') {
            $normalizedRow['tanggal_lahir'] = $this->strictDateValidationService->parseAndNormalize($tglLahirRaw);
        } else {
            $normalizedRow['tanggal_lahir'] = null;
        }

        $pdpkpnuRaw = null;
        foreach ($normalizedRow as $k => $v) {
            if (str_contains($k, 'pdpkpnu') || str_contains($k, 'p_d_p_k_p_n_u')) {
                $pdpkpnuRaw = $v;
                break;
            }
        }
        if ($pdpkpnuRaw !== null && $pdpkpnuRaw !== '') {
            $val2 = strtolower(trim((string) $pdpkpnuRaw));
            $normalizedRow['pdpkpnu'] = in_array($val2, ['sudah', 'ya', '1', 'true', 'yes', 'v'], true) ? 'Sudah' : 'Belum';
        }

        $tmtRaw = null;
        foreach ($normalizedRow as $k => $v) {
            if (str_contains($k, 'tmt') || str_contains($k, 'mulai_tugas') || str_contains($k, 'tanggal_tugas') || str_contains($k, 'penugasan')) {
                $tmtRaw = $v;
                break;
            }
        }
        $tmtDate = null;
        if ($tmtRaw !== null && (string) $tmtRaw !== '') {
            $normalizedTmt = $this->strictDateValidationService->parseAndNormalize($tmtRaw);
            $normalizedRow['tmt'] = $normalizedTmt;
            $tmtDate = $normalizedTmt ? Carbon::parse($normalizedTmt) : null;
        }

        $pendidikan = null;
        foreach ($normalizedRow as $k => $v) {
            if (str_contains($k, 'pendidikan') || str_contains($k, 'ijazah') || str_contains($k, 'ijasah') || str_contains($k, 'jenjang')) {
                $pendidikan = $v;
                break;
            }
        }

        if ($pendidikan !== null) {
            $normalizedRow['pendidikan_terakhir'] = $pendidikan;
            $pendidikanTinggi = ['S1', 'S2', 'S3', 'D4', 'S1/D4', 'STRATA'];
            $isSarjana = false;
            foreach ($pendidikanTinggi as $pt) {
                if (stripos((string) $pendidikan, $pt) !== false) {
                    $isSarjana = true;
                    break;
                }
            }

            if (! $isSarjana) {
                $normalizedRow['status'] = 'Tendik';
            } elseif ($tmtDate) {
                $diffYears = $tmtDate->diffInYears(Carbon::now());
                $normalizedRow['status'] = ($diffYears >= 2) ? 'GTY' : 'GTT';
            } else {
                $normalizedRow['status'] = 'GTT';
            }
        }

        $dataToSave = [];
        foreach ($allowedFields as $field) {
            if (isset($normalizedRow[$field])) {
                $dataToSave[$field] = $normalizedRow[$field];
            }
        }

        if (isset($normalizedRow['pendidikan_terakhir']) && $normalizedRow['pendidikan_terakhir'] !== null) {
            $dataToSave['pendidikan_terakhir'] = $normalizedRow['pendidikan_terakhir'];
        }

        if (empty($dataToSave['nama'])) {
            foreach ($normalizedRow as $k => $v) {
                if (str_contains($k, 'nama') || $k === 'guru' || $k === 'karyawan') {
                    $dataToSave['nama'] = $v;
                    break;
                }
            }
        }

        if (empty($dataToSave['nama'])) {
            if (empty(array_filter($normalizedRow))) {
                return [];
            }
            $dataToSave['nama'] = 'Guru Baru (Tanpa Nama)';
        }

        $dataToSave['nama'] = $this->normalizationService->normalizeTeacherName($dataToSave['nama']);
        if (isset($dataToSave['unit_kerja'])) {
            $dataToSave['unit_kerja'] = $this->normalizationService->normalizeSchoolName($dataToSave['unit_kerja']);
        }
        if (isset($dataToSave['tempat_lahir'])) {
            $dataToSave['tempat_lahir'] = $this->normalizationService->normalizePlaceOfBirth($dataToSave['tempat_lahir']);
        }
        if (isset($dataToSave['status'])) {
            $tmtForStatus = isset($dataToSave['tmt']) ? Carbon::parse($dataToSave['tmt']) : null;
            $dataToSave['status'] = $this->normalizationService->normalizeEmploymentStatus($dataToSave['status'], $tmtForStatus, $dataToSave['nama'] ?? null);
        }

        $savePayload = array_merge(array_filter($dataToSave, fn ($v) => $v !== null && $v !== ''), ['school_id' => $schoolId]);

        if (empty($savePayload['unit_kerja']) && ! empty($normalizedRow['unit_kerja'])) {
            $savePayload['unit_kerja'] = $normalizedRow['unit_kerja'];
        }
        if (empty($savePayload['unit_kerja']) && $schoolId) {
            $fallbackSchool = School::find($schoolId);
            if ($fallbackSchool) {
                $savePayload['unit_kerja'] = $fallbackSchool->nama;
            }
        }

        return $savePayload;
    }
}
