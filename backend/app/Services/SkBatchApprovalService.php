<?php

namespace App\Services;

use App\Jobs\NotifyHeadmasterOfSkRejection;
use App\Models\ActivityLog;
use App\Models\ApprovalHistory;
use App\Models\Notification;
use App\Models\School;
use App\Models\SkDocument;
use App\Models\User;
use App\Support\ErrorSanitizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SkBatchApprovalService
{
    public function __construct(
        protected DashboardCacheService $dashboardCacheService,
        protected SkPemberhentianService $pemberhentianService,
        protected SkPerubahanStatusService $perubahanStatusService,
    ) {}

    /**
     * Execute batch approval/rejection for SK documents inside a single DB transaction
     * with bulk Notification + ApprovalHistory inserts and dashboard cache invalidation.
     *
     * @return array{count: int, failed: array<int, array{id: int, reason: string}>}
     */
    public function batchUpdateStatus(array $ids, string $newStatus, ?string $rejectionReason, User $user): array
    {
        $isApproved = $newStatus === 'approved';

        $documents = SkDocument::with('teacher')
            ->whereIn('id', $ids)
            ->get();

        $succeeded = [];
        $failed = [];
        $notificationRecords = [];
        $historyRecords = [];
        $now = now();

        $foundIds = $documents->pluck('id')->all();
        $notFoundIds = array_diff($ids, $foundIds);
        foreach ($notFoundIds as $missingId) {
            $failed[] = ['id' => (int) $missingId, 'reason' => 'Dokumen SK tidak ditemukan'];
        }

        DB::transaction(function () use (
            $documents,
            $user,
            $newStatus,
            $rejectionReason,
            $isApproved,
            &$succeeded,
            &$failed,
            &$notificationRecords,
            &$historyRecords,
            $now
        ): void {
            foreach ($documents as $sk) {
                try {
                    $oldStatus = $sk->status;

                    $sk->update([
                        'status' => $newStatus,
                        'rejection_reason' => $rejectionReason,
                    ]);

                    if ($isApproved && $sk->revision_status === 'revision_pending' && $sk->revision_data) {
                        $revData = $sk->revision_data;

                        $sk->update([
                            'nama' => $revData['nama'] ?? $sk->nama,
                            'unit_kerja' => $revData['unit_kerja'] ?? $sk->unit_kerja,
                            'revision_status' => 'approved',
                        ]);

                        if ($sk->teacher_id && $sk->teacher) {
                            $sk->teacher->update([
                                'nama' => $revData['nama'] ?? $sk->teacher->nama,
                                'nip' => $revData['nip'] ?? $sk->teacher->nip,
                                'tempat_lahir' => $revData['tempat_lahir'] ?? $sk->teacher->tempat_lahir,
                                'tanggal_lahir' => $revData['tanggal_lahir'] ?? $sk->teacher->tanggal_lahir,
                                'pendidikan_terakhir' => $revData['pendidikan_terakhir'] ?? $sk->teacher->pendidikan_terakhir,
                                'tmt' => $revData['tmt'] ?? $sk->teacher->tmt,
                            ]);
                        }
                    } elseif (! $isApproved && $sk->revision_status === 'revision_pending') {
                        $sk->update(['revision_status' => 'rejected']);
                    }

                    if ($isApproved && $sk->teacher_id && $sk->teacher) {
                        $sk->teacher->update(['is_verified' => true]);
                    } elseif (! $isApproved && $sk->teacher_id && $sk->teacher) {
                        $sk->teacher->update(['is_verified' => false]);
                    }

                    $targetUser = $this->findSkOperator($sk);
                    if ($targetUser) {
                        $notificationRecords[] = [
                            'user_id' => $targetUser->id,
                            'school_id' => $sk->school_id,
                            'type' => $isApproved ? 'sk_approved' : 'sk_rejected',
                            'title' => $isApproved ? '✅ SK Disetujui' : '❌ SK Ditolak',
                            'message' => "SK No. {$sk->nomor_sk} untuk {$sk->nama} telah " .
                                ($isApproved ? 'disetujui dan siap diterbitkan.' : 'ditolak.' .
                                ($rejectionReason ? " Alasan: {$rejectionReason}" : '')),
                            'is_read' => false,
                            'metadata' => json_encode([
                                'sk_id' => $sk->id,
                                'nomor_sk' => $sk->nomor_sk,
                                'rejection_reason' => $rejectionReason,
                            ]),
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }

                    $historyRecords[] = [
                        'school_id' => $sk->school_id,
                        'document_id' => $sk->id,
                        'document_type' => 'sk_document',
                        'action' => $isApproved ? 'approve' : 'reject',
                        'from_status' => $oldStatus,
                        'to_status' => $newStatus,
                        'performed_by' => $user->id,
                        'performed_at' => $now,
                        'comment' => $rejectionReason,
                        'metadata' => json_encode([
                            'performed_by_name' => $user->name,
                            'performed_by_role' => $user->role,
                            'rejection_reason' => $rejectionReason,
                        ]),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    if (! $isApproved && $oldStatus !== $newStatus) {
                        NotifyHeadmasterOfSkRejection::dispatch(
                            $sk->id,
                            $sk->nomor_sk,
                            $sk->nama,
                            $sk->jenis_sk,
                            $rejectionReason,
                            $sk->school_id
                        );
                    }

                    if ($isApproved && $oldStatus !== $newStatus && $sk->jenis_sk === 'SK Pemberhentian') {
                        $this->pemberhentianService->onApproved($sk, $user);
                    }

                    if ($isApproved && $oldStatus !== $newStatus && $sk->jenis_sk === 'SK Perubahan Status') {
                        $this->perubahanStatusService->onApproved($sk, $user);
                    }

                    if ($isApproved && $oldStatus !== $newStatus && $sk->school_id) {
                        $this->maybeSyncHeadmasterProfile($sk);
                    }

                    $succeeded[] = $sk->id;
                } catch (\Throwable $e) {
                    Log::warning('[SkBatchApproval] Item failed', ErrorSanitizer::logContext($e, null, [
                        'sk_id' => $sk->id,
                    ]));
                    $failed[] = ['id' => $sk->id, 'reason' => ErrorSanitizer::safeRowError($e, 'Gagal memperbarui status SK.')];
                }
            }

            if (! empty($notificationRecords)) {
                Notification::insert($notificationRecords);
            }

            if (! empty($historyRecords)) {
                ApprovalHistory::insert($historyRecords);
            }
        });

        $affectedSchoolIds = $documents->pluck('school_id')->unique()->filter();
        foreach ($affectedSchoolIds as $schoolId) {
            $this->dashboardCacheService->invalidateForSchool($schoolId);
        }

        ActivityLog::log(
            description: "Batch {$newStatus}: " . count($succeeded) . ' SK dokumen' .
                (count($failed) > 0 ? ', ' . count($failed) . ' gagal' : ''),
            event: 'batch_' . $newStatus . '_sk',
            logName: 'sk',
            causer: $user,
            schoolId: $user->school_id
        );

        return [
            'count' => count($succeeded),
            'failed' => $failed,
        ];
    }

    private function findSkOperator(SkDocument $sk): ?User
    {
        $user = null;
        if ($sk->created_by) {
            $user = User::where('email', $sk->created_by)->first();
        }
        if (! $user && $sk->school_id) {
            $user = User::where('school_id', $sk->school_id)
                ->where('role', 'operator')
                ->first();
        }

        return $user;
    }

    private function maybeSyncHeadmasterProfile(SkDocument $sk): void
    {
        if (! in_array($sk->jenis_sk, ['SK Kepala Madrasah (Non-PNS)', 'SK Kepala Madrasah (PNS)', 'SK PLT Kepala Madrasah'], true)) {
            return;
        }

        $school = School::find($sk->school_id);
        if (! $school) {
            return;
        }

        $updates = [
            'kepala_madrasah' => $sk->nama,
        ];

        $teacher = $sk->teacher_id ? \App\Models\Teacher::find($sk->teacher_id) : null;
        if ($teacher) {
            if (! empty($teacher->nomor_induk_maarif)) {
                $updates['kepala_nim'] = $teacher->nomor_induk_maarif;
            }
            if (! empty($teacher->nuptk)) {
                $updates['kepala_nuptk'] = $teacher->nuptk;
            }
            if (! empty($teacher->phone_number)) {
                $updates['kepala_whatsapp'] = $teacher->phone_number;
            }
        }

        if (! empty($sk->tmt)) {
            $updates['kepala_jabatan_mulai'] = $sk->tmt;
        }
        if (! empty($sk->tanggal_penetapan)) {
            try {
                $endDate = \Carbon\Carbon::parse($sk->tanggal_penetapan)->addYears(4)->toDateString();
                $updates['kepala_jabatan_selesai'] = $endDate;
            } catch (\Throwable) {
                // Keep existing end date when tanggal_penetapan cannot be parsed
            }
        }

        $school->update($updates);
    }
}
