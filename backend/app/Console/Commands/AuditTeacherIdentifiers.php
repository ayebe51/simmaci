<?php

namespace App\Console\Commands;

use App\Services\NormalizationService;
use App\Services\RlsContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AuditTeacherIdentifiers extends Command
{
    protected $signature = 'teachers:audit-nuptk
                            {--json : Output report as JSON}
                            {--fail-on-issues : Return exit code 1 when duplicates or missing unique indexes are found}';

    protected $description = 'Read-only audit of teacher NUPTK and nomor_induk_maarif integrity, normalization anomalies, duplicates, and unique index status (DEC-04).';

    public function handle(NormalizationService $normalizer): int
    {
        $report = RlsContext::runAsPrivileged(function () use ($normalizer): array {
            $driver = DB::connection()->getDriverName();
            $teachers = DB::table('teachers')
                ->select(['id', 'school_id', 'nama', 'nuptk', 'nomor_induk_maarif', 'deleted_at'])
                ->orderBy('id')
                ->get();

            $nuptkStats = [
                'active_total' => 0,
                'null_count' => 0,
                'empty_count' => 0,
                'whitespace_only_count' => 0,
                'untrimmed_count' => 0,
                'invalid_format_count' => 0,
            ];

            $nimStats = [
                'active_total' => 0,
                'null_count' => 0,
                'empty_count' => 0,
                'whitespace_only_count' => 0,
                'untrimmed_count' => 0,
            ];

            $activeNuptkBuckets = [];
            $deletedNuptkBuckets = [];
            $activeNimBuckets = [];
            $deletedNimBuckets = [];

            foreach ($teachers as $row) {
                $isDeleted = $row->deleted_at !== null;
                $rawNuptk = $row->nuptk;
                $rawNim = $row->nomor_induk_maarif;

                if (! $isDeleted) {
                    $nuptkStats['active_total']++;
                    if ($rawNuptk === null) {
                        $nuptkStats['null_count']++;
                    } elseif ($rawNuptk === '') {
                        $nuptkStats['empty_count']++;
                    } elseif (trim((string) $rawNuptk) === '') {
                        $nuptkStats['whitespace_only_count']++;
                    } elseif ((string) $rawNuptk !== trim((string) $rawNuptk)) {
                        $nuptkStats['untrimmed_count']++;
                    }

                    $normNuptk = $normalizer->normalizeNuptk($rawNuptk);
                    if ($normNuptk !== null) {
                        if (! preg_match('/^\d{16}$/', $normNuptk)) {
                            $nuptkStats['invalid_format_count']++;
                        }
                        $activeNuptkBuckets[$normNuptk][] = [
                            'id' => $row->id,
                            'school_id' => $row->school_id,
                            'nama' => $row->nama,
                            'raw_nuptk' => $rawNuptk,
                        ];
                    }

                    $nimStats['active_total']++;
                    if ($rawNim === null) {
                        $nimStats['null_count']++;
                    } elseif ($rawNim === '') {
                        $nimStats['empty_count']++;
                    } elseif (trim((string) $rawNim) === '') {
                        $nimStats['whitespace_only_count']++;
                    } elseif ((string) $rawNim !== trim((string) $rawNim)) {
                        $nimStats['untrimmed_count']++;
                    }

                    $normNim = $normalizer->normalizeNim($rawNim);
                    if ($normNim !== null) {
                        $activeNimBuckets[$normNim][] = [
                            'id' => $row->id,
                            'school_id' => $row->school_id,
                            'nama' => $row->nama,
                            'raw_nim' => $rawNim,
                        ];
                    }
                } else {
                    $normNuptk = $normalizer->normalizeNuptk($rawNuptk);
                    if ($normNuptk !== null) {
                        $deletedNuptkBuckets[$normNuptk][] = $row->id;
                    }
                    $normNim = $normalizer->normalizeNim($rawNim);
                    if ($normNim !== null) {
                        $deletedNimBuckets[$normNim][] = $row->id;
                    }
                }
            }

            $nuptkDuplicates = [];
            foreach ($activeNuptkBuckets as $norm => $rows) {
                if (count($rows) > 1) {
                    $nuptkDuplicates[] = [
                        'normalized_nuptk' => $norm,
                        'count' => count($rows),
                        'cross_tenant' => count(array_unique(array_column($rows, 'school_id'))) > 1,
                        'records' => $rows,
                    ];
                }
            }

            $nimDuplicates = [];
            foreach ($activeNimBuckets as $norm => $rows) {
                if (count($rows) > 1) {
                    $nimDuplicates[] = [
                        'normalized_nim' => $norm,
                        'count' => count($rows),
                        'cross_tenant' => count(array_unique(array_column($rows, 'school_id'))) > 1,
                        'records' => $rows,
                    ];
                }
            }

            $nuptkSoftDeletedConflicts = array_values(array_intersect(array_keys($activeNuptkBuckets), array_keys($deletedNuptkBuckets)));
            $nimSoftDeletedConflicts = array_values(array_intersect(array_keys($activeNimBuckets), array_keys($deletedNimBuckets)));

            $indexes = [
                'driver' => $driver,
                'teachers_nomor_induk_maarif_unique_exists' => null,
                'teachers_nuptk_unique_exists' => null,
            ];

            if ($driver === 'pgsql') {
                $pgIndexes = DB::select("
                    SELECT indexname
                    FROM pg_indexes
                    WHERE schemaname = 'public'
                      AND tablename = 'teachers'
                      AND indexname IN ('teachers_nomor_induk_maarif_unique', 'teachers_nuptk_unique')
                ");
                $found = array_column($pgIndexes, 'indexname');
                $indexes['teachers_nomor_induk_maarif_unique_exists'] = in_array('teachers_nomor_induk_maarif_unique', $found, true);
                $indexes['teachers_nuptk_unique_exists'] = in_array('teachers_nuptk_unique', $found, true);
            }

            return [
                'read_only' => true,
                'nuptk' => array_merge($nuptkStats, [
                    'duplicate_groups_count' => count($nuptkDuplicates),
                    'duplicate_groups' => $nuptkDuplicates,
                    'soft_deleted_conflicts' => $nuptkSoftDeletedConflicts,
                ]),
                'nomor_induk_maarif' => array_merge($nimStats, [
                    'duplicate_groups_count' => count($nimDuplicates),
                    'duplicate_groups' => $nimDuplicates,
                    'soft_deleted_conflicts' => $nimSoftDeletedConflicts,
                ]),
                'indexes' => $indexes,
            ];
        });

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } else {
            $this->info('=== SIMMACI Teacher Identifiers Read-Only Audit (P2.3) ===');
            $this->line('NUPTK active=' . $report['nuptk']['active_total']
                . ' | null=' . $report['nuptk']['null_count']
                . ' | empty=' . $report['nuptk']['empty_count']
                . ' | ws=' . $report['nuptk']['whitespace_only_count']
                . ' | untrimmed=' . $report['nuptk']['untrimmed_count']
                . ' | non_16digit=' . $report['nuptk']['invalid_format_count']
                . ' | dup_groups=' . $report['nuptk']['duplicate_groups_count']);
            $this->line('NIM   active=' . $report['nomor_induk_maarif']['active_total']
                . ' | dup_groups=' . $report['nomor_induk_maarif']['duplicate_groups_count']);

            if ($report['indexes']['driver'] === 'pgsql') {
                $this->line('Indexes (pg_indexes):'
                    . ' teachers_nomor_induk_maarif_unique=' . ($report['indexes']['teachers_nomor_induk_maarif_unique_exists'] ? 'EXISTS' : 'MISSING')
                    . ', teachers_nuptk_unique=' . ($report['indexes']['teachers_nuptk_unique_exists'] ? 'EXISTS' : 'MISSING'));
            }
        }

        $hasIssues = $report['nuptk']['duplicate_groups_count'] > 0
            || $report['nomor_induk_maarif']['duplicate_groups_count'] > 0
            || $report['indexes']['teachers_nomor_induk_maarif_unique_exists'] === false;

        if ($this->option('fail-on-issues') && $hasIssues) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
