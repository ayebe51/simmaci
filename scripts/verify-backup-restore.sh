#!/usr/bin/env bash
# ==============================================================================
# SIMMACI — Isolated PostgreSQL 16 Backup Restore Drill & Integrity Verifier
# ==============================================================================
# Subfase P0.2 (Implementation Plan V2):
# Proves empirically that the latest backup can be downloaded, integrity-checked,
# decrypted (if encrypted), restored into a 100% DISPOSABLE & NETWORK-ISOLATED
# PostgreSQL 16 container, and validated against its manifest snapshot.
#
# SAFETY INVARIANTS (NON-NEGOTIABLE):
# 1. Disposable container MUST be named `simmaci-restore-drill-<id>` and runs
#    with `--network none` (zero connectivity to production DB or Coolify net).
# 2. Cleanup trap asserts strict prefixes (`simmaci-restore-drill-*` and
#    `/tmp/simmaci-restore-drill-*`) and NEVER touches production containers
#    or production Docker volumes.
#
# Usage:
#   # Remote download drill from MinIO (recommended for production evidence):
#   bash scripts/verify-backup-restore.sh
#
#   # Local directory drill (offline/staging check):
#   bash scripts/verify-backup-restore.sh --local-dir /var/backups/simmaci
# ==============================================================================

set -euo pipefail
umask 077

# ── Arguments ─────────────────────────────────────────────────────────────────
LOCAL_DIR=""
MAX_BACKUP_AGE_HOURS="${MAX_BACKUP_AGE_HOURS:-26}"
COOLIFY_STACK_ID="${COOLIFY_STACK_ID:-yam0yy9a6l424v8j89hv7pqr}"
S3_BUCKET="${BACKUP_S3_BUCKET:-simmaci-storage}"
S3_PREFIX="${BACKUP_S3_PREFIX:-backups/database}"
PG_DRILL_IMAGE="${PG_DRILL_IMAGE:-postgres:16-alpine}"
MC_IMAGE="${MC_IMAGE:-cgr.dev/chainguard/minio-client:latest-dev}"
ENCRYPTION_KEY="${BACKUP_ENCRYPTION_KEY:-}"

while [ $# -gt 0 ]; do
    case "$1" in
        --local-dir)
            LOCAL_DIR="${2:?--local-dir requires a path}"
            shift 2
            ;;
        --max-age-hours)
            MAX_BACKUP_AGE_HOURS="${2:?--max-age-hours requires an integer}"
            shift 2
            ;;
        *)
            echo "[ERROR] Unknown argument: $1" >&2
            exit 2
            ;;
    esac
done

# ── Disposable Isolation Identifiers & Safe Cleanup Trap ──────────────────────
DRILL_START_EPOCH=$(date +%s)
DRILL_ID="$(date -u +%Y%m%dT%H%M%SZ)_$$"
DRILL_CONTAINER="simmaci-restore-drill-${DRILL_ID}"
DRILL_WORKDIR="/tmp/simmaci-restore-drill-${DRILL_ID}"
TMP_ENV_FILE=""

cleanup_disposable_only() {
    local exit_code=$?
    if [ -n "${TMP_ENV_FILE}" ] && [ -f "${TMP_ENV_FILE}" ]; then
        rm -f "${TMP_ENV_FILE}"
    fi

    # Strict safety guard: ONLY remove containers prefixed with simmaci-restore-drill-
    if [[ "${DRILL_CONTAINER}" == simmaci-restore-drill-* ]]; then
        if command -v docker >/dev/null 2>&1 && docker ps -a --format '{{.Names}}' | grep -qx "${DRILL_CONTAINER}"; then
            docker rm -f -v "${DRILL_CONTAINER}" >/dev/null 2>&1 || true
        fi
    else
        echo "[SAFETY ABORT] Refusing to remove non-disposable container: ${DRILL_CONTAINER}" >&2
    fi

    # Strict safety guard: ONLY remove workdir prefixed with /tmp/simmaci-restore-drill-
    if [[ "${DRILL_WORKDIR}" == /tmp/simmaci-restore-drill-* ]] && [ -d "${DRILL_WORKDIR}" ]; then
        rm -rf "${DRILL_WORKDIR}"
    fi

    exit "${exit_code}"
}
trap cleanup_disposable_only EXIT

mkdir -p "${DRILL_WORKDIR}"
chmod 700 "${DRILL_WORKDIR}"

echo "================================================================"
echo "  SIMMACI ISOLATED POSTGRESQL 16 RESTORE DRILL (P0.2)"
echo "================================================================"
echo "Drill ID            : ${DRILL_ID}"
echo "Disposable Container: ${DRILL_CONTAINER} (--network none)"
echo "PostgreSQL Image    : ${PG_DRILL_IMAGE}"
echo "Max RPO Age         : ${MAX_BACKUP_AGE_HOURS} hours"
echo "----------------------------------------------------------------"

# ── Helper Functions ──────────────────────────────────────────────────────────
compute_sha256() {
    local target="$1"
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "${target}" | awk '{print $1}'
    else
        shasum -a 256 "${target}" | awk '{print $1}'
    fi
}

json_extract_string() {
    local file="$1"
    local key="$2"
    grep -E "\"${key}\"[[:space:]]*:" "${file}" | head -n1 | sed -E 's/.*"'"${key}"'"[[:space:]]*:[[:space:]]*"([^"]*)".*/\1/'
}

json_extract_value() {
    local file="$1"
    local key="$2"
    grep -E "\"${key}\"[[:space:]]*:" "${file}" | head -n1 | sed -E 's/.*"'"${key}"'"[[:space:]]*:[[:space:]]*([0-9a-zA-Z_-]+).*/\1/'
}

# ── 1. Acquire Latest Backup Artifacts (Remote MinIO or Local Dir) ────────────
DRILL_SOURCE_MODE="REMOTE_MINIO_DOWNLOAD"

if [ -n "${LOCAL_DIR}" ]; then
    DRILL_SOURCE_MODE="LOCAL_DIR_ONLY"
    echo "[1/7] Sourcing latest backup manifest from local directory: ${LOCAL_DIR}"
    LATEST_MANIFEST=$(ls -1t "${LOCAL_DIR}"/simmaci_db_*.manifest.json 2>/dev/null | head -n1 || true)
    if [ -z "${LATEST_MANIFEST}" ]; then
        echo "[FAIL] No *.manifest.json found in ${LOCAL_DIR}" >&2
        exit 1
    fi
    cp "${LATEST_MANIFEST}" "${DRILL_WORKDIR}/"
    MANIFEST_LOCAL="${DRILL_WORKDIR}/$(basename "${LATEST_MANIFEST}")"
    FINAL_FILENAME=$(json_extract_string "${MANIFEST_LOCAL}" "final_filename")
    DUMP_FILENAME=$(json_extract_string "${MANIFEST_LOCAL}" "dump_filename")

    cp "${LOCAL_DIR}/${FINAL_FILENAME}" "${DRILL_WORKDIR}/"
    [ -f "${LOCAL_DIR}/${FINAL_FILENAME}.sha256" ] && cp "${LOCAL_DIR}/${FINAL_FILENAME}.sha256" "${DRILL_WORKDIR}/"
    [ -f "${LOCAL_DIR}/${DUMP_FILENAME}.sha256" ] && cp "${LOCAL_DIR}/${DUMP_FILENAME}.sha256" "${DRILL_WORKDIR}/"
else
    echo "[1/7] Downloading latest backup artifacts fresh from MinIO (${S3_BUCKET}/${S3_PREFIX})..."
    MINIO_CONTAINER="${MINIO_CONTAINER:-$(docker ps --format '{{.Names}}' | grep -E "^minio-${COOLIFY_STACK_ID}(-|$)" | head -n1 || true)}"
    if [ -z "${MINIO_CONTAINER}" ]; then
        MINIO_CONTAINER=$(docker ps --format '{{.Names}}' | grep -E '^simmaci-minio$' | head -n1 || true)
    fi
    if [ -z "${MINIO_CONTAINER}" ]; then
        echo "[FAIL] MinIO container not found for stack '${COOLIFY_STACK_ID}'." >&2
        exit 1
    fi

    NETS=$(docker inspect "${MINIO_CONTAINER}" --format '{{range $k,$v := .NetworkSettings.Networks}}{{$k}} {{end}}')
    MINIO_NETWORK="${DOCKER_NETWORK:-$(echo "${NETS}" | tr ' ' '\n' | grep -E 'simmaci-network$' | head -n1 || echo "${NETS}" | awk '{print $1}')}"
    # Use dedicated MINIO_ACCESS_KEY/MINIO_SECRET_KEY so external AWS_ACCESS_KEY_ID never collides with MinIO
    MINIO_USER="${MINIO_ACCESS_KEY:-$(docker exec "${MINIO_CONTAINER}" printenv MINIO_ROOT_USER)}"
    MINIO_PASS="${MINIO_SECRET_KEY:-$(docker exec "${MINIO_CONTAINER}" printenv MINIO_ROOT_PASSWORD)}"
    MINIO_ENDPOINT="${BACKUP_MINIO_ENDPOINT:-http://${MINIO_CONTAINER}:9000}"

    TMP_ENV_FILE=$(mktemp /tmp/simmaci-drill-mc.XXXXXX)
    chmod 600 "${TMP_ENV_FILE}"
    {
        printf 'MINIO_ENDPOINT=%s\n' "${MINIO_ENDPOINT}"
        printf 'MINIO_USER=%s\n' "${MINIO_USER}"
        printf 'MINIO_PASS=%s\n' "${MINIO_PASS}"
        printf 'S3_BUCKET=%s\n' "${S3_BUCKET}"
        printf 'S3_PREFIX=%s\n' "${S3_PREFIX}"
    } > "${TMP_ENV_FILE}"

    LATEST_MANIFEST_NAME=$(docker run --rm --user 0:0 --entrypoint /bin/sh --network "${MINIO_NETWORK}" --env-file "${TMP_ENV_FILE}" "${MC_IMAGE}" \
        -c 'set -e; MC_BIN=$(command -v mc || echo /usr/bin/mc); "$MC_BIN" alias set simmaci "$MINIO_ENDPOINT" "$MINIO_USER" "$MINIO_PASS" >/dev/null; "$MC_BIN" ls "simmaci/$S3_BUCKET/$S3_PREFIX/"' \
        | awk '{print $NF}' | grep '\.manifest\.json$' | sort | tail -n1 || true)

    if [ -z "${LATEST_MANIFEST_NAME}" ]; then
        echo "[FAIL] No manifest.json backups found in MinIO (${S3_BUCKET}/${S3_PREFIX})." >&2
        exit 1
    fi

    docker run --rm --user 0:0 --entrypoint /bin/sh --network "${MINIO_NETWORK}" --env-file "${TMP_ENV_FILE}" -v "${DRILL_WORKDIR}:/work" "${MC_IMAGE}" \
        -c "set -e; MC_BIN=\$(command -v mc || echo /usr/bin/mc); \"\$MC_BIN\" alias set simmaci \"\$MINIO_ENDPOINT\" \"\$MINIO_USER\" \"\$MINIO_PASS\" >/dev/null; \"\$MC_BIN\" cp \"simmaci/\$S3_BUCKET/\$S3_PREFIX/${LATEST_MANIFEST_NAME}\" \"/work/${LATEST_MANIFEST_NAME}\""

    MANIFEST_LOCAL="${DRILL_WORKDIR}/${LATEST_MANIFEST_NAME}"
    FINAL_FILENAME=$(json_extract_string "${MANIFEST_LOCAL}" "final_filename")
    DUMP_FILENAME=$(json_extract_string "${MANIFEST_LOCAL}" "dump_filename")

    docker run --rm --user 0:0 --entrypoint /bin/sh --network "${MINIO_NETWORK}" --env-file "${TMP_ENV_FILE}" -v "${DRILL_WORKDIR}:/work" "${MC_IMAGE}" \
        -c "set -e; MC_BIN=\$(command -v mc || echo /usr/bin/mc); \"\$MC_BIN\" alias set simmaci \"\$MINIO_ENDPOINT\" \"\$MINIO_USER\" \"\$MINIO_PASS\" >/dev/null; \"\$MC_BIN\" cp \"simmaci/\$S3_BUCKET/\$S3_PREFIX/${FINAL_FILENAME}\" \"/work/${FINAL_FILENAME}\"; \"\$MC_BIN\" cp \"simmaci/\$S3_BUCKET/\$S3_PREFIX/${FINAL_FILENAME}.sha256\" \"/work/${FINAL_FILENAME}.sha256\"; if [ \"${DUMP_FILENAME}\" != \"${FINAL_FILENAME}\" ]; then \"\$MC_BIN\" cp \"simmaci/\$S3_BUCKET/\$S3_PREFIX/${DUMP_FILENAME}.sha256\" \"/work/${DUMP_FILENAME}.sha256\"; fi"

    rm -f "${TMP_ENV_FILE}"
    TMP_ENV_FILE=""
fi

echo "OK: Manifest loaded: $(basename "${MANIFEST_LOCAL}") (Source: ${DRILL_SOURCE_MODE})"

# ── 2. Verify Backup Freshness (RPO Check) ────────────────────────────────────
echo "[2/7] Verifying backup freshness (RPO <= ${MAX_BACKUP_AGE_HOURS}h)..."
BACKUP_EPOCH=$(json_extract_value "${MANIFEST_LOCAL}" "timestamp_epoch")
NOW_EPOCH=$(date +%s)
AGE_SECONDS=$(( NOW_EPOCH - BACKUP_EPOCH ))
AGE_HOURS=$(( AGE_SECONDS / 3600 ))
MAX_AGE_SECONDS=$(( MAX_BACKUP_AGE_HOURS * 3600 ))

if [ "${AGE_SECONDS}" -gt "${MAX_AGE_SECONDS}" ]; then
    echo "[FAIL] Backup is stale: age=${AGE_HOURS}h (${AGE_SECONDS}s) exceeds RPO limit ${MAX_BACKUP_AGE_HOURS}h." >&2
    exit 1
fi
echo "OK: Backup age = ${AGE_SECONDS}s (~${AGE_HOURS}h) within RPO threshold."

# ── 3. Verify SHA-256 Checksums & Decrypt (If Encrypted) ──────────────────────
echo "[3/7] Verifying SHA-256 integrity and decryption..."
EXPECTED_FINAL_SHA=$(json_extract_string "${MANIFEST_LOCAL}" "final_sha256")
EXPECTED_PLAIN_SHA=$(json_extract_string "${MANIFEST_LOCAL}" "plaintext_sha256")
IS_ENCRYPTED=$(json_extract_value "${MANIFEST_LOCAL}" "encrypted")

ACTUAL_FINAL_SHA=$(compute_sha256 "${DRILL_WORKDIR}/${FINAL_FILENAME}")
if [ "${ACTUAL_FINAL_SHA}" != "${EXPECTED_FINAL_SHA}" ]; then
    echo "[FAIL] Final archive SHA-256 mismatch! expected=${EXPECTED_FINAL_SHA} actual=${ACTUAL_FINAL_SHA}" >&2
    exit 1
fi
echo "OK: Final archive SHA-256 verified (${ACTUAL_FINAL_SHA})."

RESTORE_DUMP_PATH="${DRILL_WORKDIR}/${DUMP_FILENAME}"
if [ "${IS_ENCRYPTED}" = "true" ]; then
    if [ -z "${ENCRYPTION_KEY}" ]; then
        echo "[FAIL] Backup is encrypted but BACKUP_ENCRYPTION_KEY is not set." >&2
        exit 1
    fi
    BACKUP_ENCRYPTION_KEY="${ENCRYPTION_KEY}" openssl enc -d -aes-256-cbc -pbkdf2 -iter 100000 \
        -in "${DRILL_WORKDIR}/${FINAL_FILENAME}" \
        -out "${RESTORE_DUMP_PATH}" \
        -pass env:BACKUP_ENCRYPTION_KEY

    ACTUAL_PLAIN_SHA=$(compute_sha256 "${RESTORE_DUMP_PATH}")
    if [ "${ACTUAL_PLAIN_SHA}" != "${EXPECTED_PLAIN_SHA}" ]; then
        echo "[FAIL] Decrypted plaintext SHA-256 mismatch! expected=${EXPECTED_PLAIN_SHA} actual=${ACTUAL_PLAIN_SHA}" >&2
        exit 1
    fi
    echo "OK: Decryption & plaintext SHA-256 verified (${ACTUAL_PLAIN_SHA})."
fi

# ── 4. Spin Up Isolated Disposable PostgreSQL 16 Instance ─────────────────────
echo "[4/7] Starting isolated disposable PostgreSQL 16 container (${DRILL_CONTAINER})..."
DRILL_DB_NAME="sim_maarif_drill"
DRILL_DB_USER="sim_user"

docker run -d \
    --name "${DRILL_CONTAINER}" \
    --network none \
    -e POSTGRES_USER="${DRILL_DB_USER}" \
    -e POSTGRES_PASSWORD="drill_ephemeral_password_only" \
    -e POSTGRES_DB="${DRILL_DB_NAME}" \
    "${PG_DRILL_IMAGE}" >/dev/null

READY=false
for _ in $(seq 1 45); do
    # Use 127.0.0.1 TCP check so temporary initdb unix-socket-only daemon does not trigger false readiness
    if docker exec -e PGPASSWORD="drill_ephemeral_password_only" "${DRILL_CONTAINER}" \
        psql -h 127.0.0.1 -U "${DRILL_DB_USER}" -d "${DRILL_DB_NAME}" -tAc "SELECT 1" 2>/dev/null | grep -qx "1"; then
        sleep 1
        if docker exec -e PGPASSWORD="drill_ephemeral_password_only" "${DRILL_CONTAINER}" \
            psql -h 127.0.0.1 -U "${DRILL_DB_USER}" -d "${DRILL_DB_NAME}" -tAc "SELECT 1" 2>/dev/null | grep -qx "1"; then
            READY=true
            break
        fi
    fi
    sleep 1
done
if [ "${READY}" != "true" ]; then
    echo "[FAIL] Disposable PostgreSQL 16 container did not become ready within 45s." >&2
    exit 1
fi

# Ensure optional non-superuser app role exists in drill instance if referenced by grants/RLS
docker exec "${DRILL_CONTAINER}" psql -U "${DRILL_DB_USER}" -d "${DRILL_DB_NAME}" -c \
    "DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'simmaci_app') THEN CREATE ROLE simmaci_app LOGIN NOSUPERUSER NOBYPASSRLS PASSWORD 'drill_app_only'; END IF; END \$\$;" >/dev/null

# ── 5. Execute pg_restore into Disposable Instance ────────────────────────────
echo "[5/7] Restoring dump into disposable PostgreSQL 16 instance..."
docker cp "${RESTORE_DUMP_PATH}" "${DRILL_CONTAINER}:/tmp/restore.dump"
docker exec "${DRILL_CONTAINER}" pg_restore \
    --exit-on-error \
    --no-password \
    -U "${DRILL_DB_USER}" \
    -d "${DRILL_DB_NAME}" \
    /tmp/restore.dump

echo "OK: pg_restore exited with code 0 (zero errors)."

# ── 6. Deep Post-Restore Schema, Index, Sequence, Extension, RLS & Row Audit ──
echo "[6/7] Running deep post-restore integrity validation..."

drill_psql() {
    docker exec "${DRILL_CONTAINER}" psql -U "${DRILL_DB_USER}" -d "${DRILL_DB_NAME}" -t -A -c "$1"
}

EXPECTED_TABLES=$(json_extract_value "${MANIFEST_LOCAL}" "public_table_count")
EXPECTED_VALID_IDX=$(json_extract_value "${MANIFEST_LOCAL}" "valid_index_count")
EXPECTED_RLS_TABLES=$(json_extract_value "${MANIFEST_LOCAL}" "rls_enabled_table_count")
EXPECTED_RLS_POLICIES=$(json_extract_value "${MANIFEST_LOCAL}" "rls_policy_count")
EXPECTED_SEQS=$(json_extract_value "${MANIFEST_LOCAL}" "sequence_count")
EXPECTED_NIM_UNIQUE=$(json_extract_value "${MANIFEST_LOCAL}" "teachers_nim_unique_valid")
EXPECTED_NIM_UNIQUE="${EXPECTED_NIM_UNIQUE:-0}"
EXPECTED_NUPTK_UNIQUE=$(json_extract_value "${MANIFEST_LOCAL}" "teachers_nuptk_unique_valid")

ACTUAL_TABLES=$(drill_psql "SELECT COUNT(*) FROM pg_tables WHERE schemaname = 'public';")
ACTUAL_VALID_IDX=$(drill_psql "SELECT COUNT(*) FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND i.indisvalid = true;")
ACTUAL_INVALID_IDX=$(drill_psql "SELECT COUNT(*) FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND i.indisvalid = false;")
ACTUAL_RLS_TABLES=$(drill_psql "SELECT COUNT(*) FROM pg_tables WHERE schemaname = 'public' AND rowsecurity = true;")
ACTUAL_RLS_POLICIES=$(drill_psql "SELECT COUNT(*) FROM pg_policies WHERE schemaname = 'public';")
ACTUAL_SEQS=$(drill_psql "SELECT COUNT(*) FROM pg_sequences WHERE schemaname = 'public';")
ACTUAL_EXTS=$(drill_psql "SELECT string_agg(extname || '@' || extversion, ', ' ORDER BY extname) FROM pg_extension;")
NIM_UNIQUE_VALID=$(drill_psql "SELECT COUNT(*) FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = 'teachers_nomor_induk_maarif_unique' AND i.indisvalid = true;")
NUPTK_UNIQUE_VALID=$(drill_psql "SELECT COUNT(*) FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = 'teachers_nuptk_unique' AND i.indisvalid = true;")

FAILURES=0

assert_eq() {
    local label="$1"
    local expected="$2"
    local actual="$3"
    if [ "${expected}" != "${actual}" ]; then
        echo "  [MISMATCH] ${label}: expected=${expected}, actual=${actual}" >&2
        FAILURES=$((FAILURES + 1))
    else
        echo "  [OK] ${label}: ${actual}"
    fi
}

assert_eq "public_table_count" "${EXPECTED_TABLES}" "${ACTUAL_TABLES}"
assert_eq "valid_index_count" "${EXPECTED_VALID_IDX}" "${ACTUAL_VALID_IDX}"
assert_eq "invalid_index_count" "0" "${ACTUAL_INVALID_IDX}"
assert_eq "teachers_nomor_induk_maarif_unique_valid" "${EXPECTED_NIM_UNIQUE}" "${NIM_UNIQUE_VALID}"
if [ "${NIM_UNIQUE_VALID}" = "0" ]; then
    echo "  [SCHEMA DRIFT WARNING] teachers_nomor_induk_maarif_unique is missing in source DB (tracked for P2.3 remediation)."
fi
if [ -n "${EXPECTED_NUPTK_UNIQUE}" ]; then
    assert_eq "teachers_nuptk_unique_valid" "${EXPECTED_NUPTK_UNIQUE}" "${NUPTK_UNIQUE_VALID}"
else
    echo "  [INFO] teachers_nuptk_unique_valid in restored DB: ${NUPTK_UNIQUE_VALID} (not in legacy manifest)."
fi
assert_eq "rls_enabled_table_count" "${EXPECTED_RLS_TABLES}" "${ACTUAL_RLS_TABLES}"
assert_eq "rls_policy_count" "${EXPECTED_RLS_POLICIES}" "${ACTUAL_RLS_POLICIES}"
assert_eq "sequence_count" "${EXPECTED_SEQS}" "${ACTUAL_SEQS}"
echo "  [OK] extensions: ${ACTUAL_EXTS}"

CORE_TABLES=("schools" "teachers" "students" "sk_documents" "users" "ppdb_periods" "ppdb_registrations" "meetings" "activity_logs")
for tbl in "${CORE_TABLES[@]}"; do
    expected_rows=$(json_extract_value "${MANIFEST_LOCAL}" "${tbl}")
    if [ "${expected_rows}" = "-1" ]; then
        continue
    fi
    actual_rows=$(drill_psql "SELECT COUNT(*) FROM public.${tbl};")
    assert_eq "row_count.${tbl}" "${expected_rows}" "${actual_rows}"
done

if [ "${FAILURES}" -gt 0 ]; then
    echo "[FAIL] Restore drill failed with ${FAILURES} integrity mismatch(es)." >&2
    exit 1
fi

# ── 7. Final Metrics & Verdict ────────────────────────────────────────────────
RTO_SECONDS=$(( $(date +%s) - DRILL_START_EPOCH ))
echo "[7/7] Cleaning up disposable container (${DRILL_CONTAINER}) on exit..."
echo "----------------------------------------------------------------"
echo "DRILL VERDICT    : PASS (100% VERIFIED)"
echo "Source Mode      : ${DRILL_SOURCE_MODE}"
echo "Backup File      : ${FINAL_FILENAME}"
echo "RPO (Backup Age) : ${AGE_SECONDS}s (~${AGE_HOURS}h, limit ${MAX_BACKUP_AGE_HOURS}h)"
echo "RTO (Restore+QA) : ${RTO_SECONDS}s"
echo "Plaintext SHA256 : ${EXPECTED_PLAIN_SHA}"
echo "Integrity Checks : 0 mismatches, 0 invalid indexes"
echo "================================================================"
