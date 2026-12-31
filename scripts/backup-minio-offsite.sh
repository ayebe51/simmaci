#!/usr/bin/env bash
# ==============================================================================
# SIMMACI — MinIO Object Storage Offsite Replication (Wave 5B)
# ==============================================================================
# Replicates uploaded SK documents, teacher attachments, meeting photos, and
# PPDB files from internal MinIO (`simmaci-storage`) to an external S3/R2/B2
# bucket using `mc mirror` via an ephemeral container (no secrets in CLI args).
#
# Usage:
#   OFFSITE_S3_BUCKET=... OFFSITE_S3_ACCESS_KEY_ID=... OFFSITE_S3_SECRET_ACCESS_KEY=... \
#     bash scripts/backup-minio-offsite.sh
# ==============================================================================

set -euo pipefail
umask 077

CURRENT_STEP="initialization"
TMP_ENV_FILE=""

cleanup_temp_files() {
    if [ -n "${TMP_ENV_FILE}" ] && [ -f "${TMP_ENV_FILE}" ]; then
        rm -f "${TMP_ENV_FILE}"
    fi
}

on_error() {
    local exit_code=$?
    echo "[ERROR] SIMMACI MinIO offsite sync failed at step '${CURRENT_STEP}' (exit code ${exit_code}) at $(date -u '+%Y-%m-%dT%H:%M:%SZ')" >&2
    if [ -n "${BACKUP_ALERT_WEBHOOK_URL:-}" ] && command -v curl >/dev/null 2>&1; then
        local host_label
        host_label=$(hostname 2>/dev/null || echo "unknown-host")
        local payload
        payload=$(printf '{"service":"simmaci-minio-offsite","status":"FAILED","host":"%s","step":"%s","exit_code":%d,"timestamp_utc":"%s"}' \
            "${host_label}" "${CURRENT_STEP}" "${exit_code}" "$(date -u '+%Y-%m-%dT%H:%M:%SZ')")
        curl -fsS -m 10 -X POST -H "Content-Type: application/json" -d "${payload}" "${BACKUP_ALERT_WEBHOOK_URL}" >/dev/null 2>&1 || true
    fi
    cleanup_temp_files
    exit "${exit_code}"
}

trap on_error ERR
trap cleanup_temp_files EXIT

COOLIFY_STACK_ID="${COOLIFY_STACK_ID:-yam0yy9a6l424v8j89hv7pqr}"
S3_BUCKET="${BACKUP_S3_BUCKET:-simmaci-storage}"
MC_IMAGE="${MC_IMAGE:-cgr.dev/chainguard/minio-client:latest-dev}"

OFFSITE_S3_BUCKET="${OFFSITE_S3_BUCKET:?OFFSITE_S3_BUCKET is required for MinIO offsite sync}"
OFFSITE_MINIO_PREFIX="${OFFSITE_MINIO_PREFIX:-simmaci/storage}"
OFFSITE_S3_REGION="${OFFSITE_S3_REGION:-us-east-1}"
OFFSITE_S3_ENDPOINT_URL="${OFFSITE_S3_ENDPOINT_URL:-https://s3.${OFFSITE_S3_REGION}.amazonaws.com}"
OFFSITE_S3_ACCESS_KEY_ID="${OFFSITE_S3_ACCESS_KEY_ID:?OFFSITE_S3_ACCESS_KEY_ID is required}"
OFFSITE_S3_SECRET_ACCESS_KEY="${OFFSITE_S3_SECRET_ACCESS_KEY:?OFFSITE_S3_SECRET_ACCESS_KEY is required}"

CURRENT_STEP="container-discovery"
MINIO_CONTAINER="${MINIO_CONTAINER:-$(docker ps --format '{{.Names}}' | grep -E "^minio-${COOLIFY_STACK_ID}(-|$)" | head -n1 || true)}"
if [ -z "${MINIO_CONTAINER}" ]; then
    MINIO_CONTAINER=$(docker ps --format '{{.Names}}' | grep -E '^simmaci-minio$' | head -n1 || true)
fi
if [ -z "${MINIO_CONTAINER}" ]; then
    echo "[ERROR] MinIO container not found for stack '${COOLIFY_STACK_ID}'." >&2
    exit 1
fi

NETS=$(docker inspect "${MINIO_CONTAINER}" --format '{{range $k,$v := .NetworkSettings.Networks}}{{$k}} {{end}}')
MINIO_NETWORK="${DOCKER_NETWORK:-$(echo "${NETS}" | tr ' ' '\n' | grep -E 'simmaci-network$' | head -n1 || echo "${NETS}" | awk '{print $1}')}"
MINIO_USER="${MINIO_ACCESS_KEY:-$(docker exec "${MINIO_CONTAINER}" printenv MINIO_ROOT_USER)}"
MINIO_PASS="${MINIO_SECRET_KEY:-$(docker exec "${MINIO_CONTAINER}" printenv MINIO_ROOT_PASSWORD)}"
MINIO_ENDPOINT="${BACKUP_MINIO_ENDPOINT:-http://${MINIO_CONTAINER}:9000}"

TMP_ENV_FILE=$(mktemp /tmp/simmaci-minio-offsite.XXXXXX)
chmod 600 "${TMP_ENV_FILE}"
{
    printf 'MINIO_ENDPOINT=%s\n' "${MINIO_ENDPOINT}"
    printf 'MINIO_USER=%s\n' "${MINIO_USER}"
    printf 'MINIO_PASS=%s\n' "${MINIO_PASS}"
    printf 'S3_BUCKET=%s\n' "${S3_BUCKET}"
    printf 'OFFSITE_ENDPOINT=%s\n' "${OFFSITE_S3_ENDPOINT_URL}"
    printf 'OFFSITE_ACCESS_KEY=%s\n' "${OFFSITE_S3_ACCESS_KEY_ID}"
    printf 'OFFSITE_SECRET_KEY=%s\n' "${OFFSITE_S3_SECRET_ACCESS_KEY}"
    printf 'OFFSITE_S3_BUCKET=%s\n' "${OFFSITE_S3_BUCKET}"
    printf 'OFFSITE_MINIO_PREFIX=%s\n' "${OFFSITE_MINIO_PREFIX}"
} > "${TMP_ENV_FILE}"

CURRENT_STEP="mc-mirror"
echo "================================================================"
echo "  SIMMACI MINIO OBJECT STORAGE OFFSITE SYNC (Wave 5B)"
echo "================================================================"
echo "Source      : ${MINIO_CONTAINER} (${S3_BUCKET})"
echo "Destination : ${OFFSITE_S3_BUCKET}/${OFFSITE_MINIO_PREFIX}"
echo "----------------------------------------------------------------"

docker run --rm \
    --user 0:0 \
    --entrypoint /bin/sh \
    --network "${MINIO_NETWORK}" \
    --env-file "${TMP_ENV_FILE}" \
    "${MC_IMAGE}" \
    -c 'set -e; MC_BIN=$(command -v mc || echo /usr/bin/mc); "$MC_BIN" alias set local "$MINIO_ENDPOINT" "$MINIO_USER" "$MINIO_PASS" >/dev/null; "$MC_BIN" alias set offsite "$OFFSITE_ENDPOINT" "$OFFSITE_ACCESS_KEY" "$OFFSITE_SECRET_KEY" --api S3v4 >/dev/null; "$MC_BIN" mb --ignore-existing "offsite/$OFFSITE_S3_BUCKET" >/dev/null 2>&1 || true; "$MC_BIN" mirror --overwrite --exclude "backups/database/*" "local/$S3_BUCKET" "offsite/$OFFSITE_S3_BUCKET/$OFFSITE_MINIO_PREFIX"'

echo "STATUS : PASS (MinIO object storage synced)"
