<?php

namespace App\Services;

use App\Models\AnugerahRegistration;
use App\Models\Competition;
use App\Models\CompetitionParticipant;
use App\Models\CompetitionResult;
use App\Models\Event;
use App\Models\Setting;
use App\Models\User;
use App\Support\ErrorSanitizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;

class CompetitionLifecycleService
{
    public function importResults(Competition $competition, UploadedFile $file, User $user): array
    {
        if (! in_array($user->role, ['super_admin', 'admin_yayasan'], true)) {
            return ['status' => 403, 'message' => 'Akses ditolak: Hanya Super Admin / Admin Yayasan yang dapat mengimport hasil lomba.', 'data' => null];
        }

        if ($competition->isScoresLocked() && ! in_array($user->role, ['super_admin'], true)) {
            return ['status' => 403, 'message' => 'Nilai cabang lomba ini telah dikunci/final. Perubahan nilai tidak diizinkan.', 'data' => null];
        }

        try {
            $rows = Excel::toArray([], $file)[0] ?? [];
            $saved = 0;

            DB::transaction(function () use ($rows, $competition, &$saved) {
                foreach (array_slice($rows, 1) as $row) {
                    if (empty($row[1])) {
                        continue;
                    }

                    $rank = isset($row[0]) ? (int) $row[0] : null;
                    $name = trim((string) ($row[1] ?? ''));
                    $institution = trim((string) ($row[2] ?? ''));
                    $score = isset($row[3]) ? (float) $row[3] : null;

                    if (! $name) {
                        continue;
                    }

                    $participant = CompetitionParticipant::firstOrCreate(
                        ['competition_id' => $competition->id, 'name' => $name],
                        ['institution' => $institution]
                    );

                    CompetitionResult::updateOrCreate(
                        ['competition_id' => $competition->id, 'participant_id' => $participant->id],
                        ['rank' => $rank, 'score' => $score]
                    );

                    $saved++;
                }
            });

            CompetitionRankingService::autoRank($competition);

            return [
                'status' => 200,
                'message' => "{$saved} hasil berhasil diimport & juara otomatis diperbarui",
                'data' => ['imported' => $saved],
            ];
        } catch (\Throwable $e) {
            Log::error('[Competition] Import failed', ErrorSanitizer::logContext($e));

            return ['status' => 422, 'message' => 'Gagal mengimport file. Pastikan format berkas sesuai template.', 'data' => null];
        }
    }

    public function promoteFinalists(Competition $competition, ?User $user): array
    {
        if (! in_array($user?->role, ['super_admin', 'admin_yayasan'], true)) {
            return ['status' => 403, 'message' => 'Akses ditolak: Hanya Super Admin / Admin Yayasan yang dapat menetapkan finalis.', 'data' => null];
        }

        $lombaType = $competition->lomba_type;
        if (! in_array($lombaType, ['guru_berprestasi', 'madrasah_berprestasi'], true)) {
            return ['status' => 422, 'message' => 'Fitur finalis 3 besar hanya berlaku untuk Anugerah Guru & Madrasah Berprestasi.', 'data' => null];
        }

        $registrations = AnugerahRegistration::where('competition_id', $competition->id)
            ->whereNotIn('status', ['rejected'])
            ->with('juryScores')
            ->get();

        if ($registrations->isEmpty()) {
            return ['status' => 422, 'message' => 'Belum ada pendaftar pada cabang lomba ini.', 'data' => null];
        }

        $scoredRegistrations = $registrations->map(function ($reg) use ($lombaType) {
            $scores = $reg->juryScores;
            if ($scores->isEmpty()) {
                $phase1Score = 0.0;
            } else {
                $p1Scores = $scores->map(function ($s) use ($lombaType) {
                    $breakdown = $s->score_breakdown;
                    if (!empty($breakdown) && is_array($breakdown)) {
                        $p1Sum = 0.0;
                        foreach ($breakdown as $idx => $item) {
                            $isP1 = ($lombaType === 'guru_berprestasi') ? ($idx < 2) : ($idx < 3);
                            $name = strtolower($item['component'] ?? '');
                            if ($lombaType === 'guru_berprestasi' && (str_contains($name, 'aswaja') || str_contains($name, 'wawancara') || str_contains($name, 'interview'))) {
                                $isP1 = false;
                            } elseif ($lombaType === 'madrasah_berprestasi' && (str_contains($name, 'presentasi') || str_contains($name, 'visitasi') || str_contains($name, 'fact checking'))) {
                                $isP1 = false;
                            }
                            if ($isP1) {
                                $p1Sum += ((float) ($item['value'] ?? 0) * (float) ($item['weight'] ?? 0)) / 100.0;
                            }
                        }

                        return $p1Sum;
                    }

                    return (float) $s->score;
                });
                $phase1Score = round((float) $p1Scores->avg(), 2);
            }

            return [
                'registration' => $reg,
                'phase1_score' => $phase1Score,
                'jenjang' => $reg->jenjang ?: 'Umum',
            ];
        });

        if ($competition->lomba_type === 'madrasah_berprestasi') {
            $normJenjang = function ($item) {
                $j = strtoupper(trim((string) $item['registration']->jenjang));
                $inst = strtoupper(trim((string) $item['registration']->school_name));
                if (str_contains($j, 'MI') || str_contains($j, 'SD') || preg_match('/\b(MI|SD|IBTIDAIYAH)\b/i', $inst)) {
                    return 'MI/SD';
                }

                return 'SMP/MTs/SMA/SMK';
            };
            $grouped = $scoredRegistrations->groupBy($normJenjang);
        } else {
            $grouped = $scoredRegistrations->groupBy('jenjang');
        }

        $promotedFinalists = [];

        DB::transaction(function () use ($grouped, &$promotedFinalists) {
            foreach ($grouped as $items) {
                $sorted = $items->sortByDesc('phase1_score')->values();

                foreach ($sorted as $index => $item) {
                    $reg = $item['registration'];
                    if ($index < 3) {
                        $reg->update(['status' => 'finalis']);
                        $promotedFinalists[] = [
                            'id' => $reg->id,
                            'applicant_name' => $reg->applicant_name,
                            'school_name' => $reg->school_name,
                            'jenjang' => $reg->jenjang,
                            'phase1_score' => $item['phase1_score'],
                            'rank_in_phase1' => $index + 1,
                        ];
                    } else {
                        if ($reg->status === 'finalis') {
                            $reg->update(['status' => 'under_review']);
                        }
                    }
                }
            }
        });

        Setting::setValue("phase1_locked_competition_{$competition->id}", 'true');
        CompetitionRankingService::autoRank($competition);

        $count = count($promotedFinalists);

        return [
            'status' => 200,
            'message' => "Berhasil menetapkan {$count} finalis 3 besar per jenjang untuk Fase 2.",
            'data' => [
                'total_finalists' => $count,
                'finalists' => $promotedFinalists,
            ],
        ];
    }

    public function seedHarlah97(Event $event, ?User $user): array
    {
        if (! in_array($user?->role, ['super_admin', 'admin_yayasan', 'admin'], true)) {
            return ['status' => 403, 'message' => 'Akses ditolak: Hanya Super Admin / Admin Yayasan yang dapat melakukan seed lomba.', 'data' => null];
        }

        $VIDEO_DEADLINE = '2026-09-13 23:59:00';
        $REG_DEADLINE = '2026-09-13 23:59:00';

        $template = [
            [
                'name' => 'Mars Ma\'arif NU',
                'category' => 'Keagamaan',
                'type' => 'Beregu',
                'jenjang' => 'MTs/SMP, MA/SMA/SMK',
                'lomba_type' => 'mars_maarif',
                'deadline' => $VIDEO_DEADLINE,
                'max_per_school' => 1,
                'scoring_criteria' => [
                    ['component' => 'Teknik Vokal', 'weight' => 35],
                    ['component' => 'Harmonisasi & Keselarasan', 'weight' => 35],
                    ['component' => 'Penjiwaan & Ekspresi', 'weight' => 30],
                ],
            ],
            [
                'name' => 'MTQ (Musabaqah Tilawatil Qur\'an)',
                'category' => 'Keagamaan',
                'type' => 'Individual',
                'jenjang' => 'MI/SD, MTs/SMP, MA/SMA/SMK',
                'lomba_type' => 'mtq',
                'deadline' => $VIDEO_DEADLINE,
                'max_per_school' => 2,
                'scoring_criteria' => [
                    ['component' => 'Tajwid', 'weight' => 45],
                    ['component' => 'Lagu & Irama', 'weight' => 35],
                    ['component' => 'Adab & Penampilan', 'weight' => 20],
                ],
            ],
            [
                'name' => 'Puji-Pujian Jawa',
                'category' => 'Keagamaan',
                'type' => 'Beregu',
                'jenjang' => 'MI/SD',
                'lomba_type' => 'puji_pujian',
                'deadline' => $VIDEO_DEADLINE,
                'max_per_school' => 1,
                'scoring_criteria' => [
                    ['component' => 'Makhraj & Artikulasi Bahasa Jawa', 'weight' => 35],
                    ['component' => 'Penjiwaan & Penghayatan', 'weight' => 30],
                    ['component' => 'Harmonisasi Suara & Irama', 'weight' => 25],
                    ['component' => 'Adab & Penampilan', 'weight' => 10],
                ],
            ],
            [
                'name' => 'Film Dokumenter NU',
                'category' => 'Keagamaan',
                'type' => 'Beregu',
                'jenjang' => 'MTs/SMP, MA/SMA/SMK',
                'lomba_type' => 'film_dokumenter',
                'deadline' => $VIDEO_DEADLINE,
                'max_per_school' => 1,
                'scoring_criteria' => [
                    ['component' => 'Kesesuaian Tema & Kedalaman Konten', 'weight' => 35],
                    ['component' => 'Alur Cerita & Struktur Narasi', 'weight' => 25],
                    ['component' => 'Sinematografi & Editing', 'weight' => 25],
                    ['component' => 'Kreativitas & Estetika', 'weight' => 15],
                ],
            ],
            [
                'name' => 'Anugerah Guru Berprestasi',
                'category' => 'Akademik',
                'type' => 'Individual',
                'jenjang' => 'MI/SD, MTs/SMP, MA/SMA/SMK',
                'lomba_type' => 'guru_berprestasi',
                'deadline' => $REG_DEADLINE,
                'max_per_school' => null,
                'scoring_criteria' => [
                    ['component' => 'Akumulasi Skor Kejuaraan / Prestasi', 'weight' => 40],
                    ['component' => 'Naskah Praktik Baik / Karya Inovasi Pembelajaran', 'weight' => 30],
                    ['component' => 'Pemahaman & Pengamalan Nilai Aswaja An-Nahdliyah', 'weight' => 15],
                    ['component' => 'Presentasi, Wawancara, & Deep Interview', 'weight' => 15],
                ],
            ],
            [
                'name' => 'Anugerah Madrasah/Sekolah Berprestasi',
                'category' => 'Akademik',
                'type' => 'Individual',
                'jenjang' => 'MI/SD, MTs/SMP, MA/SMA/SMK',
                'lomba_type' => 'madrasah_berprestasi',
                'deadline' => $REG_DEADLINE,
                'max_per_school' => null,
                'scoring_criteria' => [
                    ['component' => 'Akumulasi Skor Kejuaraan Lembaga', 'weight' => 45],
                    ['component' => 'Tata Kelola Institusi & Penguatan Karakter Aswaja', 'weight' => 25],
                    ['component' => 'Kemitraan, Keaktifan SIMNU & SIMMACI, Kontribusi Sosial', 'weight' => 15],
                    ['component' => 'Presentasi Kepala Madrasah & Visitasi / Fact Checking', 'weight' => 15],
                ],
            ],
            [
                'name' => 'OSKANU Lolos Provinsi',
                'category' => 'Akademik',
                'type' => 'Individual',
                'jenjang' => 'MI/SD, MTs/SMP, MA/SMA/SMK',
                'lomba_type' => 'oskanu',
                'deadline' => $REG_DEADLINE,
                'max_per_school' => null,
                'scoring_criteria' => [],
            ],
        ];

        $created = [];
        $skipped = [];

        foreach ($template as $item) {
            $exists = Competition::where('event_id', $event->id)
                ->where('lomba_type', $item['lomba_type'])
                ->exists();

            if ($exists) {
                Competition::where('event_id', $event->id)
                    ->where('lomba_type', $item['lomba_type'])
                    ->update([
                        'deadline' => $item['deadline'],
                        'status' => 'OPEN',
                    ]);
                $skipped[] = $item['name'];
                continue;
            }

            $comp = Competition::create(array_merge($item, [
                'event_id' => $event->id,
                'status' => 'OPEN',
            ]));

            $created[] = [
                'id' => $comp->id,
                'name' => $comp->name,
                'lomba_type' => $comp->lomba_type,
            ];
        }

        return [
            'status' => 200,
            'message' => count($created) . ' cabang lomba berhasil dibuat' .
                (count($skipped) ? ', ' . count($skipped) . ' dilewati (sudah ada).' : '.'),
            'data' => ['created' => $created, 'skipped' => $skipped],
        ];
    }
}
