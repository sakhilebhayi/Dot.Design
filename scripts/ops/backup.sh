#!/usr/bin/env bash
# Dot.Design backup: the database (SQLite, as in production, MariaDB or PostgreSQL) and the private design assets, with retention.
#
#   scripts/ops/backup.sh [--db-only] [--dir DIR] [--keep N]
#
# Writes to $BACKUP_DIR (default ~/dot-design-backups, mode 700):
#   db-<UTC>.sqlite        SQLite (production): a consistent copy by VACUUM INTO (safe while the site writes, WAL
#                          included), checked with PRAGMA integrity_check. Restore: php artisan down; cp it over the
#                          DB_DATABASE file; rm -f <file>-wal <file>-shm; php artisan up
#   db-<UTC>.sql.gz        MariaDB: scripts/deploy/mariadb-copy.php, read back to the end with every table in it. Restore: php
#                          artisan down; gunzip -c <copy> | mariadb <an empty database>; php artisan up
#   db-<UTC>.dump          PostgreSQL: pg_dump custom format (restore with pg_restore), checked with pg_restore --list
#   assets-<UTC>.tar.gz    storage/app/private/design-assets: every uploaded picture AND every project thumbnail
#                          (both live on the private design_assets disk), checked with tar -t
#   *.sha256               a checksum beside each file
# and keeps the newest N (default 14, or $BACKUP_KEEP) of each kind. Reads the DB_* values from <app>/.env; no secret is
# printed. Exit 0 only when every file written was verified; any failure prints the cause on stderr and exits non-zero
# (a cron mail, or the last line of storage/logs/backup.log, is the alarm).
#
# What it does NOT cover: .env (keep a copy of APP_KEY somewhere else: losing it signs everyone out and breaks anything
# encrypted), the application code (git), and the built assets (rebuilt by the deploy). It also does not leave the
# hosting account: set BACKUP_OFFSITE to an rsync destination (user@host:path) to copy the folder out after each run.
#
# Cron (install it by hand, see docs/R45_OPERATIONS.md; the deploy workflow does NOT manage this line, and its marker
# must not contain "# dot-design", which the deploy's crontab step owns):
#   17 2 * * * cd <app folder> && exec scripts/ops/backup.sh >> storage/logs/backup.log 2>&1 # design-backup
set -euo pipefail

APP="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
DEST="${BACKUP_DIR:-$HOME/dot-design-backups}"
KEEP="${BACKUP_KEEP:-14}"
DB_ONLY=0
while [ $# -gt 0 ]; do
  case "$1" in
    --db-only) DB_ONLY=1 ;;
    --dir) DEST="$2"; shift ;;
    --keep) KEEP="$2"; shift ;;
    -h|--help) sed -n '2,25p' "${BASH_SOURCE[0]}"; exit 0 ;;
    *) echo "unknown argument: $1" >&2; exit 2 ;;
  esac
  shift
done
case "$KEEP" in ''|*[!0-9]*|0) echo "--keep must be a positive number" >&2; exit 2 ;; esac

fail() { echo "backup FAILED: $*" >&2; exit 1; }
sha() { if command -v sha256sum >/dev/null 2>&1; then sha256sum "$1"; else shasum -a 256 "$1"; fi; }
size() { du -h "$1" | cut -f1; }

[ -f "$APP/.env" ] || fail "$APP/.env not found"
envval() { { grep -E "^$1=" "$APP/.env" || true; } | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//"; }

DBC="$(envval DB_CONNECTION)"
case "$DBC" in
  sqlite) command -v php >/dev/null 2>&1 || fail "php is not on the PATH (needed to copy the SQLite database)" ;;
  pgsql)
    command -v pg_dump >/dev/null 2>&1 || fail "pg_dump is not installed for this account"
    command -v pg_restore >/dev/null 2>&1 || fail "pg_restore is not installed for this account (needed to verify the dump)" ;;
  mysql|mariadb)
    command -v php >/dev/null 2>&1 || fail "php is not on the PATH (needed to copy the MariaDB database)"
    command -v mariadb-dump >/dev/null 2>&1 || fail "mariadb-dump is not installed for this account" ;;
  *) fail "DB_CONNECTION is '$DBC'; this script backs up sqlite, mysql, mariadb or pgsql" ;;
esac

umask 077
mkdir -p "$DEST"
chmod 700 "$DEST"

# One run at a time (mkdir is atomic and works on every host).
LOCK="$DEST/.lock"
if ! mkdir "$LOCK" 2>/dev/null; then
  if [ -n "$(find "$LOCK" -maxdepth 0 -mmin +180 2>/dev/null)" ]; then rmdir "$LOCK" 2>/dev/null && mkdir "$LOCK"; else fail "another backup is running ($LOCK); remove it if that is wrong"; fi
fi
PARTIALS=()
cleanup() { for f in "${PARTIALS[@]:-}"; do [ -n "$f" ] && rm -f "$f"; done; rmdir "$LOCK" 2>/dev/null || true; }
trap cleanup EXIT

FREE_KB="$(df -Pk "$DEST" | awk 'NR==2 {print $4}')"
[ "${FREE_KB:-0}" -gt 512000 ] || fail "less than 500 MB free where $DEST lives"

STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
SUMMARY=""

# ---- database
if [ "$DBC" = "sqlite" ]; then
  SRC="$(envval DB_DATABASE)"
  [ -n "$SRC" ] || SRC="database/database.sqlite"
  case "$SRC" in /*) ;; *) SRC="$APP/$SRC" ;; esac
  DB_FILE="$DEST/db-$STAMP.sqlite"
  PARTIALS+=("$DB_FILE.partial")
  DB_SRC="$SRC" DB_OUT="$DB_FILE.partial" php -r '
    $src = getenv("DB_SRC"); $out = getenv("DB_OUT");
    if (! is_file($src)) { fwrite(STDERR, "no database file at the DB_DATABASE path\n"); exit(1); }
    $db = new PDO("sqlite:".$src, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 30]);
    $db->exec("PRAGMA busy_timeout = 30000");
    $db->exec("VACUUM INTO ".$db->quote($out));
    $check = (string) (new PDO("sqlite:".$out))->query("PRAGMA integrity_check")->fetchColumn();
    if ($check !== "ok") { fwrite(STDERR, "integrity_check: ".$check."\n"); exit(1); }
  ' || fail "the SQLite copy failed or did not pass integrity_check"
  [ -s "$DB_FILE.partial" ] || fail "the SQLite copy is empty"
  mv "$DB_FILE.partial" "$DB_FILE"
  ( cd "$DEST" && sha "db-$STAMP.sqlite" > "db-$STAMP.sqlite.sha256" )
elif [ "$DBC" != "pgsql" ]; then
  DB_FILE="$DEST/db-$STAMP.sql.gz"
  PARTIALS+=("$DB_FILE.partial")
  # The settings come from the .env file alone, as everything above does, never from what this shell happens to hold.
  env -u DB_CONNECTION -u DB_DATABASE -u DB_USERNAME -u DB_PASSWORD -u DB_HOST -u DB_PORT -u DB_SOCKET DEPLOY_PATH="$APP" OUT="$DB_FILE.partial" php "$APP/scripts/deploy/mariadb-copy.php" > /dev/null || fail "the MariaDB copy failed"
  mv "$DB_FILE.partial" "$DB_FILE"
  ( cd "$DEST" && sha "db-$STAMP.sql.gz" > "db-$STAMP.sql.gz.sha256" )
else
  DB_FILE="$DEST/db-$STAMP.dump"
  PARTIALS+=("$DB_FILE.partial")
  PGPASSWORD="$(envval DB_PASSWORD)" pg_dump --format=custom --no-owner --file="$DB_FILE.partial" \
    --host="$(envval DB_HOST)" --port="$(envval DB_PORT)" --username="$(envval DB_USERNAME)" "$(envval DB_DATABASE)" \
    || fail "pg_dump failed"
  pg_restore --list "$DB_FILE.partial" > /dev/null || fail "the dump was written but pg_restore cannot read it"
  [ -s "$DB_FILE.partial" ] || fail "the dump is empty"
  mv "$DB_FILE.partial" "$DB_FILE"
  ( cd "$DEST" && sha "db-$STAMP.dump" > "db-$STAMP.dump.sha256" )
fi
SUMMARY="$(basename "$DB_FILE") ($(size "$DB_FILE"))"

# ---- private design assets (uploads + thumbnails)
if [ "$DB_ONLY" -eq 0 ]; then
  ASSET_ROOT="$APP/storage/app/private"
  if [ -d "$ASSET_ROOT/design-assets" ]; then
    A_FILE="$DEST/assets-$STAMP.tar.gz"
    PARTIALS+=("$A_FILE.partial")
    # tar exits 1 when a file changed while it was being read (an upload during the run): the archive is still good, and
    # the verification below is what decides.
    rc=0
    tar czf "$A_FILE.partial" -C "$ASSET_ROOT" design-assets || rc=$?
    [ "$rc" -le 1 ] || fail "tar failed with status $rc"
    tar tzf "$A_FILE.partial" > /dev/null || fail "the assets archive was written but cannot be read back"
    mv "$A_FILE.partial" "$A_FILE"
    ( cd "$DEST" && sha "assets-$STAMP.tar.gz" > "assets-$STAMP.tar.gz.sha256" )
    SUMMARY="$SUMMARY, $(basename "$A_FILE") ($(size "$A_FILE"), $(tar tzf "$A_FILE" | grep -vc '/$' || true) files)"
  else
    SUMMARY="$SUMMARY, no storage/app/private/design-assets yet (nothing uploaded)"
  fi
fi

# ---- retention: the newest $KEEP of each kind
prune() {
  local pattern="$1" n=0 f
  while IFS= read -r f; do
    n=$((n + 1))
    if [ "$n" -gt "$KEEP" ]; then rm -f "$f" "$f.sha256"; fi
  done < <(ls -1t "$DEST"/$pattern 2>/dev/null || true)
}
prune 'db-*.dump'
prune 'db-*.sqlite'
prune 'db-*.sql.gz'
prune 'assets-*.tar.gz'

# ---- optional off-account copy (nothing is deleted over there)
if [ -n "${BACKUP_OFFSITE:-}" ]; then
  command -v rsync >/dev/null 2>&1 || fail "BACKUP_OFFSITE is set but rsync is not installed"
  rsync -a "$DEST"/ "$BACKUP_OFFSITE" || fail "the off-account copy to $BACKUP_OFFSITE failed (local backups are fine)"
  SUMMARY="$SUMMARY; copied to the off-account destination"
fi

echo "$(date -u +%Y-%m-%dT%H:%M:%SZ) backup ok: $SUMMARY; keeping the newest $KEEP of each in $DEST"
