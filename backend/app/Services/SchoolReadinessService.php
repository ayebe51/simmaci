<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class SchoolReadinessService
{
    /**
     * Compute school teacher & student data completeness statistics and paginated list.
     */
    public function getReadiness(array $filters, User $user): array
    {
        if ($user->role !== 'super_admin') {
            return [
                'status' => 403,
                'body' => [
                    'success' => false,
                    'message' => 'Akses ditolak. Fitur monitoring pendataan hanya dapat diakses oleh Super Admin.',
                ],
            ];
        }

        $query = DB::table('schools as s')
            ->leftJoin(DB::raw('(SELECT school_id, COUNT(*) as teachers_count FROM teachers WHERE deleted_at IS NULL AND is_active = true GROUP BY school_id) as t'), 't.school_id', '=', 's.id')
            ->leftJoin(DB::raw('(SELECT school_id, COUNT(*) as students_count FROM students WHERE deleted_at IS NULL GROUP BY school_id) as st'), 'st.school_id', '=', 's.id')
            ->whereNull('s.deleted_at')
            ->select([
                's.id',
                's.nama',
                's.nsm',
                's.npsn',
                's.npsm_nu',
                's.jenjang',
                's.kecamatan',
                's.alamat',
                's.telepon',
                's.email',
                's.kepala_madrasah',
                's.kepala_whatsapp',
                's.status_jamiyyah',
                's.jumlah_siswa_manual',
                's.jumlah_siswa_per_kelas',
                DB::raw('COALESCE(t.teachers_count, 0) as teachers_count'),
                DB::raw('COALESCE(st.students_count, 0) as students_detail_count'),
                DB::raw("CASE 
                    WHEN COALESCE(s.jumlah_siswa_manual, 0) > 0 THEN s.jumlah_siswa_manual
                    WHEN COALESCE(st.students_count, 0) > 0 THEN st.students_count
                    ELSE 0
                END as effective_students_count"),
                DB::raw("CASE 
                    WHEN COALESCE(s.jumlah_siswa_manual, 0) > 0 THEN 'manual'
                    WHEN COALESCE(st.students_count, 0) > 0 THEN 'detail'
                    ELSE 'empty'
                END as student_source"),
                DB::raw("CASE 
                    WHEN COALESCE(t.teachers_count, 0) > 0 AND (COALESCE(st.students_count, 0) > 0 OR COALESCE(s.jumlah_siswa_manual, 0) > 0) THEN 'complete'
                    WHEN COALESCE(t.teachers_count, 0) > 0 THEN 'teachers_only'
                    WHEN (COALESCE(st.students_count, 0) > 0 OR COALESCE(s.jumlah_siswa_manual, 0) > 0) THEN 'students_only'
                    ELSE 'empty'
                END as completeness_status"),
            ]);

        if (!empty($filters['search'])) {
            $search = '%' . strtoupper(trim((string) $filters['search'])) . '%';
            $query->where(function ($q) use ($search) {
                $q->whereRaw('UPPER(s.nama) LIKE ?', [$search])
                  ->orWhereRaw("UPPER(COALESCE(s.nsm, '')) LIKE ?", [$search])
                  ->orWhereRaw("UPPER(COALESCE(s.npsn, '')) LIKE ?", [$search])
                  ->orWhereRaw("UPPER(COALESCE(s.kepala_madrasah, '')) LIKE ?", [$search]);
            });
        }

        if (!empty($filters['kecamatan']) && $filters['kecamatan'] !== 'all') {
            $query->where('s.kecamatan', $filters['kecamatan']);
        }

        if (!empty($filters['jenjang']) && $filters['jenjang'] !== 'all') {
            $jenjang = strtoupper(trim((string) $filters['jenjang']));
            $isMtsSmp = in_array($jenjang, ['MTS', 'SMP', 'MTS / SMP', 'MTS/SMP', 'MTS - SMP']);
            $isMaSmkSma = in_array($jenjang, ['MA', 'SMK', 'SMA', 'MA / SMK / SMA', 'MA/SMK/SMA', 'MA - SMK - SMA']);
            $isMiSd = in_array($jenjang, ['MI', 'SD', 'MI / SD', 'MI/SD', 'MI - SD']);
            $isRaTk = in_array($jenjang, ['RA', 'TK', 'PAUD', 'BA', 'RA / TK', 'RA/TK', 'RA - TK']);

            $query->where(function ($q) use ($jenjang, $isMtsSmp, $isMaSmkSma, $isMiSd, $isRaTk) {
                if ($isMtsSmp) {
                    $q->whereIn(DB::raw("UPPER(COALESCE(s.jenjang, ''))"), ['MTS', 'SMP'])
                      ->orWhereRaw("UPPER(s.nama) LIKE 'MTS %'")
                      ->orWhereRaw("UPPER(s.nama) LIKE '% MTS %'")
                      ->orWhereRaw("UPPER(s.nama) LIKE '%TSANAWIYAH%'")
                      ->orWhereRaw("UPPER(s.nama) LIKE 'SMP %'")
                      ->orWhereRaw("UPPER(s.nama) LIKE '% SMP %'");
                } elseif ($isMaSmkSma) {
                    $q->whereIn(DB::raw("UPPER(COALESCE(s.jenjang, ''))"), ['MA', 'SMK', 'SMA'])
                      ->orWhere(function ($sub) {
                          $sub->where(function ($s2) {
                              $s2->whereRaw("UPPER(s.nama) LIKE 'MA %'")
                                 ->whereRaw("UPPER(s.nama) NOT LIKE 'SMA %'")
                                 ->whereRaw("UPPER(s.nama) NOT LIKE 'SMK %'");
                          })
                          ->orWhereRaw("UPPER(s.nama) LIKE '% MA %'")
                          ->orWhereRaw("UPPER(s.nama) LIKE '%ALIYAH%'")
                          ->orWhereRaw("UPPER(s.nama) LIKE 'SMK %'")
                          ->orWhereRaw("UPPER(s.nama) LIKE '% SMK %'")
                          ->orWhereRaw("UPPER(s.nama) LIKE '%KEJURUAN%'")
                          ->orWhereRaw("UPPER(s.nama) LIKE 'SMA %'")
                          ->orWhereRaw("UPPER(s.nama) LIKE '% SMA %'");
                      });
                } elseif ($isMiSd) {
                    $q->whereIn(DB::raw("UPPER(COALESCE(s.jenjang, ''))"), ['MI', 'SD'])
                      ->orWhereRaw("UPPER(s.nama) LIKE 'MI %'")
                      ->orWhereRaw("UPPER(s.nama) LIKE '% MI %'")
                      ->orWhereRaw("UPPER(s.nama) LIKE '%IBTIDAIYAH%'")
                      ->orWhereRaw("UPPER(s.nama) LIKE 'SD %'")
                      ->orWhereRaw("UPPER(s.nama) LIKE '% SD %'");
                } elseif ($isRaTk) {
                    $q->whereIn(DB::raw("UPPER(COALESCE(s.jenjang, ''))"), ['RA', 'TK', 'PAUD', 'BA'])
                      ->orWhereRaw("UPPER(s.nama) LIKE 'RA %'")
                      ->orWhereRaw("UPPER(s.nama) LIKE '% RA %'")
                      ->orWhereRaw("UPPER(s.nama) LIKE '%RAUDHATUL%'")
                      ->orWhereRaw("UPPER(s.nama) LIKE 'TK %'")
                      ->orWhereRaw("UPPER(s.nama) LIKE '% TK %'")
                      ->orWhereRaw("UPPER(s.nama) LIKE 'PAUD %'")
                      ->orWhereRaw("UPPER(s.nama) LIKE '%BUSTANUL%'");
                } else {
                    $q->whereRaw("UPPER(COALESCE(s.jenjang, '')) = ?", [$jenjang]);
                }
            });
        }

        $summarySubquery = clone $query;
        $summaryStats = DB::query()->fromSub($summarySubquery, 'stats')
            ->selectRaw("
                COUNT(*) as total_schools,
                SUM(CASE WHEN completeness_status = 'complete' THEN 1 ELSE 0 END) as complete_count,
                SUM(CASE WHEN completeness_status != 'complete' THEN 1 ELSE 0 END) as incomplete_count,
                SUM(CASE WHEN completeness_status = 'teachers_only' THEN 1 ELSE 0 END) as teachers_only_count,
                SUM(CASE WHEN completeness_status = 'students_only' THEN 1 ELSE 0 END) as students_only_count,
                SUM(CASE WHEN completeness_status = 'empty' THEN 1 ELSE 0 END) as empty_count,
                SUM(CASE WHEN student_source = 'manual' THEN 1 ELSE 0 END) as using_manual_count
            ")
            ->first();

        $status = $filters['status'] ?? 'all';
        if ($status === 'incomplete') {
            $query->where(function ($q) {
                $q->whereNull('t.teachers_count')
                  ->orWhere('t.teachers_count', '<=', 0)
                  ->orWhere(function ($sub) {
                      $sub->where(function ($stSub) {
                          $stSub->whereNull('st.students_count')->orWhere('st.students_count', '<=', 0);
                      })->where(function ($mSub) {
                          $mSub->whereNull('s.jumlah_siswa_manual')->orWhere('s.jumlah_siswa_manual', '<=', 0);
                      });
                  });
            });
        } elseif ($status === 'complete') {
            $query->where('t.teachers_count', '>', 0)
                  ->where(function ($q) {
                      $q->where('st.students_count', '>', 0)
                        ->orWhere('s.jumlah_siswa_manual', '>', 0);
                  });
        } elseif ($status === 'teachers_only') {
            $query->where('t.teachers_count', '>', 0)
                  ->where(function ($q) {
                      $q->whereNull('st.students_count')->orWhere('st.students_count', '<=', 0);
                  })
                  ->where(function ($q) {
                      $q->whereNull('s.jumlah_siswa_manual')->orWhere('s.jumlah_siswa_manual', '<=', 0);
                  });
        } elseif ($status === 'students_only') {
            $query->where(function ($q) {
                $q->whereNull('t.teachers_count')->orWhere('t.teachers_count', '<=', 0);
            })->where(function ($q) {
                $q->where('st.students_count', '>', 0)
                  ->orWhere('s.jumlah_siswa_manual', '>', 0);
            });
        } elseif ($status === 'empty') {
            $query->where(function ($q) {
                $q->whereNull('t.teachers_count')->orWhere('t.teachers_count', '<=', 0);
            })->where(function ($q) {
                $q->whereNull('st.students_count')->orWhere('st.students_count', '<=', 0);
            })->where(function ($q) {
                $q->whereNull('s.jumlah_siswa_manual')->orWhere('s.jumlah_siswa_manual', '<=', 0);
            });
        }

        $perPage = min(max(1, (int) ($filters['per_page'] ?? 20)), 2000);
        $paginated = $query->orderBy('s.kecamatan')->orderBy('s.nama')->paginate($perPage);

        $schoolIds = collect($paginated->items())->pluck('id')->filter()->all();
        $detailClassCounts = [];
        if (!empty($schoolIds)) {
            $studentRows = DB::table('students')
                ->whereIn('school_id', $schoolIds)
                ->whereNull('deleted_at')
                ->where(function ($q) {
                    $q->whereNull('status')->orWhere('status', 'Aktif');
                })
                ->whereNotNull('kelas')
                ->whereRaw("TRIM(kelas) != ''")
                ->select('school_id', 'kelas', DB::raw('COUNT(*) as total'))
                ->groupBy('school_id', 'kelas')
                ->get();

            foreach ($studentRows as $sr) {
                $detailClassCounts[$sr->school_id][$sr->kelas] = (int) $sr->total;
            }
        }

        $paginated->getCollection()->transform(function ($item) use ($detailClassCounts) {
            if (isset($item->jumlah_siswa_per_kelas) && is_string($item->jumlah_siswa_per_kelas)) {
                $decoded = json_decode($item->jumlah_siswa_per_kelas, true);
                $item->jumlah_siswa_per_kelas = is_array($decoded) ? $decoded : null;
            }

            $item->detail_students_per_kelas = $detailClassCounts[$item->id] ?? null;

            return $item;
        });

        $totalSchools = (int) ($summaryStats->total_schools ?? 0);
        $completeCount = (int) ($summaryStats->complete_count ?? 0);
        $completionPercentage = $totalSchools > 0 ? round(($completeCount / $totalSchools) * 100, 1) : 0;

        return [
            'status' => 200,
            'body' => [
                'summary' => [
                    'total_schools' => $totalSchools,
                    'complete_count' => $completeCount,
                    'incomplete_count' => (int) ($summaryStats->incomplete_count ?? 0),
                    'teachers_only_count' => (int) ($summaryStats->teachers_only_count ?? 0),
                    'students_only_count' => (int) ($summaryStats->students_only_count ?? 0),
                    'empty_count' => (int) ($summaryStats->empty_count ?? 0),
                    'using_manual_count' => (int) ($summaryStats->using_manual_count ?? 0),
                    'completion_percentage' => $completionPercentage,
                ],
                'data' => $paginated->items(),
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
        ];
    }
}
