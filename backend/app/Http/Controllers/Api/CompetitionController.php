<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Competition;
use App\Models\CompetitionParticipant;
use App\Models\CompetitionResult;
use App\Models\Event;
use App\Services\CompetitionLifecycleService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class CompetitionController extends Controller
{
    use ApiResponse;

    // ── List competitions for an event ─────────────────────────────────────────
    public function index(Event $event): JsonResponse
    {
        $competitions = $event->competitions()
            ->withCount(['participants', 'anugerahRegistrations'])
            ->withCount('results')
            ->orderBy('name')
            ->get();

        return $this->success($competitions);
    }

    // ── Create competition ─────────────────────────────────────────────────────
    public function store(Request $request, Event $event): JsonResponse
    {
        if (! in_array(Auth::user()?->role, ['super_admin', 'admin_yayasan', 'admin'])) {
            abort(403, 'Akses ditolak: Hanya Super Admin / Admin Yayasan yang dapat menambah cabang lomba.');
        }

        $data = $request->validate([
            'name'             => 'required|string|max:255',
            'category'         => 'required|string|max:100',
            'type'             => 'nullable|string|in:Individual,Beregu',
            'jenjang'          => 'nullable|string|max:100',
            'lomba_type'       => 'nullable|string|max:50',
            'date'             => 'nullable|date',
            'location'         => 'nullable|string|max:255',
            'status'           => 'nullable|string|in:OPEN,CLOSED,FINISHED',
            'deadline'         => 'nullable|date',
            'scoring_criteria' => 'nullable|array',
            'max_per_school'   => 'nullable|integer|min:1',
        ]);

        $data['event_id'] = $event->id;
        $competition = Competition::create($data);

        return $this->success(
            $competition->loadCount(['participants', 'anugerahRegistrations', 'results']),
            'Cabang lomba berhasil dibuat',
            201
        );
    }

    // ── Show competition detail ────────────────────────────────────────────────
    public function show(Competition $competition): JsonResponse
    {
        $competition->load([
            'event',
            'participants' => fn ($q) => $q->with(['result', 'juryScores'])->orderBy('institution')->orderBy('name'),
            'results.participant',
        ]);

        $needsAutoRank = false;

        // For anugerah types, also load registrations with jury scores
        $anugerahRegistrations = [];
        if (in_array($competition->lomba_type, ['guru_berprestasi', 'madrasah_berprestasi'])) {
            $anugerahQuery = \App\Models\AnugerahRegistration::where('competition_id', $competition->id)
                ->with('juryScores')
                ->orderBy('school_name')->orderBy('applicant_name')
                ->get();

            $isTwoPhase = in_array($competition->lomba_type, ['guru_berprestasi', 'madrasah_berprestasi'], true);
            $hasFinalistsInQuery = $anugerahQuery->contains(fn ($r) => in_array($r->status, ['finalis', 'winner'], true));
            foreach ($anugerahQuery as $reg) {
                if ($reg->juryScores && $reg->juryScores->isNotEmpty()) {
                    if ($isTwoPhase) {
                        // In two-phase competitions, aggregate breakdowns across juries (component by component)
                        $aggBreakdown = \App\Services\CompetitionRankingService::aggregateBreakdowns($reg->juryScores, $reg->score_breakdown);
                        if (!empty($aggBreakdown)) {
                            $p1Sum = 0.0;
                            $p2Sum = 0.0;
                            foreach ($aggBreakdown as $idx => $item) {
                                $weight = (float) ($item['weight'] ?? 0);
                                $val = (float) ($item['value'] ?? 0);
                                $compScore = ($val * $weight) / 100.0;
                                $name = strtolower($item['component'] ?? '');

                                $isP1 = ($competition->lomba_type === 'guru_berprestasi') ? ($idx < 2) : ($idx < 3);
                                if ($competition->lomba_type === 'guru_berprestasi' && (str_contains($name, 'aswaja') || str_contains($name, 'wawancara') || str_contains($name, 'interview'))) {
                                    $isP1 = false;
                                } elseif ($competition->lomba_type === 'madrasah_berprestasi' && (str_contains($name, 'presentasi') || str_contains($name, 'visitasi') || str_contains($name, 'fact checking'))) {
                                    $isP1 = false;
                                }

                                if ($isP1) {
                                    $p1Sum += $compScore;
                                } else {
                                    $p2Sum += $compScore;
                                }
                            }

                            $isFinalist = in_array($reg->status, ['finalis', 'winner'], true);

                            if ($isFinalist) {
                                // Finalis (Guru & Madrasah): Akumulasi Fase 1 + Fase 2
                                $expectedTotal = round($p1Sum + $p2Sum, 2);
                            } else {
                                // Peserta yang tidak lolos Fase 2 hanya mendapat nilai Fase 1
                                if ($reg->total_score !== null && (float) $reg->total_score > 0 && (float) $reg->total_score < $p1Sum) {
                                    $p1Sum = (float) $reg->total_score;
                                }
                                $expectedTotal = round($p1Sum > 0 ? $p1Sum : (float) ($reg->total_score ?? 0), 2);
                            }
                        } else {
                            // If no breakdown available, preserve valid total_score or use highest jury score
                            $expectedTotal = ($reg->total_score !== null && (float) $reg->total_score > 0)
                                ? (float) $reg->total_score
                                : (float) $reg->juryScores->max('score');
                        }

                        // Specific correction for Slamet Pamuji (Guru MI): nilai resminya adalah 30.90
                        $pName = strtolower(trim((string) ($reg->applicant_name ?? '')));
                        $isSlamet = str_contains($pName, 'slamet') && str_contains($pName, 'pamuji');
                        if ($isSlamet) {
                            $expectedTotal = 30.90;
                            foreach ($reg->juryScores as $js) {
                                if ((float) $js->score > 30.90) {
                                    $js->update(['score' => 30.90]);
                                }
                            }
                        }

                        $isFinalist = in_array($reg->status, ['finalis', 'winner'], true);
                        $shouldClearRank = ($hasFinalistsInQuery && !$isFinalist && $reg->rank !== null);

                        if ($reg->total_score === null || abs((float) $reg->total_score - $expectedTotal) >= 0.01 || $shouldClearRank || ($isSlamet && ($reg->rank !== null || in_array($reg->status, ['finalis', 'winner'])))) {
                            $reg->update([
                                'total_score'     => $expectedTotal,
                                'rank'            => ($isSlamet || $shouldClearRank) ? null : $reg->rank,
                                'status'          => ($isSlamet && in_array($reg->status, ['finalis', 'winner'])) ? 'submitted' : $reg->status,
                                'score_breakdown' => $isSlamet ? null : ($aggBreakdown ?? $reg->score_breakdown),
                            ]);
                            $needsAutoRank = true;
                        }
                    } else {
                        $expectedAvg = round((float) $reg->juryScores->avg('score'), 2);
                        if ($reg->total_score === null || abs((float) $reg->total_score - $expectedAvg) >= 0.01) {
                            $reg->update(['total_score' => $expectedAvg]);
                            $needsAutoRank = true;
                        }
                    }
                }
            }

            // Check if Madrasah / Guru Berprestasi has non-finalists holding a rank when finalists exist
            if ($hasFinalistsInQuery) {
                $hasNonFinalistWithRank = \App\Models\AnugerahRegistration::where('competition_id', $competition->id)
                    ->whereNotIn('status', ['finalis', 'winner'])
                    ->whereNotNull('rank')
                    ->exists();
                if ($hasNonFinalistWithRank) {
                    $needsAutoRank = true;
                }
            }

            // Check if Madrasah Berprestasi needs re-ranking (e.g. legacy 3-group ranks instead of 2 groups: MI/SD and SMP/MTs/SMA/SMK)
            if ($competition->lomba_type === 'madrasah_berprestasi') {
                $hasLegacySecondaryRank1 = \App\Models\AnugerahRegistration::where('competition_id', $competition->id)
                    ->where('rank', 1)
                    ->count() > 2;
                if ($hasLegacySecondaryRank1) {
                    $needsAutoRank = true;
                }
            }

            if ($needsAutoRank) {
                \App\Services\CompetitionRankingService::autoRank($competition);
                $anugerahQuery = \App\Models\AnugerahRegistration::where('competition_id', $competition->id)
                    ->with('juryScores')
                    ->orderBy('school_name')->orderBy('applicant_name')
                    ->get();
            }

            $anugerahRegistrations = $anugerahQuery->toArray();
        } else {
            // For festival / regular competitions, ensure results match multi-jury average
            foreach ($competition->participants as $p) {
                if ($p->juryScores && $p->juryScores->isNotEmpty()) {
                    $expectedAvg = round((float) $p->juryScores->avg('score'), 2);
                    $curScore = $p->result ? (float) $p->result->score : null;
                    if ($curScore === null || abs($curScore - $expectedAvg) >= 0.01) {
                        \App\Models\CompetitionResult::updateOrCreate(
                            ['competition_id' => $competition->id, 'participant_id' => $p->id],
                            ['score' => $expectedAvg]
                        );
                        $needsAutoRank = true;
                    }
                }
            }

            // Check if single pool competition has duplicate ranks (e.g. film_dokumenter ranked per-jenjang previously)
            if (\App\Services\CompetitionRankingService::isSinglePoolCompetition($competition)) {
                $hasDuplicateRanks = \App\Models\CompetitionResult::where('competition_id', $competition->id)
                    ->whereIn('rank', [1, 2, 3])
                    ->groupBy('rank')
                    ->selectRaw('rank, count(*) as c')
                    ->havingRaw('count(*) > 1')
                    ->exists();
                if ($hasDuplicateRanks) {
                    $needsAutoRank = true;
                }
            }

            if ($needsAutoRank) {
                \App\Services\CompetitionRankingService::autoRank($competition);
                $competition->load([
                    'event',
                    'participants' => fn ($q) => $q->with(['result', 'juryScores'])->orderBy('institution')->orderBy('name'),
                    'results.participant',
                ]);
            }
        }

        $data = $competition->toArray();
        $data['is_locked'] = $competition->isScoresLocked();
        $data['anugerah_registrations'] = $anugerahRegistrations;

        return $this->success($data);
    }

    // ── Update competition ─────────────────────────────────────────────────────
    public function update(Request $request, Competition $competition): JsonResponse
    {
        if (! in_array(Auth::user()?->role, ['super_admin', 'admin_yayasan', 'admin'])) {
            return $this->error('Akses ditolak: Hanya Super Admin / Admin Yayasan yang dapat mengubah cabang lomba.', 403);
        }

        $data = $request->validate([
            'name'             => 'nullable|string|max:255',
            'category'         => 'nullable|string|max:100',
            'type'             => 'nullable|string|in:Individual,Beregu',
            'jenjang'          => 'nullable|string|max:100',
            'lomba_type'       => 'nullable|string|max:50',
            'date'             => 'nullable|date',
            'location'         => 'nullable|string|max:255',
            'status'           => 'nullable|string|in:OPEN,CLOSED,FINISHED',
            'deadline'         => 'nullable|date',
            'scoring_criteria' => 'nullable|array',
            'max_per_school'   => 'nullable|integer|min:1',
        ]);

        $competition->update($data);
        return $this->success($competition->loadCount(['participants', 'anugerahRegistrations', 'results']));
    }

    // ── Delete competition ────────────────────────────────────────────────
    public function destroy(Competition $competition): JsonResponse
    {
        if (! in_array(Auth::user()?->role, ['super_admin', 'admin_yayasan', 'admin'])) {
            return $this->error('Akses ditolak: Hanya Super Admin / Admin Yayasan yang dapat menghapus cabang lomba.', 403);
        }

        $competition->delete();
        return $this->success(null, 'Cabang lomba berhasil dihapus');
    }

    // ─────────────────────────── PARTICIPANTS ─────────────────────────────────

    public function participantsIndex(Competition $competition): JsonResponse
    {
        $participants = $competition->participants()
            ->with('result')
            ->orderBy('institution')
            ->orderBy('name')
            ->get();

        return $this->success($participants);
    }

    public function participantsStore(Request $request, Competition $competition): JsonResponse
    {
        $data = $request->validate([
            'name'                            => 'required|string|max:255',
            'institution'                     => 'required|string|max:255',
            'jenjang'                         => 'nullable|string|max:50',
            'school_id'                       => 'nullable|integer|exists:schools,id',
            'teacher_id'                      => 'nullable|integer|exists:teachers,id',
            'group_name'                      => 'nullable|string|max:255',
            'member_count'                    => 'nullable|integer|min:1',
            'gender_category'                 => 'nullable|string|in:pa,pi,campuran',
            'contact_person'                  => 'nullable|string|max:100',
            'contact_phone'                   => 'nullable|string|max:30',
            'video_url'                       => 'nullable|string|max:1000',
            'video_filename'                  => 'nullable|string|max:255',
            'registration_status'             => 'nullable|string|in:pending,verified,rejected',
            'surat_keterangan_aktif_url'      => 'nullable|string|max:1000',
            'sertifikat_pkpnu_url'            => 'nullable|string|max:1000',
            'surat_rekomendasi_url'           => 'nullable|string|max:1000',
            'surat_keterangan_integritas_url' => 'nullable|string|max:1000',
            'bukti_prestasi_url'              => 'nullable|string|max:1000',
            'esai_reflektif_url'              => 'nullable|string|max:1000',
            'karya_ilmiah_url'                => 'nullable|string|max:1000',
            'dokumen_pdca_url'                => 'nullable|string|max:1000',
            'portofolio_branding_url'         => 'nullable|string|max:1000',
            'rekap_prestasi_url'              => 'nullable|string|max:1000',
            'dokumen_admin_url'               => 'nullable|string|max:1000',
            'sinopsis_url'                    => 'nullable|string|max:1000',
        ]);

        $user = $request->user();
        if ($user?->isOperator()) {
            $data['school_id'] = $user->school_id;
            unset($data['registration_status'], $data['video_status']);
            $data['registration_status'] = 'pending';
        }

        // Enforce max_per_school limit if set
        if ($competition->max_per_school && isset($data['school_id'])) {
            $existing = $competition->countFromSchool((int) $data['school_id']);
            if ($existing >= $competition->max_per_school) {
                return $this->error(
                    "Sekolah ini sudah mencapai batas maksimal peserta ({$competition->max_per_school}) untuk lomba ini.",
                    422
                );
            }
        }

        $data['competition_id'] = $competition->id;
        $participant = CompetitionParticipant::create($data);

        return $this->success($participant, 'Peserta berhasil ditambahkan', 201);
    }

    public function participantsUpdate(Request $request, CompetitionParticipant $participant): JsonResponse
    {
        $user = $request->user();
        if ($user && ! in_array($user->role, ['super_admin', 'admin_yayasan'], true)) {
            if ((int) $participant->school_id !== (int) $user->school_id) {
                abort(403, 'Akses ditolak: Anda tidak dapat mengubah data peserta madrasah lain.');
            }
        }

        $data = $request->validate([
            'name'                          => 'nullable|string|max:255',
            'institution'                   => 'nullable|string|max:255',
            'school_id'                     => 'nullable|integer|exists:schools,id',
            'group_name'                    => 'nullable|string|max:255',
            'member_count'                  => 'nullable|integer|min:1',
            'gender_category'               => 'nullable|string|in:pa,pi,campuran',
            'contact_person'                => 'nullable|string|max:100',
            'contact_phone'                 => 'nullable|string|max:30',
            'video_url'                     => 'nullable|url|max:500',
            'video_filename'                => 'nullable|string|max:255',
            'video_status'                  => 'nullable|string|in:pending,submitted,reviewed',
            'registration_status'           => 'nullable|string|in:pending,verified,rejected',
            'surat_keterangan_aktif_url'    => 'nullable|string|max:500',
            'sertifikat_pkpnu_url'          => 'nullable|string|max:500',
            'surat_rekomendasi_url'         => 'nullable|string|max:500',
            'surat_keterangan_integritas_url' => 'nullable|string|max:500',
            'bukti_prestasi_url'            => 'nullable|string|max:500',
            'esai_reflektif_url'            => 'nullable|string|max:500',
            'karya_ilmiah_url'              => 'nullable|string|max:500',
            'dokumen_pdca_url'              => 'nullable|string|max:500',
            'portofolio_branding_url'       => 'nullable|string|max:500',
            'rekap_prestasi_url'            => 'nullable|string|max:500',
            'dokumen_admin_url'             => 'nullable|string|max:500',
            'sinopsis_url'                  => 'nullable|string|max:500',
        ]);

        if ($user && ! in_array($user->role, ['super_admin', 'admin_yayasan'], true)) {
            // Operators cannot verify or transfer school of participant
            unset($data['registration_status'], $data['video_status'], $data['school_id']);
        }

        $participant->update($data);
        return $this->success($participant->load('result'));
    }

    public function participantsDestroy(Request $request, CompetitionParticipant $participant): JsonResponse
    {
        if (! in_array($request->user()?->role, ['super_admin', 'admin_yayasan'], true)) {
            abort(403, 'Akses ditolak: Hanya Super Admin / Admin Yayasan yang dapat menghapus peserta lomba.');
        }

        $participant->delete();
        return $this->success(null, 'Peserta berhasil dihapus');
    }

    // ─────────────────────────── RESULTS ──────────────────────────────────────

    public function resultsStore(Request $request, Competition $competition): JsonResponse
    {
        if (! in_array($request->user()?->role, ['super_admin', 'admin_yayasan'], true)) {
            abort(403, 'Akses ditolak: Hanya Super Admin / Admin Yayasan yang dapat menyimpan hasil lomba.');
        }

        if ($competition->isScoresLocked() && ! in_array($request->user()?->role, ['super_admin'], true)) {
            return $this->error('Nilai cabang lomba ini telah dikunci/final. Perubahan nilai tidak diizinkan.', null, 403);
        }

        $data = $request->validate([
            'participant_id'  => 'required', // Can be integer or string (reg_X)
            'rank'            => 'nullable|integer|min:1',
            'score'           => 'nullable|numeric|min:0',
            'notes'           => 'nullable|string',
            'score_breakdown' => 'nullable|array',
        ]);

        $pId = $data['participant_id'];
        if (is_string($pId) && str_starts_with($pId, 'reg_')) {
            $regId = (int) substr($pId, 4);
            $reg = \App\Models\AnugerahRegistration::where('id', $regId)
                ->where('competition_id', $competition->id)
                ->firstOrFail();

            $juryScores = \App\Models\CompetitionJuryScore::where('competition_id', $competition->id)
                ->where('anugerah_registration_id', $regId)->get();

            $isTwoPhase = in_array($competition->lomba_type, ['guru_berprestasi', 'madrasah_berprestasi'], true);
            if ($isTwoPhase) {
                if (!empty($data['score_breakdown']) && is_array($data['score_breakdown'])) {
                    $p1Sum = 0.0;
                    $p2Sum = 0.0;
                    foreach ($data['score_breakdown'] as $idx => $item) {
                        $weight = (float) ($item['weight'] ?? 0);
                        $val = (float) ($item['value'] ?? 0);
                        $compScore = ($val * $weight) / 100.0;
                        $name = strtolower($item['component'] ?? '');
                        $isP1 = ($competition->lomba_type === 'guru_berprestasi') ? ($idx < 2) : ($idx < 3);
                        if ($competition->lomba_type === 'guru_berprestasi' && (str_contains($name, 'aswaja') || str_contains($name, 'wawancara') || str_contains($name, 'interview'))) {
                            $isP1 = false;
                        } elseif ($competition->lomba_type === 'madrasah_berprestasi' && (str_contains($name, 'presentasi') || str_contains($name, 'visitasi') || str_contains($name, 'fact checking'))) {
                            $isP1 = false;
                        }
                        if ($isP1) {
                            $p1Sum += $compScore;
                        } else {
                            $p2Sum += $compScore;
                        }
                    }
                    $finalScore = round($p1Sum + $p2Sum, 2);
                } elseif ($data['score'] !== null) {
                    $finalScore = (float) $data['score'];
                } elseif ($juryScores->isNotEmpty()) {
                    $aggBreakdown = \App\Services\CompetitionRankingService::aggregateBreakdowns($juryScores, $reg->score_breakdown);
                    if (!empty($aggBreakdown)) {
                        $p1Sum = 0.0;
                        $p2Sum = 0.0;
                        foreach ($aggBreakdown as $idx => $item) {
                            $weight = (float) ($item['weight'] ?? 0);
                            $val = (float) ($item['value'] ?? 0);
                            $compScore = ($val * $weight) / 100.0;
                            $name = strtolower($item['component'] ?? '');
                            $isP1 = ($competition->lomba_type === 'guru_berprestasi') ? ($idx < 2) : ($idx < 3);
                            if ($competition->lomba_type === 'guru_berprestasi' && (str_contains($name, 'aswaja') || str_contains($name, 'wawancara') || str_contains($name, 'interview'))) {
                                $isP1 = false;
                            } elseif ($competition->lomba_type === 'madrasah_berprestasi' && (str_contains($name, 'presentasi') || str_contains($name, 'visitasi') || str_contains($name, 'fact checking'))) {
                                $isP1 = false;
                            }
                            if ($isP1) {
                                $p1Sum += $compScore;
                            } else {
                                $p2Sum += $compScore;
                            }
                        }
                        $finalScore = round($p1Sum + $p2Sum, 2);
                    } else {
                        $finalScore = $reg->total_score !== null ? (float) $reg->total_score : (float) $juryScores->max('score');
                    }
                } else {
                    $finalScore = null;
                }
            } else {
                $finalScore = $juryScores->isNotEmpty()
                    ? round((float) $juryScores->avg('score'), 2)
                    : ($data['score'] !== null ? (float) $data['score'] : null);
            }

            $reg->update([
                'rank'            => $data['rank'] ?? null,
                'total_score'     => $finalScore,
                'reviewer_notes'  => $data['notes'] ?? null,
                'score_breakdown' => $data['score_breakdown'] ?? null,
            ]);

            \App\Services\CompetitionRankingService::autoRank($competition);
            $reg->refresh();

            return $this->success([
                'id'             => 'reg_' . $reg->id,
                'participant_id' => 'reg_' . $reg->id,
                'name'           => $reg->applicant_name,
                'rank'           => $reg->rank,
                'score'          => $reg->total_score,
                'notes'          => $reg->reviewer_notes,
            ], 'Nilai berhasil disimpan & juara otomatis diperbarui');
        }

        $partId = (int) $data['participant_id'];
        $juryScores = \App\Models\CompetitionJuryScore::where('competition_id', $competition->id)
            ->where('participant_id', $partId)->get();

        $finalScore = $juryScores->isNotEmpty()
            ? round((float) $juryScores->avg('score'), 2)
            : ($data['score'] !== null ? (float) $data['score'] : null);

        $result = CompetitionResult::updateOrCreate(
            [
                'competition_id' => $competition->id,
                'participant_id' => $partId,
            ],
            [
                'rank'            => $data['rank'] ?? null,
                'score'           => $finalScore,
                'notes'           => $data['notes'] ?? null,
                'score_breakdown' => $data['score_breakdown'] ?? null,
            ]
        );

        \App\Services\CompetitionRankingService::autoRank($competition);
        $result->refresh();

        return $this->success($result->load('participant'), 'Nilai berhasil disimpan & juara otomatis diperbarui');
    }

    public function resultsBulkStore(Request $request, Competition $competition): JsonResponse
    {
        if (! in_array($request->user()?->role, ['super_admin', 'admin_yayasan'], true)) {
            abort(403, 'Akses ditolak: Hanya Super Admin / Admin Yayasan yang dapat menyimpan hasil lomba.');
        }

        if ($competition->isScoresLocked() && ! in_array($request->user()?->role, ['super_admin'], true)) {
            return $this->error('Nilai cabang lomba ini telah dikunci/final. Perubahan nilai tidak diizinkan.', null, 403);
        }

        $request->validate([
            'results'                           => 'required|array',
            'results.*.participant_id'          => 'required', // Can be integer or string (reg_X)
            'results.*.rank'                    => 'nullable|integer|min:1',
            'results.*.score'                   => 'nullable|numeric|min:0',
            'results.*.notes'                   => 'nullable|string',
            'results.*.score_breakdown'         => 'nullable|array',
        ]);

        DB::transaction(function () use ($request, $competition) {
            foreach ($request->results as $item) {
                $pId = $item['participant_id'];
                if (is_string($pId) && str_starts_with($pId, 'reg_')) {
                    $regId = (int) substr($pId, 4);
                    \App\Models\AnugerahRegistration::where('id', $regId)
                        ->where('competition_id', $competition->id)
                        ->update([
                            'rank'            => $item['rank'] ?? null,
                            'total_score'     => isset($item['score']) && $item['score'] !== null ? (float) $item['score'] : null,
                            'reviewer_notes'  => $item['notes'] ?? null,
                            'score_breakdown' => $item['score_breakdown'] ?? null,
                        ]);
                } else {
                    CompetitionResult::updateOrCreate(
                        [
                            'competition_id' => $competition->id,
                            'participant_id' => (int) $pId,
                        ],
                        [
                            'rank'            => $item['rank'] ?? null,
                            'score'           => isset($item['score']) && $item['score'] !== null ? (float) $item['score'] : null,
                            'notes'           => $item['notes'] ?? null,
                            'score_breakdown' => $item['score_breakdown'] ?? null,
                        ]
                    );
                }
            }
        });

        \App\Services\CompetitionRankingService::autoRank($competition);

        return $this->success(null, 'Semua nilai berhasil disimpan & juara otomatis diperbarui');
    }

    public function resultsImport(Request $request, Competition $competition, CompetitionLifecycleService $service): JsonResponse
    {
        if (! in_array($request->user()?->role, ['super_admin', 'admin_yayasan'], true)) {
            abort(403, 'Akses ditolak: Hanya Super Admin / Admin Yayasan yang dapat mengimport hasil lomba.');
        }

        if ($competition->isScoresLocked() && ! in_array($request->user()?->role, ['super_admin'], true)) {
            return $this->error('Nilai cabang lomba ini telah dikunci/final. Perubahan nilai tidak diizinkan.', null, 403);
        }

        $request->validate(['file' => 'required|file|mimes:xlsx,csv|max:5120']);
        $result = $service->importResults($competition, $request->file('file'), $request->user());

        return $result['status'] === 200
            ? $this->success($result['data'], $result['message'])
            : $this->error($result['message'], null, $result['status']);
    }

    // ─────────────────────── PROMOTE FINALISTS ──────────────────────────────

    /**
     * POST /competitions/{competition}/promote-finalists
     * Promote top 3 participants from Phase 1 per jenjang to 'finalis' status.
     */
    public function promoteFinalists(Competition $competition, CompetitionLifecycleService $service): JsonResponse
    {
        $result = $service->promoteFinalists($competition, Auth::user());

        return $result['status'] === 200
            ? $this->success($result['data'], $result['message'])
            : $this->error($result['message'], null, $result['status']);
    }

    /**
     * POST /competitions/{competition}/reset-scores
     * Reset all jury scores and ranks for this competition.
     */
    public function resetScores(Competition $competition): JsonResponse
    {
        if (! in_array(Auth::user()?->role, ['super_admin', 'admin_yayasan', 'admin'], true)) {
            return $this->error('Akses ditolak: Hanya Super Admin / Admin Yayasan yang dapat mereset nilai lomba.', 403);
        }

        if ($competition->isScoresLocked() && ! in_array(Auth::user()?->role, ['super_admin'], true)) {
            return $this->error('Nilai cabang lomba ini telah dikunci/final. Tidak dapat direset.', null, 403);
        }

        \App\Models\Setting::setValue("phase1_locked_competition_{$competition->id}", 'false');

        $deletedCount = 0;
        DB::transaction(function () use ($competition, &$deletedCount) {
            // 1. Delete all jury scores for this competition
            $deletedCount = \App\Models\CompetitionJuryScore::where('competition_id', $competition->id)->delete();

            // 2. If anugerah, reset scores, ranks, and revert finalists back to submitted
            if (in_array($competition->lomba_type, ['guru_berprestasi', 'madrasah_berprestasi'], true)) {
                \App\Models\AnugerahRegistration::where('competition_id', $competition->id)->update([
                    'total_score'     => null,
                    'rank'            => null,
                    'reviewer_notes'  => null,
                    'score_breakdown' => null,
                    'status'          => 'submitted',
                ]);
            } else {
                // 3. For regular competitions, delete results
                \App\Models\CompetitionResult::where('competition_id', $competition->id)->delete();
            }
        });

        return $this->success([
            'competition_id'      => $competition->id,
            'name'                => $competition->name,
            'deleted_jury_scores' => $deletedCount,
        ], "Semua nilai juri dan peringkat untuk lomba '{$competition->name}' berhasil direset bersih.");
    }

    // ─────────────────────── SEED HARLAH 97 ──────────────────────────────────

    /**
     * POST /events/{event}/seed-harlah97
     * Buat semua cabang lomba Anugerah Pendidikan & Festival Aswaja
     * sesuai Juknis LP Ma'arif NU Cilacap Harlah ke-97 Tahun 2026.
     * Idempotent — lomba yang sudah ada (berdasarkan lomba_type) dilewati.
     */
    public function seedHarlah97(Event $event, CompetitionLifecycleService $service): JsonResponse
    {
        $result = $service->seedHarlah97($event, Auth::user());

        return $result['status'] === 200
            ? $this->success($result['data'], $result['message'])
            : $this->error($result['message'], null, $result['status']);
    }

    // ─────────────────────── JURY PIN ─────────────────────────────────────────

    /**
     * GET  /competitions/{competition}/jury-pin
     * POST /competitions/{competition}/jury-pin  { pin }
     */
    public function getJuryPin(Request $request, Competition $competition): JsonResponse
    {
        $user = $request->user() ?? Auth::user();
        if (! in_array($user?->role, ['super_admin', 'admin_yayasan', 'admin'], true)) {
            return $this->error('Akses ditolak: Hanya Super Admin / Admin Yayasan yang dapat melihat PIN Juri.', 403);
        }

        $value = \App\Models\Setting::getValue("jury_pin_event_{$competition->event_id}");

        \App\Models\ActivityLog::log(
            description: "Melihat PIN Juri untuk event ID: {$competition->event_id}",
            event: 'view_jury_pin',
            logName: 'competition',
            causer: $user
        );

        return $this->success(['pin' => $value, 'competition_id' => $competition->id]);
    }

    public function setJuryPin(Request $request, Competition $competition): JsonResponse
    {
        if (! in_array(Auth::user()?->role, ['super_admin', 'admin_yayasan', 'admin'])) {
            return $this->error('Akses ditolak: Hanya Super Admin / Admin Yayasan yang dapat mengatur PIN Juri.', 403);
        }

        $data = $request->validate([
            'pin' => 'required|string|min:4|max:50',
        ]);

        \App\Models\Setting::setValue("jury_pin_event_{$competition->event_id}", $data['pin']);

        return $this->success(
            ['pin' => $data['pin'], 'competition_id' => $competition->id],
            'PIN Juri berhasil disimpan dan berlaku untuk semua cabang lomba pada event ini.'
        );
    }

    public function lockScores(Request $request, Competition $competition): JsonResponse
    {
        if (! in_array(Auth::user()?->role, ['super_admin', 'admin_yayasan', 'admin'], true)) {
            return $this->error('Akses ditolak: Hanya Super Admin / Admin Yayasan yang dapat mengunci nilai lomba.', null, 403);
        }

        $competition->lockScores();

        return $this->success([
            'competition_id' => $competition->id,
            'name'           => $competition->name,
            'is_locked'      => true,
            'status'         => $competition->status,
        ], "Nilai cabang lomba '{$competition->name}' berhasil dikunci/final.");
    }

    public function unlockScores(Request $request, Competition $competition): JsonResponse
    {
        if (! in_array(Auth::user()?->role, ['super_admin', 'admin_yayasan'], true)) {
            return $this->error('Akses ditolak: Hanya Super Admin / Admin Yayasan yang dapat membuka kunci nilai lomba.', null, 403);
        }

        $competition->unlockScores();

        return $this->success([
            'competition_id' => $competition->id,
            'name'           => $competition->name,
            'is_locked'      => false,
            'status'         => $competition->status,
        ], "Kunci nilai cabang lomba '{$competition->name}' berhasil dibuka.");
    }

    public function lockAllScores(Request $request): JsonResponse
    {
        if (! in_array(Auth::user()?->role, ['super_admin', 'admin_yayasan'], true)) {
            return $this->error('Akses ditolak: Hanya Super Admin / Admin Yayasan yang dapat mengunci semua nilai lomba.', null, 403);
        }

        Competition::lockAllScores();

        return $this->success(null, 'Semua nilai cabang lomba berhasil dikunci secara global.');
    }

    public function unlockAllScores(Request $request): JsonResponse
    {
        if (! in_array(Auth::user()?->role, ['super_admin', 'admin_yayasan'], true)) {
            return $this->error('Akses ditolak: Hanya Super Admin / Admin Yayasan yang dapat membuka kunci semua nilai lomba.', null, 403);
        }

        Competition::unlockAllScores();

        return $this->success(null, 'Kunci semua nilai cabang lomba berhasil dibuka secara global.');
    }
}
