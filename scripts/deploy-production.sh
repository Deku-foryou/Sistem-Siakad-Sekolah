#!/usr/bin/env bash
#
# Deploy SIAKAD dari artifact CI ke release directory baru.
#
# Prinsip:
# - tidak menjalankan migration/seeder,
# - tidak mengubah shared storage atau .env,
# - tidak me-restart service,
# - tidak menghapus release lama,
# - rollback symlink bila aktivasi/verifikasi gagal.
#
# Pemakaian:
#   bash deploy-production.sh \
#     --artifact /tmp/siakad-<sha>.tar.gz \
#     --release-id 20261210-120000-abcdef1 \
#     --root /var/www/siakad \
#     --health-url https://siakad.axademy.web.id/

set -euo pipefail

ARTIFACT=""
RELEASE_ID=""
ROOT="${PRODUCTION_DEPLOY_PATH:-/var/www/siakad}"
HEALTH_URL="${HEALTH_URL:-https://siakad.axademy.web.id/}"
PHP_BIN="${PHP_BIN:-php}"
ALLOW_FIRST_DEPLOY=0

usage() {
    echo "Usage: $0 --artifact PATH --release-id ID [--root PATH] [--health-url URL] [--allow-first-deploy]" >&2
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --artifact) ARTIFACT="${2:-}"; shift 2 ;;
        --release-id) RELEASE_ID="${2:-}"; shift 2 ;;
        --root) ROOT="${2:-}"; shift 2 ;;
        --health-url) HEALTH_URL="${2:-}"; shift 2 ;;
        --allow-first-deploy) ALLOW_FIRST_DEPLOY=1; shift ;;
        -h|--help) usage; exit 0 ;;
        *) echo "Opsi tidak dikenal: $1" >&2; usage; exit 2 ;;
    esac
done

log() { echo "[deploy] $*"; }

fail() {
    echo "[deploy] ERROR: $*" >&2
    exit 1
}

[[ -n "$ARTIFACT" && -f "$ARTIFACT" ]] || fail "artifact tidak ditemukan."
[[ -n "$RELEASE_ID" && "$RELEASE_ID" =~ ^[0-9A-Za-z._-]+$ ]] || fail "release-id tidak valid."
[[ -n "$HEALTH_URL" ]] || fail "health-url wajib diisi."
command -v "$PHP_BIN" >/dev/null 2>&1 || fail "PHP binary tidak ditemukan: $PHP_BIN"
[[ -d "$ROOT" ]] || fail "root deployment tidak ditemukan: $ROOT"
[[ -d "$ROOT/releases" ]] || fail "direktori releases tidak ditemukan."
[[ -d "$ROOT/shared" ]] || fail "direktori shared tidak ditemukan."
[[ -e "$ROOT/shared/.env" ]] || fail "shared .env tidak ditemukan (tidak dibaca)."
[[ -d "$ROOT/shared/storage" ]] || fail "shared storage tidak ditemukan."
[[ -d "$ROOT/shared/storage/app/public" ]] || fail "shared storage/app/public tidak ditemukan."

RELEASE_DIR="$ROOT/releases/$RELEASE_ID"
[[ ! -e "$RELEASE_DIR" && ! -L "$RELEASE_DIR" ]] || fail "release sudah ada: $RELEASE_DIR"

gzip -t "$ARTIFACT" || fail "artifact bukan gzip yang valid."

log "memvalidasi isi artifact"
ARTIFACT_LISTING="$(mktemp)"
if ! tar -tzf "$ARTIFACT" >"$ARTIFACT_LISTING"; then
    rm -f "$ARTIFACT_LISTING"
    fail "artifact tidak dapat dibaca."
fi
if grep -Eq '(^/|(^|/)\.\.(/|$))' "$ARTIFACT_LISTING"; then
    rm -f "$ARTIFACT_LISTING"
    fail "artifact mengandung path absolut atau traversal."
fi
if grep -Eq '(^|/)\.env($|/)|(^|/)storage(/|$)' "$ARTIFACT_LISTING"; then
    rm -f "$ARTIFACT_LISTING"
    fail "artifact mengandung .env atau storage."
fi
rm -f "$ARTIFACT_LISTING"

log "membuat release $RELEASE_ID"
mkdir "$RELEASE_DIR"
tar -xzf "$ARTIFACT" -C "$RELEASE_DIR" --no-same-owner

[[ -f "$RELEASE_DIR/artisan" ]] || fail "artifact tidak memiliki artisan."
[[ -f "$RELEASE_DIR/vendor/autoload.php" ]] || fail "artifact tidak memiliki vendor/autoload.php."
[[ -f "$RELEASE_DIR/public/index.php" ]] || fail "artifact tidak memiliki public/index.php."

if [[ -e "$RELEASE_DIR/.env" || -L "$RELEASE_DIR/.env" ]]; then
    fail "release tidak boleh membawa .env."
fi
if [[ -e "$RELEASE_DIR/storage" || -L "$RELEASE_DIR/storage" ]]; then
    fail "release tidak boleh membawa storage."
fi
if [[ -e "$RELEASE_DIR/public/storage" || -L "$RELEASE_DIR/public/storage" ]]; then
    fail "public/storage tidak boleh ada di artifact; tangani secara manual."
fi

ln -s "$ROOT/shared/.env" "$RELEASE_DIR/.env"
ln -s "$ROOT/shared/storage" "$RELEASE_DIR/storage"
ln -s "../storage/app/public" "$RELEASE_DIR/public/storage"

PREVIOUS_RELEASE=""
if [[ -L "$ROOT/current" ]]; then
    PREVIOUS_RELEASE="$(readlink -f "$ROOT/current" || true)"
fi

if [[ -z "$PREVIOUS_RELEASE" && "$ALLOW_FIRST_DEPLOY" -ne 1 ]]; then
    fail "current symlink tidak ada; gunakan --allow-first-deploy hanya untuk deployment pertama."
fi
if [[ -n "$PREVIOUS_RELEASE" && ! -d "$PREVIOUS_RELEASE" ]]; then
    fail "release sebelumnya tidak ditemukan: $PREVIOUS_RELEASE"
fi

log "memeriksa status migration (read-only)"
cd "$RELEASE_DIR"
STATUS_FILE="$(mktemp)"
if ! "$PHP_BIN" artisan migrate:status --no-interaction >"$STATUS_FILE" 2>&1; then
    tail -n 20 "$STATUS_FILE" >&2 || true
    rm -f "$STATUS_FILE"
    fail "migrate:status gagal; deployment dihentikan."
fi
if grep -q "Pending" "$STATUS_FILE"; then
    grep "Pending" "$STATUS_FILE" | head -n 20 >&2 || true
    rm -f "$STATUS_FILE"
    fail "ada migration pending; jalankan prosedur migration manual terlebih dahulu."
fi
rm -f "$STATUS_FILE"

log "menyiapkan cache Laravel"
"$PHP_BIN" artisan config:clear
"$PHP_BIN" artisan view:clear
"$PHP_BIN" artisan config:cache
"$PHP_BIN" artisan view:cache

APP_ENV_VALUE="$("$PHP_BIN" artisan config:show app.env 2>/dev/null | tr -d '[:space:]' || true)"
if [[ "$APP_ENV_VALUE" != *production* ]]; then
    fail "APP_ENV bukan production; deployment dihentikan."
fi

switch_release() {
    local target="$1"
    local tmp="$ROOT/.current.new.$$"

    [[ ! -e "$tmp" && ! -L "$tmp" ]] || return 1
    ln -s "$target" "$tmp" || return 1
    mv -Tf "$tmp" "$ROOT/current"
}

rollback_release() {
    if [[ -z "$PREVIOUS_RELEASE" ]]; then
        return 1
    fi

    log "ROLLBACK ke $PREVIOUS_RELEASE"
    switch_release "$PREVIOUS_RELEASE"
}

http_code() {
    local url="$1"

    if command -v curl >/dev/null 2>&1; then
        curl -sS -o /dev/null -w '%{http_code}' --max-time 15 "$url" || true
    elif command -v wget >/dev/null 2>&1; then
        wget -q -O /dev/null --server-response "$url" 2>&1 | awk '/HTTP\//{code=$2} END{print code+0}' || true
    else
        echo "000"
    fi
}

verify_health() {
    local i code
    for i in 1 2 3 4 5; do
        code="$(http_code "$HEALTH_URL")"
        if [[ "$code" == "200" ]]; then
            return 0
        fi
        log "health check $i: HTTP $code"
        sleep 3
    done

    return 1
}

AKTIF=0
TERVERIFIKASI=0

on_exit() {
    local status=$?
    trap - EXIT INT TERM

    if [[ "$AKTIF" -eq 1 && "$TERVERIFIKASI" -eq 0 ]]; then
        echo "[deploy] kegagalan setelah aktivasi; mencoba rollback" >&2
        set +e
        rollback_release
        local rollback_status=$?
        set -e

        if [[ "$rollback_status" -ne 0 ]]; then
            echo "[deploy] ROLLBACK GAGAL; intervensi manual diperlukan" >&2
        fi
    fi

    exit "$status"
}

trap on_exit EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

log "mengaktifkan release"
switch_release "$RELEASE_DIR" || fail "gagal mengubah symlink current."
AKTIF=1

verify_health || fail "health check gagal; rollback dijalankan."
TERVERIFIKASI=1

log "SUKSES: release $RELEASE_ID aktif dan health check HTTP 200."
log "Release sebelumnya: ${PREVIOUS_RELEASE:-<tidak ada>}"
