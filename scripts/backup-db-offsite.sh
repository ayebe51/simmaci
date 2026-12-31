#!/usr/bin/env bash
# ==============================================================================
# SIMMACI — Hardened PostgreSQL Backup, Manifest Snapshot & Remote Replication
# ==============================================================================
# Subfase P0.2 (Implementation Plan V2):
# - Auto-detects Coolify stack containers & Docker network (default stack:
#   yam0yy9a6l424v8j89hv7pqr), never matching coolify-db or unrelated stacks.
# - Stores backups in persistent owner-only directory (/var/backups/simmaci).
# - Produces custom-format pg_dump + pg_restore --list verification + SHA-256
#   checksums (plaintext & ciphertext) + JSON row-count/schema/RLS manifest.
# - Fails LOUD (exit 1) if dump verification or remote upload fails.
# - NEVER prunes old backups when today's upload fails.
# - Supports MinIO replication + optional external S3/R2/B2 offsite upload.
# - Never prints passwords/keys and never passes credentials in host CLI args.
#
# Usage:
#   bash scripts/backup-db-offsite.sh
#
# Recommended Host Cron (daily 02:00 WIB):
#   0 2 * * * /bin/bash /opt/simmaci-ops/backup-db-offsite.sh >> /var/log/simmaci-backup.log 2>&1
# ==============================================================================

set -euo pipefail
umask 077

# ── Runtime State & Alerting ──────────────────────────────────────────────────
CURRENT_STEP="initialization"
TMP_ENV_FILE=""
TMP_OFFSITE_ENV_FILE=""
UPLOAD_SUCCESS=false

send_failure_alert() {
    local exit_code="$1"
    local step_name="$2"
    echo "[ERROR] SIMMACI backup failed at step '${step_name}' (exit code ${exit_code}) at $(date -u '+%Y-%m-%dT%H:%M:%SZ')" >&2

    if [ -n "${BACKUP_ALERT_WEBHOOK_URL:-}" ] && command -v curl >/dev/null 2>&1; then
        local host_label
        host_label=$(hostname 2>/dev/null || echo "unknown-host")
        local payload
        payload=$(printf '{"service":"simmaci-backup","status":"FAILED","host":"%s","step":"%s","exit_code":%d,"timestamp_utc":"%s"}' \
            "${host_label}" "${step_name}" "${exit_code}" "$(date -u '+%Y-%m-%dT%H:%M:%SZ')")
        curl -fsS -m 10 -X POST -H "Content-Type: application/json" -d "${payload}" "${BACKUP_ALERT_WEBHOOK_URL}" >/dev/null 2>&1 || true
    fi
}

cleanup_temp_files() {
    if [ -n "${TMP_ENV_FILE}" ] && [ -f "${TMP_ENV_FILE}" ]; then
        rm -f "${TMP_ENV_FILE}"
    fi
    if [ -n "${TMP_OFFSITE_ENV_FILE}" ] && [ -f "${TMP_OFFSITE_ENV_FILE}" ]; then
        rm -f "${TMP_OFFSITE_ENV_FILE}"
    fi
}

on_error() {
    local exit_code=$?
    send_failure_alert "${exit_code}" "${CURRENT_STEP}"
    cleanup_temp_files
    exit "${exit_code}"
}

trap on_error ERR
trap cleanup_temp_files EXIT

# ── Configuration ─────────────────────────────────────────────────────────────
START_EPOCH=$(date +%s)
TIMESTAMP_UTC=$(date -u +"%Y%m%dT%H%M%SZ")
ISO_TIMESTAMP_UTC=$(date -u +"%Y-%m-%dT%H:%M:%SZ")

COOLIFY_STACK_ID="${COOLIFY_STACK_ID:-yam0yy9a6l424v8j89hv7pqr}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/simmaci}"
RETENTION_DAYS="${RETENTION_DAYS:-14}"
REQUIRE_REMOTE_UPLOAD="${REQUIRE_REMOTE_UPLOAD:-true}"
REQUIRE_EXTERNAL_OFFSITE="${REQUIRE_EXTERNAL_OFFSITE:-false}"

S3_BUCKET="${BACKUP_S3_BUCKET:-simmaci-storage}"
S3_PREFIX="${BACKUP_S3_PREFIX:-backups/database}"
MC_IMAGE="${MC_IMAGE:-cgr.dev/chainguard/minio-client:latest-dev}"

# Optional external offsite S3/R2/B2 replication (via mc container or aws CLI)
OFFSITE_S3_BUCKET="${OFFSITE_S3_BUCKET:-}"
OFFSITE_S3_PREFIX="${OFFSITE_S3_PREFIX:-simmaci/database}"
OFFSITE_S3_ENDPOINT_URL="${OFFSITE_S3_ENDPOINT_URL:-}"
OFFSITE_S3_REGION="${OFFSITE_S3_REGION:-us-east-1}"
OFFSITE_S3_ACCESS_KEY_ID="${OFFSITE_S3_ACCESS_KEY_ID:-}"
OFFSITE_S3_SECRET_ACCESS_KEY="${OFFSITE_S3_SECRET_ACCESS_KEY:-}"

# Optional AES-256-CBC encryption key (passed via env:BACKUP_ENCRYPTION_KEY, never CLI args)
ENCRYPTION_KEY="${BACKUP_ENCRYPTION_KEY:-}"

# ── 1. Auto-Detect Coolify Containers & Network ───────────────────────────────
CURRENT_STEP="container-discovery"

detect_db_container() {
    if [ -n "${DB_CONTAINER:-}" ]; then
        echo "${DB_CONTAINER}"
        return 0
    fi
    if ! command -v docker >/dev/null 2>&1; then
        return 1
    fi
    local found
    found=$(docker ps --format '{{.Names}}' | grep -E "^db-${COOLIFY_STACK_ID}(-|$)" | head -n1 || true)
    if [ -z "${found}" ]; then
        found=$(docker ps --format '{{.Names}}' | grep -E '^simmaci-db$' | head -n1 || true)
    fi
    echo "${found}"
}

detect_minio_container() {
    if [ -n "${MINIO_CONTAINER:-}" ]; then
        echo "${MINIO_CONTAINER}"
        return 0
    fi
    if ! command -v docker >/dev/null 2>&1; then
        return 1
    fi
    local found
    found=$(docker ps --format '{{.Names}}' | grep -E "^minio-${COOLIFY_STACK_ID}(-|$)" | head -n1 || true)
    if [ -z "${found}" ]; then
        found=$(docker ps --format '{{.Names}}' | grep -E '^simmaci-minio$' | head -n1 || true)
    fi
    echo "${found}"
}

detect_docker_network() {
    local target_container="$1"
    if [ -n "${DOCKER_NETWORK:-}" ]; then
        echo "${DOCKER_NETWORK}"
        return 0
    fi
    if [ -z "${target_container}" ]; then
        return 1
    fi
    local nets preferred
    nets=$(docker inspect "${target_container}" --format '{{range $k,$v := .NetworkSettings.Networks}}{{$k}} {{end}}' 2>/dev/null || true)
    preferred=$(echo "${nets}" | tr ' ' '\n' | grep -E 'simmaci-network$' | head -n1 || true)
    if [ -n "${preferred}" ]; then
        echo "${preferred}"
    else
        echo "${nets}" | awk '{print $1}'
    fi
}

RESOLVED_DB_CONTAINER=$(detect_db_container || true)
RESOLVED_MINIO_CONTAINER=$(detect_minio_container || true)
RESOLVED_NETWORK=$(detect_docker_network "${RESOLVED_DB_CONTAINER}" || true)

# Resolve non-secret DB metadata safely from container if not provided
if [ -n "${RESOLVED_DB_CONTAINER}" ]; then
    DB_NAME="${DB_DATABASE:-$(docker exec "${RESOLVED_DB_CONTAINER}" printenv POSTGRES_DB 2>/dev/null || echo 'sim_maarif')}"
    DB_USER="${DB_USERNAME:-$(docker exec "${RESOLVED_DB_CONTAINER}" printenv POSTGRES_USER 2>/dev/null || echo 'sim_user')}"
else
    DB_NAME="${DB_DATABASE:-${POSTGRES_DB:-sim_maarif}}"
    DB_USER="${DB_USERNAME:-${POSTGRES_USER:-sim_user}}"
fi

BACKUP_BASENAME="simmaci_db_${DB_NAME}_${TIMESTAMP_UTC}"
DUMP_FILEPATH="${BACKUP_DIR}/${BACKUP_BASENAME}.dump"
PLAINTEXT_SHA_FILE="${DUMP_FILEPATH}.sha256"
MANIFEST_FILEPATH="${BACKUP_DIR}/${BACKUP_BASENAME}.manifest.json"
FINAL_FILEPATH="${DUMP_FILEPATH}"
FINAL_SHA_FILE="${PLAINTEXT_SHA_FILE}"

echo "================================================================"
echo "  SIMMACI HARDENED POSTGRESQL BACKUP & REPLICATION (P0.2)"
echo "================================================================"
echo "Timestamp UTC  : ${ISO_TIMESTAMP_UTC}"
echo "Stack ID       : ${COOLIFY_STACK_ID}"
echo "DB Container   : ${RESOLVED_DB_CONTAINER:-<direct-cli>}"
echo "MinIO Container: ${RESOLVED_MINIO_CONTAINER:-<none>}"
echo "Docker Network : ${RESOLVED_NETWORK:-<none>}"
echo "Database       : ${DB_NAME} (user: ${DB_USER})"
echo "Local Dir      : ${BACKUP_DIR}"
echo "Remote Bucket  : ${S3_BUCKET}/${S3_PREFIX}"
echo "----------------------------------------------------------------"

# ── 2. Prepare Persistent Directory ───────────────────────────────────────────
CURRENT_STEP="prepare-directory"
mkdir -p "${BACKUP_DIR}"
chmod 700 "${BACKUP_DIR}"

# ── 3. Execute & Verify PostgreSQL Dump ───────────────────────────────────────
CURRENT_STEP="pg-dump"
echo "[1/6] Executing custom-format pg_dump..."

if [ -n "${RESOLVED_DB_CONTAINER}" ]; then
    docker exec "${RESOLVED_DB_CONTAINER}" sh -c 'PGPASSWORD="$POSTGRES_PASSWORD" pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" -F c -b --no-password' > "${DUMP_FILEPATH}"
    # Verify archive structure immediately using pg_restore --list inside container
    CURRENT_STEP="pg-dump-verify"
    docker exec -i "${RESOLVED_DB_CONTAINER}" pg_restore --list < "${DUMP_FILEPATH}" >/dev/null
elif command -v pg_dump >/dev/null 2>&1; then
    PGPASSWORD="${DB_PASSWORD:-${POSTGRES_PASSWORD:-}}" pg_dump \
        -h "${DB_HOST:-127.0.0.1}" -p "${DB_PORT:-5432}" \
        -U "${DB_USER}" -d "${DB_NAME}" -F c -b > "${DUMP_FILEPATH}"
    CURRENT_STEP="pg-dump-verify"
    pg_restore --list "${DUMP_FILEPATH}" >/dev/null
else
    echo "[ERROR] Neither SIMMACI PostgreSQL container nor local pg_dump CLI was found." >&2
    exit 1
fi

DUMP_SIZE_BYTES=$(wc -c < "${DUMP_FILEPATH}" | tr -d ' ')
if [ "${DUMP_SIZE_BYTES}" -le 0 ]; then
    echo "[ERROR] Generated dump file is empty (0 bytes)." >&2
    exit 1
fi
DUMP_SIZE_HUMAN=$(du -h "${DUMP_FILEPATH}" | cut -f1)
echo "OK: pg_dump verified (${DUMP_SIZE_HUMAN}, ${DUMP_SIZE_BYTES} bytes)."

# ── 4. Compute Plaintext SHA-256 & Capture Manifest Snapshot ──────────────────
CURRENT_STEP="checksum-and-manifest"
echo "[2/6] Computing plaintext SHA-256 and capturing schema/row-count manifest..."

compute_sha256() {
    local target="$1"
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "${target}" | awk '{print $1}'
    else
        shasum -a 256 "${target}" | awk '{print $1}'
    fi
}

PLAINTEXT_SHA256=$(compute_sha256 "${DUMP_FILEPATH}")
printf "%s  %s\n" "${PLAINTEXT_SHA256}" "$(basename "${DUMP_FILEPATH}")" > "${PLAINTEXT_SHA_FILE}"

run_psql_scalar() {
    local sql="$1"
    if [ -n "${RESOLVED_DB_CONTAINER}" ]; then
        docker exec "${RESOLVED_DB_CONTAINER}" sh -c "psql -U \"\$POSTGRES_USER\" -d \"\$POSTGRES_DB\" -t -A -c \"$sql\""
    else
        PGPASSWORD="${DB_PASSWORD:-${POSTGRES_PASSWORD:-}}" psql \
            -h "${DB_HOST:-127.0.0.1}" -p "${DB_PORT:-5432}" \
            -U "${DB_USER}" -d "${DB_NAME}" -t -A -c "${sql}"
    fi
}

PG_SERVER_VERSION=$(run_psql_scalar "SHOW server_version;")
PUBLIC_TABLE_COUNT=$(run_psql_scalar "SELECT COUNT(*) FROM pg_tables WHERE schemaname = 'public';")
VALID_INDEX_COUNT=$(run_psql_scalar "SELECT COUNT(*) FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND i.indisvalid = true;")
INVALID_INDEX_COUNT=$(run_psql_scalar "SELECT COUNT(*) FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND i.indisvalid = false;")
RLS_ENABLED_COUNT=$(run_psql_scalar "SELECT COUNT(*) FROM pg_tables WHERE schemaname = 'public' AND rowsecurity = true;")
RLS_POLICY_COUNT=$(run_psql_scalar "SELECT COUNT(*) FROM pg_policies WHERE schemaname = 'public';")
SEQUENCE_COUNT=$(run_psql_scalar "SELECT COUNT(*) FROM pg_sequences WHERE schemaname = 'public';")
NIM_UNIQUE_VALID=$(run_psql_scalar "SELECT COUNT(*) FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = 'teachers_nomor_induk_maarif_unique' AND i.indisvalid = true;")
NUPTK_UNIQUE_VALID=$(run_psql_scalar "SELECT COUNT(*) FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = 'teachers_nuptk_unique' AND i.indisvalid = true;")

CORE_TABLES=("schools" "teachers" "students" "sk_documents" "users" "ppdb_periods" "ppdb_registrations" "meetings" "activity_logs")
ROW_COUNT_JSON_ENTRIES=""
for tbl in "${CORE_TABLES[@]}"; do
    exists=$(run_psql_scalar "SELECT CASE WHEN to_regclass('public.${tbl}') IS NOT NULL THEN 1 ELSE 0 END;")
    if [ "${exists}" = "1" ]; then
        cnt=$(run_psql_scalar "SELECT COUNT(*) FROM public.${tbl};")
    else
        cnt="-1"
    fi
    if [ -n "${ROW_COUNT_JSON_ENTRIES}" ]; then
        ROW_COUNT_JSON_ENTRIES="${ROW_COUNT_JSON_ENTRIES},"
    fi
    ROW_COUNT_JSON_ENTRIES="${ROW_COUNT_JSON_ENTRIES}\n    \"${tbl}\": ${cnt}"
done

# ── 5. Optional AES-256-CBC Encryption (No Secrets in Process List) ───────────
CURRENT_STEP="encryption"
ENCRYPTED_FLAG="false"
FINAL_SHA256="${PLAINTEXT_SHA256}"

if [ -n "${ENCRYPTION_KEY}" ]; then
    echo "[3/6] Encrypting archive with AES-256-CBC (PBKDF2 100k iterations)..."
    ENCRYPTED_FILEPATH="${DUMP_FILEPATH}.enc"
    BACKUP_ENCRYPTION_KEY="${ENCRYPTION_KEY}" openssl enc -aes-256-cbc -salt -pbkdf2 -iter 100000 \
        -in "${DUMP_FILEPATH}" \
        -out "${ENCRYPTED_FILEPATH}" \
        -pass env:BACKUP_ENCRYPTION_KEY

    rm -f "${DUMP_FILEPATH}"
    FINAL_FILEPATH="${ENCRYPTED_FILEPATH}"
    FINAL_SHA_FILE="${ENCRYPTED_FILEPATH}.sha256"
    FINAL_SHA256=$(compute_sha256 "${FINAL_FILEPATH}")
    printf "%s  %s\n" "${FINAL_SHA256}" "$(basename "${FINAL_FILEPATH}")" > "${FINAL_SHA_FILE}"
    ENCRYPTED_FLAG="true"
    echo "OK: Encrypted archive generated: $(basename "${FINAL_FILEPATH}")"
else
    echo "[3/6] Skipping extra encryption (BACKUP_ENCRYPTION_KEY not set)."
fi

FINAL_SIZE_BYTES=$(wc -c < "${FINAL_FILEPATH}" | tr -d ' ')

# Write manifest JSON after final file & checksums are known
cat > "${MANIFEST_FILEPATH}" <<EOF
{
  "schema_version": 2,
  "timestamp_utc": "${ISO_TIMESTAMP_UTC}",
  "timestamp_epoch": ${START_EPOCH},
  "stack_id": "${COOLIFY_STACK_ID}",
  "database": "${DB_NAME}",
  "pg_server_version": "${PG_SERVER_VERSION}",
  "dump_filename": "$(basename "${DUMP_FILEPATH}")",
  "final_filename": "$(basename "${FINAL_FILEPATH}")",
  "encrypted": ${ENCRYPTED_FLAG},
  "dump_size_bytes": ${DUMP_SIZE_BYTES},
  "final_size_bytes": ${FINAL_SIZE_BYTES},
  "plaintext_sha256": "${PLAINTEXT_SHA256}",
  "final_sha256": "${FINAL_SHA256}",
  "schema_summary": {
    "public_table_count": ${PUBLIC_TABLE_COUNT},
    "valid_index_count": ${VALID_INDEX_COUNT},
    "invalid_index_count": ${INVALID_INDEX_COUNT},
    "rls_enabled_table_count": ${RLS_ENABLED_COUNT},
    "rls_policy_count": ${RLS_POLICY_COUNT},
    "sequence_count": ${SEQUENCE_COUNT},
    "teachers_nim_unique_valid": ${NIM_UNIQUE_VALID},
    "teachers_nuptk_unique_valid": ${NUPTK_UNIQUE_VALID}
  },
  "table_row_counts": {$(printf '%b' "${ROW_COUNT_JSON_ENTRIES}")
  }
}
EOF
echo "OK: Manifest snapshot written: $(basename "${MANIFEST_FILEPATH}")"

# ── 6. Remote Upload to MinIO (+ Optional External Offsite S3/R2/B2) ──────────
CURRENT_STEP="remote-upload"
echo "[4/6] Uploading archive, checksums, and manifest to MinIO..."

FILES_TO_UPLOAD=("${FINAL_FILEPATH}" "${PLAINTEXT_SHA_FILE}" "${MANIFEST_FILEPATH}")
if [ "${FINAL_SHA_FILE}" != "${PLAINTEXT_SHA_FILE}" ]; then
    FILES_TO_UPLOAD+=("${FINAL_SHA_FILE}")
fi

if [ -n "${RESOLVED_MINIO_CONTAINER}" ] && [ -n "${RESOLVED_NETWORK}" ] && command -v docker >/dev/null 2>&1; then
    # Use dedicated MINIO_ACCESS_KEY/MINIO_SECRET_KEY so external AWS_ACCESS_KEY_ID never collides with MinIO
    MINIO_USER="${MINIO_ACCESS_KEY:-$(docker exec "${RESOLVED_MINIO_CONTAINER}" printenv MINIO_ROOT_USER 2>/dev/null || true)}"
    MINIO_PASS="${MINIO_SECRET_KEY:-$(docker exec "${RESOLVED_MINIO_CONTAINER}" printenv MINIO_ROOT_PASSWORD 2>/dev/null || true)}"
    MINIO_ENDPOINT="${BACKUP_MINIO_ENDPOINT:-http://${RESOLVED_MINIO_CONTAINER}:9000}"

    if [ -z "${MINIO_USER}" ] || [ -z "${MINIO_PASS}" ]; then
        echo "[ERROR] MinIO credentials could not be resolved from environment or container." >&2
        exit 1
    fi

    # Write temporary 0600 env file so credentials are never visible in host ps aux
    TMP_ENV_FILE=$(mktemp /tmp/simmaci-mc-env.XXXXXX)
    chmod 600 "${TMP_ENV_FILE}"
    {
        printf 'MINIO_ENDPOINT=%s\n' "${MINIO_ENDPOINT}"
        printf 'MINIO_USER=%s\n' "${MINIO_USER}"
        printf 'MINIO_PASS=%s\n' "${MINIO_PASS}"
        printf 'S3_BUCKET=%s\n' "${S3_BUCKET}"
        printf 'S3_PREFIX=%s\n' "${S3_PREFIX}"
    } > "${TMP_ENV_FILE}"

    COPY_ARGS=""
    for f in "${FILES_TO_UPLOAD[@]}"; do
        COPY_ARGS="${COPY_ARGS} \"/backups/$(basename "${f}")\""
    done

    docker run --rm \
        --user 0:0 \
        --entrypoint /bin/sh \
        --network "${RESOLVED_NETWORK}" \
        --env-file "${TMP_ENV_FILE}" \
        -v "${BACKUP_DIR}:/backups:ro" \
        "${MC_IMAGE}" \
        -c "set -e; MC_BIN=\$(command -v mc || echo /usr/bin/mc); \"\$MC_BIN\" alias set simmaci \"\$MINIO_ENDPOINT\" \"\$MINIO_USER\" \"\$MINIO_PASS\" >/dev/null; \"\$MC_BIN\" mb --ignore-existing \"simmaci/\$S3_BUCKET\" >/dev/null 2>&1 || true; for f in ${COPY_ARGS}; do \"\$MC_BIN\" cp \"\$f\" \"simmaci/\$S3_BUCKET/\$S3_PREFIX/\"; done"

    UPLOAD_SUCCESS=true
    echo "OK: Uploaded to MinIO (${S3_BUCKET}/${S3_PREFIX}) via network '${RESOLVED_NETWORK}'."
else
    echo "[ERROR] MinIO container or Docker network not detected for stack '${COOLIFY_STACK_ID}'." >&2
fi

# Optional external offsite replication (AWS S3 / Cloudflare R2 / Backblaze B2)
EXTERNAL_OFFSITE_OK=false
if [ -n "${OFFSITE_S3_BUCKET}" ]; then
    CURRENT_STEP="external-offsite-upload"
    echo "[4b/6] Replicating to external offsite bucket ${OFFSITE_S3_BUCKET}/${OFFSITE_S3_PREFIX}..."

    if [ -n "${OFFSITE_S3_ACCESS_KEY_ID}" ] && [ -n "${OFFSITE_S3_SECRET_ACCESS_KEY}" ] && command -v docker >/dev/null 2>&1; then
        OFFSITE_ENDPOINT="${OFFSITE_S3_ENDPOINT_URL:-https://s3.${OFFSITE_S3_REGION}.amazonaws.com}"
        TMP_OFFSITE_ENV_FILE=$(mktemp /tmp/simmaci-offsite-mc.XXXXXX)
        chmod 600 "${TMP_OFFSITE_ENV_FILE}"
        {
            printf 'OFFSITE_ENDPOINT=%s\n' "${OFFSITE_ENDPOINT}"
            printf 'OFFSITE_ACCESS_KEY=%s\n' "${OFFSITE_S3_ACCESS_KEY_ID}"
            printf 'OFFSITE_SECRET_KEY=%s\n' "${OFFSITE_S3_SECRET_ACCESS_KEY}"
            printf 'OFFSITE_S3_BUCKET=%s\n' "${OFFSITE_S3_BUCKET}"
            printf 'OFFSITE_S3_PREFIX=%s\n' "${OFFSITE_S3_PREFIX}"
        } > "${TMP_OFFSITE_ENV_FILE}"

        OFFSITE_COPY_ARGS=""
        for f in "${FILES_TO_UPLOAD[@]}"; do
            OFFSITE_COPY_ARGS="${OFFSITE_COPY_ARGS} \"/backups/$(basename "${f}")\""
        done

        docker run --rm \
            --user 0:0 \
            --entrypoint /bin/sh \
            --env-file "${TMP_OFFSITE_ENV_FILE}" \
            -v "${BACKUP_DIR}:/backups:ro" \
            "${MC_IMAGE}" \
            -c "set -e; MC_BIN=\$(command -v mc || echo /usr/bin/mc); \"\$MC_BIN\" alias set offsite \"\$OFFSITE_ENDPOINT\" \"\$OFFSITE_ACCESS_KEY\" \"\$OFFSITE_SECRET_KEY\" --api S3v4 >/dev/null; \"\$MC_BIN\" mb --ignore-existing \"offsite/\$OFFSITE_S3_BUCKET\" >/dev/null 2>&1 || true; for f in ${OFFSITE_COPY_ARGS}; do \"\$MC_BIN\" cp \"\$f\" \"offsite/\$OFFSITE_S3_BUCKET/\$OFFSITE_S3_PREFIX/\"; done"

        rm -f "${TMP_OFFSITE_ENV_FILE}"
        TMP_OFFSITE_ENV_FILE=""
        EXTERNAL_OFFSITE_OK=true
        echo "OK: External offsite upload succeeded via mc container."
    elif command -v aws >/dev/null 2>&1; then
        AWS_ARGS=()
        if [ -n "${OFFSITE_S3_ENDPOINT_URL}" ]; then
            AWS_ARGS+=(--endpoint-url "${OFFSITE_S3_ENDPOINT_URL}")
        fi
        for f in "${FILES_TO_UPLOAD[@]}"; do
            AWS_ACCESS_KEY_ID="${OFFSITE_S3_ACCESS_KEY_ID:-${AWS_ACCESS_KEY_ID:-}}" \
            AWS_SECRET_ACCESS_KEY="${OFFSITE_S3_SECRET_ACCESS_KEY:-${AWS_SECRET_ACCESS_KEY:-}}" \
            AWS_DEFAULT_REGION="${OFFSITE_S3_REGION}" \
            aws "${AWS_ARGS[@]}" s3 cp "${f}" "s3://${OFFSITE_S3_BUCKET}/${OFFSITE_S3_PREFIX}/$(basename "${f}")"
        done
        EXTERNAL_OFFSITE_OK=true
        echo "OK: External offsite upload succeeded via aws CLI."
    else
        echo "[ERROR] OFFSITE_S3_BUCKET is set but neither mc credentials (OFFSITE_S3_ACCESS_KEY_ID/SECRET) nor aws CLI are available." >&2
        exit 1
    fi
fi

# FAIL-LOUD GATE: Never report success and never prune if required upload failed
if [ "${REQUIRE_REMOTE_UPLOAD}" = "true" ] && [ "${UPLOAD_SUCCESS}" != "true" ]; then
    echo "[ERROR] Remote backup upload FAILED (REQUIRE_REMOTE_UPLOAD=true). Skipping retention pruning to preserve older backups." >&2
    exit 1
fi
if [ "${REQUIRE_EXTERNAL_OFFSITE}" = "true" ] && [ "${EXTERNAL_OFFSITE_OK}" != "true" ]; then
    echo "[ERROR] External offsite upload FAILED (REQUIRE_EXTERNAL_OFFSITE=true). Skipping retention pruning." >&2
    exit 1
fi

# ── 7. Safe Retention Policy (Runs ONLY after verified upload) ────────────────
CURRENT_STEP="retention-pruning"
echo "[5/6] Applying retention policy (${RETENTION_DAYS} days)..."

find "${BACKUP_DIR}" -maxdepth 1 -type f -name "simmaci_db_*" -mtime +"${RETENTION_DAYS}" -delete

if [ "${UPLOAD_SUCCESS}" = "true" ] && [ -n "${TMP_ENV_FILE}" ] && [ -f "${TMP_ENV_FILE}" ]; then
    docker run --rm \
        --user 0:0 \
        --entrypoint /bin/sh \
        --network "${RESOLVED_NETWORK}" \
        --env-file "${TMP_ENV_FILE}" \
        "${MC_IMAGE}" \
        -c "set -e; MC_BIN=\$(command -v mc || echo /usr/bin/mc); \"\$MC_BIN\" alias set simmaci \"\$MINIO_ENDPOINT\" \"\$MINIO_USER\" \"\$MINIO_PASS\" >/dev/null; \"\$MC_BIN\" rm --older-than \"${RETENTION_DAYS}d\" --recursive --force \"simmaci/\$S3_BUCKET/\$S3_PREFIX/\" >/dev/null 2>&1 || true"
fi

# ── 8. Summary ────────────────────────────────────────────────────────────────
CURRENT_STEP="completed"
TOTAL_DURATION=$(( $(date +%s) - START_EPOCH ))
echo "[6/6] Backup completed successfully."
echo "----------------------------------------------------------------"
echo "STATUS           : PASS"
echo "Final Archive    : $(basename "${FINAL_FILEPATH}") (${FINAL_SIZE_BYTES} bytes)"
echo "Encrypted        : ${ENCRYPTED_FLAG}"
echo "Plaintext SHA256 : ${PLAINTEXT_SHA256}"
echo "Final SHA256     : ${FINAL_SHA256}"
echo "Manifest         : $(basename "${MANIFEST_FILEPATH}")"
echo "MinIO Uploaded   : ${UPLOAD_SUCCESS}"
echo "External Offsite : ${EXTERNAL_OFFSITE_OK}"
echo "Duration         : ${TOTAL_DURATION}s"
echo "================================================================"
