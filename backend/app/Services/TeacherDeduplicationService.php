<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class TeacherDeduplicationService
{
    /**
     * Deduplicate teacher records based on misplaced NIM in NIP, similar names
     * within the same school/unit_kerja, exact NUPTK, and exact NIP.
     *
     * @return array{merged_count: int, samples?: array<int, array<string, mixed>>, message: string}
     */
    public function deduplicate(User $user, bool $isDryRun = false, array $manualSelections = []): array
    {
        $applyRoleFilter = function ($query) use ($user) {
            if (! in_array($user->role, ['super_admin', 'admin_yayasan'], true)) {
                $query->where('school_id', $user->school_id);
            }
            return $query;
        };

        $mergedCount = 0;
        $dryRunSamples = [];
        $processedIds = [];

        $executeDeduplication = function () use (
            $user,
            $isDryRun,
            $manualSelections,
            $applyRoleFilter,
            &$mergedCount,
            &$dryRunSamples,
            &$processedIds
        ): void {
            // 1. Deduplicate based on NIM mistakenly placed in NIP
            $oldTeachers = $applyRoleFilter(Teacher::withoutTenantScope())
                ->where('nip', 'like', '1134%')
                ->whereRaw('LENGTH(nip) = 9')
                ->where(function ($q) {
                    $q->whereNull('nomor_induk_maarif')
                        ->orWhere('nomor_induk_maarif', '')
                        ->orWhere('nomor_induk_maarif', '-');
                })
                ->get();

            if ($oldTeachers->isNotEmpty()) {
                $nips = $oldTeachers->pluck('nip')->filter()->unique()->toArray();
                $oldTeacherIds = $oldTeachers->pluck('id')->toArray();

                $newTeachersByNim = $applyRoleFilter(Teacher::withoutTenantScope())
                    ->whereIn('nomor_induk_maarif', $nips)
                    ->whereNotIn('id', $oldTeacherIds)
                    ->get()
                    ->keyBy('nomor_induk_maarif');

                foreach ($oldTeachers as $oldTeacher) {
                    if (! $oldTeacher->nip) {
                        continue;
                    }

                    $newTeacher = $newTeachersByNim->get($oldTeacher->nip);
                    if (! $newTeacher) {
                        continue;
                    }

                    if ($isDryRun) {
                        $dryRunSamples[] = [
                            'type' => 'nim_nyasar',
                            'old_name' => $oldTeacher->nama,
                            'new_name' => $newTeacher->nama,
                            'nim' => $newTeacher->nomor_induk_maarif,
                        ];
                        $mergedCount++;
                        continue;
                    }

                    $oldTeacherName = $oldTeacher->nama;
                    $newTeacherName = $newTeacher->nama;

                    $oldTeacher->nama = $newTeacher->nama;
                    $oldTeacher->nomor_induk_maarif = $newTeacher->nomor_induk_maarif;

                    $fieldsToCopy = [
                        'tempat_lahir', 'tanggal_lahir', 'jenis_kelamin', 'mapel', 'status',
                        'tmt', 'is_certified', 'pdpkpnu', 'pendidikan_terakhir', 'phone_number',
                    ];
                    foreach ($fieldsToCopy as $field) {
                        if (! empty($newTeacher->$field)) {
                            $oldTeacher->$field = $newTeacher->$field;
                        }
                    }

                    $oldTeacher->nip = null;
                    $oldTeacher->save();
                    $newTeacher->delete();

                    ActivityLog::create([
                        'description' => "Merge otomatis duplikat data (NIM nyasar): NUPTK {$oldTeacher->nuptk}. Nama lama: {$oldTeacherName} diganti menjadi {$newTeacherName}.",
                        'event' => 'deduplicate_teacher',
                        'log_name' => 'master',
                        'subject_id' => $oldTeacher->id,
                        'subject_type' => get_class($oldTeacher),
                        'causer_id' => $user->id,
                        'causer_type' => get_class($user),
                        'school_id' => $oldTeacher->school_id,
                    ]);

                    $mergedCount++;
                }
            }

            $processDuplicateGroup = function ($teachers) use (
                &$processedIds,
                &$mergedCount,
                &$dryRunSamples,
                $isDryRun,
                $manualSelections,
                $user
            ): void {
                foreach ($teachers as $t1) {
                    if (in_array($t1->id, $processedIds, true)) {
                        continue;
                    }

                    $name1 = explode(',', $t1->nama)[0];
                    $clean1 = preg_replace('/[^A-Z]/', '', strtoupper($name1));
                    if (strlen($clean1) < 3) {
                        continue;
                    }

                    foreach ($teachers as $t2) {
                        if ($t1->id === $t2->id || in_array($t2->id, $processedIds, true)) {
                            continue;
                        }

                        $name2 = explode(',', $t2->nama)[0];
                        $clean2 = preg_replace('/[^A-Z]/', '', strtoupper($name2));

                        $isNameMatch = ($clean1 === $clean2);
                        $isNuptkMatch = (! empty($t1->nuptk) && $t1->nuptk === $t2->nuptk);
                        $isNipMatch = (! empty($t1->nip) && $t1->nip === $t2->nip);

                        if (! ($isNameMatch || $isNuptkMatch || $isNipMatch)) {
                            continue;
                        }

                        $t1HasDegrees = str_contains($t1->nama, ',');
                        $t2HasDegrees = str_contains($t2->nama, ',');

                        $manual = collect($manualSelections)->first(function ($sel) use ($t1, $t2) {
                            return ($sel['keep_id'] == $t1->id && $sel['drop_id'] == $t2->id) ||
                                ($sel['keep_id'] == $t2->id && $sel['drop_id'] == $t1->id);
                        });

                        if ($manual) {
                            $keep = $t1->id == $manual['keep_id'] ? $t1 : $t2;
                            $drop = $t1->id == $manual['drop_id'] ? $t1 : $t2;
                        } else {
                            $score1 = (! empty($t1->nomor_induk_maarif) ? 10 : 0) + ($t1HasDegrees ? 5 : 0) + (! empty($t1->nuptk) ? 2 : 0);
                            $score2 = (! empty($t2->nomor_induk_maarif) ? 10 : 0) + ($t2HasDegrees ? 5 : 0) + (! empty($t2->nuptk) ? 2 : 0);
                            $keep = $score1 >= $score2 ? $t1 : $t2;
                            $drop = $score1 >= $score2 ? $t2 : $t1;
                        }

                        if ($isDryRun) {
                            $dryRunSamples[] = [
                                'type' => 'name_match',
                                'keep_id' => $keep->id,
                                'drop_id' => $drop->id,
                                'keep_name' => $keep->nama,
                                'drop_name' => $drop->nama,
                                'keep_nim' => $keep->nomor_induk_maarif,
                                'drop_nim' => $drop->nomor_induk_maarif,
                            ];
                            $mergedCount++;
                            $processedIds[] = $drop->id;
                            continue;
                        }

                        $fields = [
                            'school_id', 'nomor_induk_maarif', 'nuptk', 'nip', 'tempat_lahir', 'tanggal_lahir',
                            'jenis_kelamin', 'mapel', 'status', 'tmt', 'is_certified', 'pdpkpnu',
                            'pendidikan_terakhir', 'phone_number',
                        ];
                        foreach ($fields as $field) {
                            if (empty($keep->$field) && ! empty($drop->$field)) {
                                $keep->$field = $drop->$field;
                            }
                        }

                        $keep->save();
                        $dropName = $drop->nama;
                        $drop->delete();

                        ActivityLog::create([
                            'description' => "Merge otomatis duplikat nama: {$dropName} digabungkan ke {$keep->nama}.",
                            'event' => 'deduplicate_teacher',
                            'log_name' => 'master',
                            'subject_id' => $keep->id,
                            'subject_type' => get_class($keep),
                            'causer_id' => $user->id,
                            'causer_type' => get_class($user),
                            'school_id' => $keep->school_id,
                        ]);

                        $mergedCount++;
                        $processedIds[] = $drop->id;
                    }
                }
            };

            // 2a. Deduplicate within same school_id
            $schools = $applyRoleFilter(Teacher::withoutTenantScope())
                ->select('school_id')
                ->distinct()
                ->whereNotNull('school_id')
                ->pluck('school_id');

            foreach ($schools as $schoolId) {
                $schoolTeachers = Teacher::withoutTenantScope()
                    ->where('school_id', $schoolId)
                    ->orderBy('created_at', 'asc')
                    ->get();
                $processDuplicateGroup($schoolTeachers);
            }

            // 2b. Deduplicate within same unit_kerja
            $units = $applyRoleFilter(Teacher::withoutTenantScope())
                ->select('unit_kerja')
                ->distinct()
                ->whereNotNull('unit_kerja')
                ->where('unit_kerja', '!=', '')
                ->pluck('unit_kerja');

            foreach ($units as $unitKerja) {
                $unitTeachers = Teacher::withoutTenantScope()
                    ->where('unit_kerja', $unitKerja)
                    ->orderBy('created_at', 'asc')
                    ->get();
                $processDuplicateGroup($unitTeachers);
            }

            // 2c. Deduplicate based on exact NUPTK match
            $nuptks = $applyRoleFilter(Teacher::withoutTenantScope())
                ->select('nuptk')
                ->distinct()
                ->whereNotNull('nuptk')
                ->where('nuptk', '!=', '')
                ->pluck('nuptk');

            foreach ($nuptks as $nuptk) {
                $nuptkTeachers = Teacher::withoutTenantScope()
                    ->where('nuptk', $nuptk)
                    ->orderBy('created_at', 'asc')
                    ->get();
                $processDuplicateGroup($nuptkTeachers);
            }

            // 2d. Deduplicate based on exact NIP match
            $nips = $applyRoleFilter(Teacher::withoutTenantScope())
                ->select('nip')
                ->distinct()
                ->whereNotNull('nip')
                ->where('nip', '!=', '')
                ->whereRaw("LENGTH(nip) != 9 OR nip NOT LIKE '1134%'")
                ->pluck('nip');

            foreach ($nips as $nip) {
                $nipTeachers = Teacher::withoutTenantScope()
                    ->where('nip', $nip)
                    ->orderBy('created_at', 'asc')
                    ->get();
                $processDuplicateGroup($nipTeachers);
            }

            // 3. Clear NIP that actually holds a 9-digit NIM (1134xxxxx)
            if (! $isDryRun) {
                $applyRoleFilter(Teacher::withoutTenantScope())
                    ->where('nip', 'like', '1134%')
                    ->whereRaw('LENGTH(nip) = 9')
                    ->update(['nip' => null]);
            }
        };

        if ($isDryRun) {
            $executeDeduplication();

            return [
                'merged_count' => $mergedCount,
                'samples' => $dryRunSamples,
                'message' => "Simulasi: $mergedCount data ganda terdeteksi (Berdasarkan NIM Nyasar & Kesamaan Nama).",
            ];
        }

        DB::transaction($executeDeduplication);

        return [
            'merged_count' => $mergedCount,
            'message' => "Berhasil menggabungkan $mergedCount data ganda.",
        ];
    }
}
