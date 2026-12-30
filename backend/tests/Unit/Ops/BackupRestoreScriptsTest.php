<?php

namespace Tests\Unit\Ops;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BackupRestoreScriptsTest extends TestCase
{
    private function repoRoot(): string
    {
        return dirname(base_path());
    }

    #[Test]
    public function backup_script_enforces_coolify_discovery_fail_loud_and_safe_credentials(): void
    {
        $path = $this->repoRoot() . '/scripts/backup-db-offsite.sh';
        $this->assertFileExists($path);

        $content = file_get_contents($path);
        $this->assertNotFalse($content);

        // Must use LF line endings for Linux VPS execution
        $this->assertStringNotContainsString("\r\n", $content, 'backup-db-offsite.sh must use LF line endings.');
        $this->assertStringStartsWith("#!/usr/bin/env bash\n", $content);
        $this->assertStringContainsString('set -euo pipefail', $content);
        $this->assertStringContainsString('umask 077', $content);

        // Persistent directory (not /tmp) and Coolify stack auto-discovery
        $this->assertStringContainsString('BACKUP_DIR="${BACKUP_DIR:-/var/backups/simmaci}"', $content);
        $this->assertStringContainsString('COOLIFY_STACK_ID=', $content);
        $this->assertStringNotContainsString('--network simmaci-network', $content);

        // Must verify dump with pg_restore --list and produce manifest + dual checksums
        $this->assertStringContainsString('pg_restore --list', $content);
        $this->assertStringContainsString('.manifest.json', $content);
        $this->assertStringContainsString('plaintext_sha256', $content);
        $this->assertStringContainsString('final_sha256', $content);
        $this->assertStringContainsString('rls_policy_count', $content);

        // Safe secret handling & Chainguard mc compatibility
        $this->assertStringContainsString('-pass env:BACKUP_ENCRYPTION_KEY', $content);
        $this->assertStringNotContainsString('-k "${ENCRYPTION_KEY}"', $content);
        $this->assertStringContainsString('--env-file "${TMP_ENV_FILE}"', $content);
        $this->assertStringContainsString('--entrypoint /bin/sh', $content);
        $this->assertStringContainsString('--user 0:0', $content);

        // Fail-loud gate MUST appear before retention pruning
        $failLoudPos = strpos($content, 'if [ "${REQUIRE_REMOTE_UPLOAD}" = "true" ] && [ "${UPLOAD_SUCCESS}" != "true" ]');
        $retentionPos = strpos($content, 'CURRENT_STEP="retention-pruning"');
        $this->assertNotFalse($failLoudPos, 'Fail-loud gate must be present.');
        $this->assertNotFalse($retentionPos, 'Retention step must be present.');
        $this->assertLessThan($retentionPos, $failLoudPos, 'Fail-loud gate must run BEFORE retention pruning.');

        // Failure alerting hook present
        $this->assertStringContainsString('BACKUP_ALERT_WEBHOOK_URL', $content);
    }

    #[Test]
    public function restore_drill_script_enforces_disposable_network_isolation_and_deep_validation(): void
    {
        $path = $this->repoRoot() . '/scripts/verify-backup-restore.sh';
        $this->assertFileExists($path);

        $content = file_get_contents($path);
        $this->assertNotFalse($content);

        // Must use LF line endings for Linux VPS execution
        $this->assertStringNotContainsString("\r\n", $content, 'verify-backup-restore.sh must use LF line endings.');
        $this->assertStringStartsWith("#!/usr/bin/env bash\n", $content);
        $this->assertStringContainsString('set -euo pipefail', $content);
        $this->assertStringContainsString('umask 077', $content);

        // Disposable isolation & Chainguard mc compatibility
        $this->assertStringContainsString('DRILL_CONTAINER="simmaci-restore-drill-${DRILL_ID}"', $content);
        $this->assertStringContainsString('--network none', $content);
        $this->assertStringContainsString('--entrypoint /bin/sh', $content);
        $this->assertStringContainsString('--user 0:0', $content);
        $this->assertStringContainsString('if [[ "${DRILL_CONTAINER}" == simmaci-restore-drill-* ]]', $content);
        $this->assertStringContainsString('if [[ "${DRILL_WORKDIR}" == /tmp/simmaci-restore-drill-* ]]', $content);
        $this->assertStringNotContainsString('postgres-data', $content);

        // Deep validation invariants: freshness (RPO), SHA-256, pg_restore --exit-on-error, indexes, RLS, rows, RTO
        $this->assertStringContainsString('MAX_BACKUP_AGE_HOURS', $content);
        $this->assertStringContainsString('ACTUAL_FINAL_SHA', $content);
        $this->assertStringContainsString('ACTUAL_PLAIN_SHA', $content);
        $this->assertStringContainsString('pg_restore', $content);
        $this->assertStringContainsString('--exit-on-error', $content);
        $this->assertStringContainsString('teachers_nomor_induk_maarif_unique', $content);
        $this->assertStringContainsString('SCHEMA DRIFT WARNING', $content);
        $this->assertStringContainsString('indisvalid = false', $content);
        $this->assertStringContainsString('rls_policy_count', $content);
        $this->assertStringContainsString('row_count.', $content);
        $this->assertStringContainsString('RTO_SECONDS', $content);
    }
}
