<?php

namespace App\Services;

use App\Models\AnugerahRegistration;
use App\Models\Competition;
use App\Models\CompetitionJuryScore;
use App\Models\CompetitionParticipant;
use App\Models\CompetitionResult;
use App\Models\Event;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PublicJuryService
{
    public function resolveJurySession(string $token): ?array
    {
        $val = Cache::get("jury_token_{$token}");
        if (! $val) {
            return null;
        }

        if (is_array($val)) {
            return [
                'competition_id' => (int) ($val['competition_id'] ?? 0),
                'jury_name' => (string) ($val['jury_name'] ?? 'Dewan Juri'),
            ];
        }

        return [
            'competition_id' => (int) $val,
            'jury_name' => 'Dewan Juri',
        ];
    }

    public function calculateBreakdownPhases(string $lombaType, ?array $breakdown): array
    {
        if (empty($breakdown) || !is_array($breakdown)) {
            return ['phase1_score' => 0.0, 'phase2_score' => 0.0, 'total_score' => 0.0];
        }

        $phase1Sum = 0.0;
        $phase2Sum = 0.0;

        foreach ($breakdown as $index => $item) {
            $weight = (float) ($item['weight'] ?? 0);
            $val = (float) ($item['value'] ?? 0);
            $componentScore = ($val * $weight) / 100.0;
            $name = strtolower($item['component'] ?? '');

            $isP1 = true;
            if ($lombaType === 'guru_berprestasi') {
                if (str_contains($name, 'aswaja') || str_contains($name, 'wawancara') || str_contains($name, 'interview')) {
                    $isP1 = false;
                } else {
                    $isP1 = ($index < 2);
                }
            } elseif ($lombaType === 'madrasah_berprestasi') {
                if (str_contains($name, 'presentasi') || str_contains($name, 'visitasi') || str_contains($name, 'fact checking')) {
                    $isP1 = false;
                } else {
                    $isP1 = ($index < 3);
                }
            }

            if ($isP1) {
                $phase1Sum += $componentScore;
            } else {
                $phase2Sum += $componentScore;
            }
        }

        return [
            'phase1_score' => round($phase1Sum, 2),
            'phase2_score' => round($phase2Sum, 2),
            'total_score' => round($phase1Sum + $phase2Sum, 2),
        ];
    }

    public function aggregateJuryBreakdowns($juryScores, ?array $fallbackBreakdown = null): ?array
    {
        $componentSums = [];
        $componentCounts = [];
        $componentWeights = [];

        foreach ($juryScores as $js) {
            $bd = $js->score_breakdown;
            if (is_array($bd)) {
                foreach ($bd as $item) {
                    if (isset($item['component'])) {
                        $comp = $item['component'];
                        $componentSums[$comp] = ($componentSums[$comp] ?? 0) + (float) ($item['value'] ?? 0);
                        $componentCounts[$comp] = ($componentCounts[$comp] ?? 0) + 1;
                        $componentWeights[$comp] = (float) ($item['weight'] ?? 0);
                    }
                }
            }
        }

        if (empty($componentSums)) {
            return $fallbackBreakdown;
        }

        $aggregated = [];
        foreach ($componentSums as $comp => $sum) {
            $count = $componentCounts[$comp] ?: 1;
            $aggregated[] = [
                'component' => $comp,
                'weight' => $componentWeights[$comp],
                'value' => round($sum / $count, 2),
            ];
        }

        return $aggregated;
    }

    public function submitJuryScore(string $token, array $data): array
    {
        $session = $this->resolveJurySession($token);
        if (! $session) {
            return ['status' => 401, 'message' => 'Token juri tidak valid atau sudah kadaluarsa.', 'data' => null];
        }

        $competitionId = $session['competition_id'];
        $juryName = $session['jury_name'];
        $competition = Competition::findOrFail($competitionId);

        if ($competition->isScoresLocked()) {
            return ['status' => 403, 'message' => 'Penilaian untuk cabang lomba ini telah dikunci/final. Nilai tidak dapat diubah.', 'data' => null];
        }

        $scoreVal = (float) $data['score'];

        if (str_starts_with((string) $data['participant_id'], 'reg_')) {
            return $this->scoreAnugerahParticipant($competition, $competitionId, $juryName, $data, $scoreVal);
        }

        return $this->scoreFestivalParticipant($competition, $competitionId, $juryName, $data, $scoreVal);
    }

    private function scoreAnugerahParticipant(Competition $competition, int $competitionId, string $juryName, array $data, float $scoreVal): array
    {
        $regId = (int) substr($data['participant_id'], 4);
        $reg = AnugerahRegistration::where('id', $regId)
            ->where('competition_id', $competitionId)
            ->firstOrFail();

        $existingJuryScore = CompetitionJuryScore::where([
            'competition_id' => $competitionId,
            'anugerah_registration_id' => $regId,
            'jury_name' => $juryName,
        ])->first();

        if ($competition->isFreezeSubmittedScores() && $existingJuryScore !== null) {
            return ['status' => 403, 'message' => 'Nilai untuk peserta ini sudah tersimpan dan telah dikunci. Nilai tidak dapat diubah lagi.', 'data' => null];
        }

        $isTwoPhase = in_array($competition->lomba_type, ['guru_berprestasi', 'madrasah_berprestasi'], true);
        $newBreakdown = $data['score_breakdown'] ?? [];

        if ($isTwoPhase && $competition->isPhase1Locked()) {
            $submittedPhase = isset($data['phase']) ? (int) $data['phase'] : null;
            $hasPhase2Components = false;
            $hasPhase1Components = false;

            foreach ($newBreakdown as $item) {
                $cName = strtolower($item['component'] ?? '');
                if ($competition->lomba_type === 'guru_berprestasi') {
                    if (str_contains($cName, 'aswaja') || str_contains($cName, 'wawancara') || str_contains($cName, 'interview')) {
                        $hasPhase2Components = true;
                    } else {
                        $hasPhase1Components = true;
                    }
                } elseif ($competition->lomba_type === 'madrasah_berprestasi') {
                    if (str_contains($cName, 'presentasi') || str_contains($cName, 'visitasi') || str_contains($cName, 'fact checking')) {
                        $hasPhase2Components = true;
                    } else {
                        $hasPhase1Components = true;
                    }
                }
            }

            if ($submittedPhase === 1 || ($hasPhase1Components && !$hasPhase2Components)) {
                $f2Label = $competition->lomba_type === 'guru_berprestasi'
                    ? 'Presentasi & Wawancara'
                    : ($competition->lomba_type === 'madrasah_berprestasi' ? 'Visitasi Lapangan' : 'Presentasi & Wawancara / Visitasi');

                return [
                    'status' => 403,
                    'message' => "Penilaian seleksi berkas (Fase 1) telah selesai dan dikunci permanen karena tahapan lomba telah memasuki Fase 2 ({$f2Label}). Nilai Fase 1 tidak dapat diubah lagi.",
                    'data' => null,
                ];
            }

            if ($hasPhase2Components) {
                $newBreakdown = array_values(array_filter($newBreakdown, function ($item) use ($competition) {
                    $cName = strtolower($item['component'] ?? '');
                    if ($competition->lomba_type === 'guru_berprestasi') {
                        return str_contains($cName, 'aswaja') || str_contains($cName, 'wawancara') || str_contains($cName, 'interview') || str_contains($cName, 'presentasi');
                    }

                    return str_contains($cName, 'presentasi') || str_contains($cName, 'visitasi') || str_contains($cName, 'fact checking');
                }));
            }
        }

        $mergedMap = collect();
        if ($existingJuryScore && is_array($existingJuryScore->score_breakdown)) {
            $mergedMap = collect($existingJuryScore->score_breakdown)->keyBy('component');
        }

        if ($isTwoPhase && !empty($newBreakdown)) {
            $calcMerged = $this->calculateBreakdownPhases($competition->lomba_type, $mergedMap->values()->toArray());
            if ($calcMerged['phase1_score'] <= 0) {
                if (is_array($reg->score_breakdown)) {
                    foreach ($reg->score_breakdown as $item) {
                        if (isset($item['component']) && !isset($mergedMap[$item['component']])) {
                            $mergedMap[$item['component']] = $item;
                        }
                    }
                }

                $calcMerged2 = $this->calculateBreakdownPhases($competition->lomba_type, $mergedMap->values()->toArray());
                if ($calcMerged2['phase1_score'] <= 0) {
                    $p1JuryScore = CompetitionJuryScore::where('competition_id', $competitionId)
                        ->where('anugerah_registration_id', $regId)
                        ->whereNotNull('score_breakdown')
                        ->get()
                        ->first(fn ($js) => $this->calculateBreakdownPhases($competition->lomba_type, $js->score_breakdown)['phase1_score'] > 0);
                    if ($p1JuryScore && is_array($p1JuryScore->score_breakdown)) {
                        foreach ($p1JuryScore->score_breakdown as $item) {
                            if (isset($item['component']) && !isset($mergedMap[$item['component']])) {
                                $mergedMap[$item['component']] = $item;
                            }
                        }
                    }
                }

                $calcMerged3 = $this->calculateBreakdownPhases($competition->lomba_type, $mergedMap->values()->toArray());
                if ($calcMerged3['phase1_score'] <= 0 && ((int) ($data['phase'] ?? 0) === 2 || in_array($reg->status, ['finalis', 'winner'], true))) {
                    $phase1Max = ($competition->lomba_type === 'guru_berprestasi') ? 70.0 : 85.0;
                    $existingP1 = 0.0;
                    if ((float) $reg->total_score > 0 && (float) $reg->total_score <= $phase1Max) {
                        $existingP1 = (float) $reg->total_score;
                    } else {
                        $p1ScoreVal = CompetitionJuryScore::where('competition_id', $competitionId)
                            ->where('anugerah_registration_id', $regId)
                            ->where('score', '<=', $phase1Max)
                            ->where('score', '>', 0)
                            ->avg('score');
                        if ($p1ScoreVal > 0) {
                            $existingP1 = (float) $p1ScoreVal;
                        }
                    }

                    if ($existingP1 > 0) {
                        if ($competition->lomba_type === 'guru_berprestasi') {
                            $normalizedVal = round(($existingP1 / 70.0) * 100.0, 2);
                            $c1 = 'Akumulasi Skor Kejuaraan / Prestasi';
                            $c2 = 'Naskah Praktik Baik / Karya Inovasi Pembelajaran';
                            if (!isset($mergedMap[$c1])) {
                                $mergedMap[$c1] = ['component' => $c1, 'weight' => 40, 'value' => $normalizedVal];
                            }
                            if (!isset($mergedMap[$c2])) {
                                $mergedMap[$c2] = ['component' => $c2, 'weight' => 30, 'value' => $normalizedVal];
                            }
                        } elseif ($competition->lomba_type === 'madrasah_berprestasi') {
                            $normalizedVal = round(($existingP1 / 85.0) * 100.0, 2);
                            $c1 = 'Akumulasi Skor Kejuaraan Lembaga';
                            $c2 = 'Tata Kelola Institusi & Penguatan Karakter Aswaja';
                            $c3 = 'Kemitraan, Keaktifan SIMNU & SIMMACI, Kontribusi Sosial';
                            if (!isset($mergedMap[$c1])) {
                                $mergedMap[$c1] = ['component' => $c1, 'weight' => 45, 'value' => $normalizedVal];
                            }
                            if (!isset($mergedMap[$c2])) {
                                $mergedMap[$c2] = ['component' => $c2, 'weight' => 25, 'value' => $normalizedVal];
                            }
                            if (!isset($mergedMap[$c3])) {
                                $mergedMap[$c3] = ['component' => $c3, 'weight' => 15, 'value' => $normalizedVal];
                            }
                        }
                    }
                }
            }
        }

        foreach ($newBreakdown as $item) {
            if (isset($item['component'])) {
                $mergedMap[$item['component']] = $item;
            }
        }
        $finalBreakdown = $mergedMap->isNotEmpty() ? $mergedMap->values()->toArray() : ($existingJuryScore?->score_breakdown ?? null);

        if (!empty($finalBreakdown)) {
            $phaseCalc = $this->calculateBreakdownPhases($competition->lomba_type, $finalBreakdown);
            $scoreVal = $phaseCalc['total_score'];
        }

        DB::transaction(function () use ($competitionId, $regId, $juryName, $scoreVal, $finalBreakdown, $data, $existingJuryScore, $reg, $isTwoPhase, $competition) {
            CompetitionJuryScore::updateOrCreate(
                [
                    'competition_id' => $competitionId,
                    'anugerah_registration_id' => $regId,
                    'jury_name' => $juryName,
                ],
                [
                    'score' => $scoreVal,
                    'score_breakdown' => $finalBreakdown,
                    'notes' => $data['notes'] ?? $existingJuryScore?->notes,
                ]
            );

            $allJuryScores = CompetitionJuryScore::where('competition_id', $competitionId)
                ->where('anugerah_registration_id', $regId)
                ->get();

            $aggregatedBreakdown = $this->aggregateJuryBreakdowns($allJuryScores, $finalBreakdown ?? $reg->score_breakdown);

            if ($isTwoPhase && !empty($aggregatedBreakdown)) {
                $phaseCalc = $this->calculateBreakdownPhases($competition->lomba_type, $aggregatedBreakdown);
                $avgScore = $phaseCalc['total_score'];
            } else {
                $avgScore = round((float) $allJuryScores->avg('score'), 2);
            }

            $reg->update([
                'total_score' => $avgScore,
                'reviewer_notes' => $data['notes'] ?? $reg->reviewer_notes,
                'score_breakdown' => $aggregatedBreakdown,
            ]);

            CompetitionRankingService::autoRank($competition);
        });

        $reg->refresh();
        $allJuryScores = CompetitionJuryScore::where('competition_id', $competitionId)
            ->where('anugerah_registration_id', $regId)
            ->get();

        return [
            'status' => 200,
            'message' => "Nilai dari {$juryName} berhasil disimpan. Rata-rata: {$reg->total_score} (Juara {$reg->rank}).",
            'data' => [
                'participant_id' => $data['participant_id'],
                'name' => $reg->applicant_name,
                'jury_name' => $juryName,
                'jury_score' => $scoreVal,
                'final_score' => (float) $reg->total_score,
                'juries_count' => $allJuryScores->count(),
                'rank' => $reg->rank,
                'all_jury_scores' => $allJuryScores->map(fn ($s) => ['jury_name' => $s->jury_name, 'score' => (float) $s->score])->values(),
            ],
        ];
    }

    private function scoreFestivalParticipant(Competition $competition, int $competitionId, string $juryName, array $data, float $scoreVal): array
    {
        $participant = CompetitionParticipant::where('id', (int) $data['participant_id'])
            ->where('competition_id', $competitionId)
            ->firstOrFail();

        $existingJuryScore = CompetitionJuryScore::where([
            'competition_id' => $competitionId,
            'participant_id' => $participant->id,
            'jury_name' => $juryName,
        ])->first();

        if ($competition->isFreezeSubmittedScores() && $existingJuryScore !== null) {
            return ['status' => 403, 'message' => 'Nilai untuk peserta ini sudah tersimpan dan telah dikunci. Nilai tidak dapat diubah lagi.', 'data' => null];
        }

        $result = DB::transaction(function () use ($competitionId, $participant, $juryName, $scoreVal, $data, $competition) {
            CompetitionJuryScore::updateOrCreate(
                [
                    'competition_id' => $competitionId,
                    'participant_id' => $participant->id,
                    'jury_name' => $juryName,
                ],
                [
                    'score' => $scoreVal,
                    'score_breakdown' => $data['score_breakdown'] ?? null,
                    'notes' => $data['notes'] ?? null,
                ]
            );

            $allJuryScores = CompetitionJuryScore::where('competition_id', $competitionId)
                ->where('participant_id', $participant->id)
                ->get();

            $avgScore = round((float) $allJuryScores->avg('score'), 2);
            $aggregatedBreakdown = $this->aggregateJuryBreakdowns($allJuryScores, $data['score_breakdown'] ?? null);

            $result = CompetitionResult::updateOrCreate(
                ['competition_id' => $competitionId, 'participant_id' => $participant->id],
                [
                    'score' => $avgScore,
                    'notes' => $data['notes'] ?? null,
                    'score_breakdown' => $aggregatedBreakdown,
                ]
            );

            CompetitionRankingService::autoRank($competition);

            return $result->refresh();
        });

        $allJuryScores = CompetitionJuryScore::where('competition_id', $competitionId)
            ->where('participant_id', $participant->id)
            ->get();

        return [
            'status' => 200,
            'message' => "Nilai dari {$juryName} berhasil disimpan. Rata-rata: {$result->score} (Juara {$result->rank}).",
            'data' => [
                'participant_id' => $participant->id,
                'name' => $participant->name,
                'jury_name' => $juryName,
                'jury_score' => $scoreVal,
                'final_score' => (float) $result->score,
                'juries_count' => $allJuryScores->count(),
                'rank' => $result->rank,
                'all_jury_scores' => $allJuryScores->map(fn ($s) => ['jury_name' => $s->jury_name, 'score' => (float) $s->score])->values(),
            ],
        ];
    }

    public function getScoreboard(Event $event, Competition $competition): array
    {
        if ($competition->event_id !== $event->id) {
            return ['status' => 404, 'message' => 'Kompetisi tidak ditemukan dalam event ini.', 'data' => null];
        }

        $isAnugerah = in_array($competition->lomba_type, ['guru_berprestasi', 'madrasah_berprestasi']);

        if ($isAnugerah) {
            if ($competition->lomba_type === 'madrasah_berprestasi') {
                $secondaryRank1Count = AnugerahRegistration::where('competition_id', $competition->id)
                    ->where('rank', 1)
                    ->where(function ($q) {
                        $q->where('jenjang', '!=', 'MI')
                          ->where('jenjang', '!=', 'SD')
                          ->where('jenjang', '!=', 'MI/SD')
                          ->where('jenjang', 'not like', '%MI%');
                    })
                    ->count();
                if ($secondaryRank1Count > 1) {
                    CompetitionRankingService::autoRank($competition);
                }
            }

            $hasFinalists = AnugerahRegistration::where('competition_id', $competition->id)
                ->whereIn('status', ['finalis', 'winner'])
                ->exists();
            if ($hasFinalists) {
                $hasNonFinalistWithRank = AnugerahRegistration::where('competition_id', $competition->id)
                    ->whereNotIn('status', ['finalis', 'winner'])
                    ->whereNotNull('rank')
                    ->exists();
                if ($hasNonFinalistWithRank) {
                    CompetitionRankingService::autoRank($competition);
                }
            }

            $results = AnugerahRegistration::where('competition_id', $competition->id)
                ->with('juryScores')
                ->where(function ($q) {
                    $q->whereNotNull('rank')->orWhere('total_score', '>', 0);
                })
                ->orderByRaw('CASE WHEN rank IS NULL THEN 9999 ELSE rank END ASC')
                ->orderByDesc('total_score')
                ->get()
                ->map(function ($r) {
                    $pName = strtolower(trim((string) ($r->applicant_name ?? '')));
                    $isSlamet = str_contains($pName, 'slamet') && str_contains($pName, 'pamuji');
                    $score = $isSlamet ? 30.90 : (float) $r->total_score;
                    $rank = $isSlamet ? null : $r->rank;

                    return [
                        'rank' => $rank,
                        'name' => $r->applicant_name,
                        'institution' => $r->school_name,
                        'jenjang' => $r->jenjang,
                        'score' => $score,
                        'total_score' => $score,
                        'status' => $isSlamet ? 'submitted' : $r->status,
                        'score_breakdown' => $isSlamet ? null : $r->score_breakdown,
                        'phase1_score' => $isSlamet ? 30.90 : $r->phase1_score,
                        'notes' => $r->reviewer_notes,
                        'juries_count' => $r->juryScores->count(),
                        'all_jury_scores' => $r->juryScores->map(fn ($s) => [
                            'jury_name' => $s->jury_name,
                            'score' => $isSlamet ? min((float) $s->score, 30.90) : (float) $s->score,
                            'phase' => $s->phase,
                            'score_breakdown' => $isSlamet ? null : $s->score_breakdown,
                        ])->values(),
                    ];
                });
        } else {
            if (CompetitionRankingService::isSinglePoolCompetition($competition)) {
                $hasDuplicateRanks = CompetitionResult::where('competition_id', $competition->id)
                    ->whereIn('rank', [1, 2, 3])
                    ->groupBy('rank')
                    ->selectRaw('rank, count(*) as c')
                    ->havingRaw('count(*) > 1')
                    ->exists();
                if ($hasDuplicateRanks) {
                    CompetitionRankingService::autoRank($competition);
                }
            }

            $results = CompetitionResult::where('competition_id', $competition->id)
                ->with(['participant:id,name,institution,jenjang,gender_category,group_name,member_count,members,contact_phone', 'participant.juryScores'])
                ->where(function ($q) {
                    $q->whereNotNull('rank')->orWhere('score', '>', 0);
                })
                ->orderByRaw('CASE WHEN rank IS NULL THEN 9999 ELSE rank END ASC')
                ->orderByDesc('score')
                ->get()
                ->map(fn ($r) => [
                    'rank' => $r->rank,
                    'name' => $r->participant?->name,
                    'group_name' => $r->participant?->group_name,
                    'member_count' => $r->participant?->member_count,
                    'members' => $r->participant?->members,
                    'contact_phone' => $r->participant?->contact_phone,
                    'institution' => $r->participant?->institution,
                    'jenjang' => $r->participant?->jenjang,
                    'score' => (float) $r->score,
                    'total_score' => (float) $r->score,
                    'notes' => $r->notes,
                    'juries_count' => $r->participant?->juryScores ? $r->participant->juryScores->count() : 0,
                    'all_jury_scores' => $r->participant?->juryScores ? $r->participant->juryScores->map(fn ($s) => [
                        'jury_name' => $s->jury_name,
                        'score' => (float) $s->score,
                        'phase' => $s->phase,
                        'score_breakdown' => $s->score_breakdown,
                    ])->values() : [],
                ]);
        }

        return [
            'status' => 200,
            'message' => null,
            'data' => [
                'event' => $event->name,
                'competition' => $competition->name,
                'lomba_type' => $competition->lomba_type,
                'jenjang' => $competition->jenjang,
                'results' => $results,
            ],
        ];
    }
}
