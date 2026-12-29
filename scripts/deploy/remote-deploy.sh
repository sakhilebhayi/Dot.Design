#!/bin/bash
# The remote half of deploy.yml's "Deploy the code" step. The workflow streams this file over ssh (bash -s) from the
# runner's checkout of the exact commit CI tested, so it is pinned like the rest of the release. It lives in a file
# because GitHub refuses to start a workflow whose run block holds expressions and exceeds 21,000 characters.
# Inputs arrive as environment variables on the ssh command line.
set -euo pipefail
cd "$DEPLOY_PATH"
PHP=php
DOCROOT="$(dirname "$DEPLOY_PATH")"
APPDIR="$(basename "$DEPLOY_PATH")"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"

[ -f .env ] || { echo "::error::$DEPLOY_PATH has no .env. This pipeline updates a LIVE install; a first install needs its own bootstrap."; exit 1; }
[ -d public/build.incoming ] || { echo "::error::the staged frontend (public/build.incoming) is missing -- the upload step did not run."; exit 1; }

# ---- rollback copy, outside every web root; the newest three are kept
BACKUP="$HOME/dot-design-$MODE-$STAMP.tgz"
tar czf "$BACKUP" --exclude=./vendor --exclude=./node_modules --exclude=./storage/logs --exclude=./public/build --exclude=./public/build.incoming .
chmod 600 "$BACKUP"
ls -1t "$HOME"/dot-design-*.tgz | tail -n +4 | xargs -r rm -f
echo "== Rollback copy: $BACKUP ($(du -h "$BACKUP" | cut -f1))  [restore: stop writes, tar xzf it over $DEPLOY_PATH]"

# ---- database rollback copy, BEFORE maintenance mode and before any migration
# The tar above holds no PostgreSQL data. R-45 adds 17 tables, columns and two backfills, so a restore point
# for the database is taken here, from the credentials in the host .env. Failing here leaves the live site
# on the previous release (maintenance mode has not started). Custom format: restore with
#   pg_restore --clean --if-exists --no-owner -d <database> <file>      (docs/R45_OPERATIONS.md)
envval() { { grep -E "^$1=" .env || true; } | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//"; }
DBC="$(envval DB_CONNECTION)"
if [ "$DBC" = "pgsql" ]; then
  if [ "$SKIP_DB_DUMP" = "yes" ]; then
    echo "::warning::skip_db_dump=skip: NO database dump was taken by this run. Make sure you have your own."
  elif ! command -v pg_dump >/dev/null 2>&1; then
    echo "::error::pg_dump is not installed for this account, so no database restore point can be taken. Take your own dump, then run again with skip_db_dump=skip. The live site is untouched."; exit 1
  else
    DBDUMP="$HOME/dot-design-db-$MODE-$STAMP.dump"
    if ! PGPASSWORD="$(envval DB_PASSWORD)" pg_dump --format=custom --no-owner --file="$DBDUMP" \
         --host="$(envval DB_HOST)" --port="$(envval DB_PORT)" --username="$(envval DB_USERNAME)" "$(envval DB_DATABASE)"; then
      rm -f "$DBDUMP"
      echo "::error::pg_dump failed (see above), so no database restore point exists. The live site is untouched. Fix the cause, or take your own dump and run again with skip_db_dump=skip."; exit 1
    fi
    chmod 600 "$DBDUMP"
    ls -1t "$HOME"/dot-design-db-*.dump | tail -n +4 | xargs -r rm -f
    echo "== Database restore point: $DBDUMP ($(du -h "$DBDUMP" | cut -f1))  [restore: pg_restore --clean --if-exists --no-owner -d <database> <file>]"
  fi
else
  echo "== Database is '$DBC': its consistent copy is taken right after maintenance mode starts (below)."
fi

# ---- MariaDB restore point, at the same moment as the SQLite one below and with the same rule: no copy, no deploy. The script comes from
# the tested commit (it is fetched by then) and uses nothing of the release that is running.
# Restore: php artisan down; gunzip -c <copy> | mariadb <an empty database>; php artisan up
mariadb_snapshot() {
  local OUT TABLES
  OUT="$HOME/dot-design-db-$MODE-$STAMP.sql.gz"
  if ! TABLES="$(git show "$DEPLOY_SHA:scripts/deploy/mariadb-copy.php" | DEPLOY_PATH="$DEPLOY_PATH" OUT="$OUT" $PHP)"; then
    rm -f "$OUT"
    $PHP artisan up || true
    echo "::error::The MariaDB restore point could not be taken (see above). The site was brought back up on the previous release; nothing was changed."; exit 1
  fi
  ls -1t "$HOME"/dot-design-db-*.sql.gz | tail -n +6 | xargs -r rm -f
  echo "== Database restore point: $OUT ($(du -h "$OUT" | cut -f1), $TABLES tables, read back to the end)"
}

# ---- SQLite restore point (EA-2 O-02), taken AFTER `artisan down` so no write can land between the copy and
# the migrations, and BEFORE the code changes. `VACUUM INTO` writes a consistent copy even with the WAL in use
# (copying the file with tar cannot: it can be torn, and misses what is still in the -wal file); the copy is
# then opened and must pass PRAGMA integrity_check. Plain PHP, so it does not depend on the release's own
# code. A failure brings the site straight back up on the previous release and stops the deploy.
# Restore: php artisan down; cp <copy> <database file>; rm -f <database file>-wal <database file>-shm; php artisan up
sqlite_snapshot() {
  case "$DBC" in mysql|mariadb) mariadb_snapshot; return 0 ;; esac
  [ "$DBC" = "sqlite" ] || return 0
  local FILE OUT
  FILE="$(envval DB_DATABASE)"
  [ -n "$FILE" ] || FILE="database/database.sqlite"
  case "$FILE" in /*) ;; *) FILE="$DEPLOY_PATH/$FILE" ;; esac
  OUT="$HOME/dot-design-db-$MODE-$STAMP.sqlite"
  if ! DB_FILE="$FILE" DB_OUT="$OUT" $PHP -r '
      $src = getenv("DB_FILE"); $out = getenv("DB_OUT");
      if (! is_file($src)) { fwrite(STDERR, "no database file at the DB_DATABASE path\n"); exit(1); }
      $db = new PDO("sqlite:".$src, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 30]);
      $db->exec("PRAGMA busy_timeout = 30000");
      $db->exec("VACUUM INTO ".$db->quote($out));
      $copy = new PDO("sqlite:".$out, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
      $check = (string) $copy->query("PRAGMA integrity_check")->fetchColumn();
      if ($check !== "ok") { fwrite(STDERR, "integrity_check: ".$check."\n"); exit(1); }
      $tables = $copy->prepare("SELECT count(*) FROM sqlite_master WHERE type = ?");
      $tables->execute(["table"]);
      echo (int) $tables->fetchColumn();
    ' > "$HOME/.dot-design-snapshot.out"; then
    rm -f "$OUT"
    $PHP artisan up || true
    echo "::error::The SQLite restore point could not be taken (see above). The site was brought back up on the previous release; nothing was changed."; exit 1
  fi
  chmod 600 "$OUT"
  ls -1t "$HOME"/dot-design-db-*.sqlite | tail -n +6 | xargs -r rm -f
  echo "== Database restore point: $OUT ($(du -h "$OUT" | cut -f1), $(cat "$HOME/.dot-design-snapshot.out") tables, integrity ok)  [restore: php artisan down; cp it over $FILE; rm -f $FILE-wal $FILE-shm; php artisan up]"
  rm -f "$HOME/.dot-design-snapshot.out"
}

# ---- keep the application folder from being served over HTTP
# 2026-10-20: platforms whose pipeline never wrote this file served their
# app folder (~/<host>/<key>/, next to the docroot): the live SQLite
# database, storage/logs/laravel.log, composer files, vendor/autoload.php.
# Written HERE, before any `artisan down`, so that a mistake in this block
# can never leave the site in maintenance mode: it is tolerant (set +e), prints
# one line and never fails the deploy. The file is untracked, so the
# `git reset --hard` below does not remove it; an existing .htaccess is kept
# as .htaccess.before-guard. Skipped when this folder does not look like an
# app folder under a docroot (then .htaccess here would be the site's own).
DOCROOT_IS_PUBLIC=0
set +e
# Once the subdomain's document root is <app>/public (the docroot move, InfoDot docs S-2e) the app
# folder is not served at all, and a deny file in it would block the whole site: do not write one.
# The host's own answer decides; a marker file is the fallback if the lookup fails.
APP_REAL="$(cd "$DEPLOY_PATH" 2>/dev/null && pwd -P)" || APP_REAL=""
CURRENT_DOCROOT="$(uapi --output=json DomainInfo single_domain_data domain=design.infodot.co.za 2>/dev/null | sed -n 's/.*"documentroot" *: *"\([^"]*\)".*/\1/p' | head -1)"
if [ -n "$APP_REAL" ] && { [ "$CURRENT_DOCROOT" = "$APP_REAL/public" ] || [ -f "$DEPLOY_PATH/.docroot-is-public" ]; }; then
  echo "== app-folder guard: skipped (the document root is $APP_REAL/public; the app folder is not served)"
  DOCROOT_IS_PUBLIC=1
elif [ "$DOCROOT" = "$HOME" ] || [ -e index.php ] || [ ! -f artisan ] || [ ! -f public/index.php ]; then
  echo "== app-folder guard: skipped ($APPDIR is not an app folder under a docroot)"
elif [ -f .htaccess ] && grep -q 'Require all denied' .htaccess; then
  echo "== app-folder guard: already present in $APPDIR/.htaccess"
elif [ -f .htaccess ]; then
  if cp .htaccess .htaccess.before-guard && printf '\n# Dot: the application folder is never served.\nRequire all denied\n' >> .htaccess; then
    echo "== app-folder guard: appended to $APPDIR/.htaccess (original kept as .htaccess.before-guard)"
  else
    echo "::warning::app-folder guard: could not append to $APPDIR/.htaccess; the deploy goes on"
  fi
else
  if printf '# Dot: the application folder is never served.\nRequire all denied\n' > .htaccess; then
    echo "== app-folder guard: written $APPDIR/.htaccess (new file)"
  else
    echo "::warning::app-folder guard: could not write $APPDIR/.htaccess; the deploy goes on"
  fi
fi
set -e

# A failure leaves the site exactly as it is -- DOWN if maintenance
# mode had started -- and says which, with the way back.
trap 'if [ -f storage/framework/down ]; then echo "::error::The deploy failed AFTER maintenance mode started. The site was left DOWN on purpose. Rollback copy: $BACKUP. Inspect with server-logs.yml and run again, or restore the copy and run: php artisan up"; else echo "::error::The deploy failed BEFORE maintenance mode started; the site is still serving the previous release. Rollback copy: $BACKUP."; fi' ERR

# Git hooks on the host never run during a release. The Forms host's old
# checkout carried a Git LFS post-checkout hook but no git-lfs, so its
# first adopt died on `git checkout` AFTER maintenance mode started.
export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=core.hooksPath GIT_CONFIG_VALUE_0=/dev/null

# ---- code
if [ ! -d .git ]; then
  if [ "$MODE" != "adopt" ]; then
    echo "::error::$DEPLOY_PATH is not a git checkout yet. Run drift.yml, read it, then run this workflow once with confirm=adopt."; exit 1
  fi
  $PHP artisan down --retry=30 || true
  sqlite_snapshot
  git init -q
  git remote add origin "$REPO_URL"
  git fetch -q origin main
  [ "$(git rev-parse origin/main)" = "$DEPLOY_SHA" ] || { $PHP artisan up || true; echo "::error::main moved since this run started (now $(git rev-parse --short origin/main), tested ${DEPLOY_SHA:0:7}). Site brought back up; run again."; exit 1; }
  git reset -q "$DEPLOY_SHA"
  echo "== Tracked files that differ on the host (replaced by main; copies are in the rollback tar):"
  git status --short | grep -v '^??' || echo "   (none)"
  git checkout -q -- .
  git checkout -q -B main "$DEPLOY_SHA"
else
  echo "== Current release: $(git rev-parse --short HEAD)"
  if [ "$MODE" = "adopt" ]; then
    # The folder is already a checkout, but of the host's own history
    # (commits that were never pushed). Keep that history on a branch
    # before main replaces the files, so nothing is lost even if the
    # rollback copy is later deleted.
    KEEP="host-before-adopt-$STAMP"
    git branch -f "$KEEP" HEAD
    echo "== Host history kept on local branch $KEEP (also inside the rollback copy)."
    echo "== Remote before: $(git remote get-url origin 2>/dev/null | sed 's#//[^@/]*@#//#' || echo none)"
    if git remote get-url origin >/dev/null 2>&1; then git remote set-url origin "$REPO_URL"; else git remote add origin "$REPO_URL"; fi
    echo "== Tracked files that differ or are deleted on the host (replaced by main; copies are in the rollback tar):"
    git status --short | grep -v '^??' | head -40 || echo "   (none)"
  fi
  git fetch -q origin main
  # EA-2 O-01: ship exactly the commit the CI gate tested and the runner built. If main moved while the gate
  # ran, stop here, before maintenance mode: the site keeps serving the current release.
  if [ "$(git rev-parse origin/main)" != "$DEPLOY_SHA" ]; then
    echo "::error::main moved since this run started (now $(git rev-parse --short origin/main), tested ${DEPLOY_SHA:0:7}). Nothing was changed; run the workflow again."; exit 1
  fi
  $PHP artisan down --retry=30 || true
  sqlite_snapshot
  git reset --hard "$DEPLOY_SHA"
  git checkout -q -B main "$DEPLOY_SHA"
fi
[ "$(git rev-parse HEAD)" = "$DEPLOY_SHA" ] || { echo "::error::the host is at $(git rev-parse --short HEAD), not the tested ${DEPLOY_SHA:0:7}."; exit 1; }
echo "== Code: $(git rev-parse --short HEAD)"

# ---- files on the host that main does not have
# Untracked files survive a takeover on purpose (.env, uploads, local
# state), so say what they are instead of only counting them.
UNTRACKED="$(git ls-files --others --exclude-standard | grep -vE '^(storage/|bootstrap/cache/|public/build|database/[^/]*[.]sqlite)' || true)"
if [ -n "$UNTRACKED" ]; then
  echo "== Files on the host that main does not have (kept; first 40):"
  printf '%s\n' "$UNTRACKED" | head -40 | sed 's/^/   /'
fi
# A host-only MIGRATION is the exception: `migrate` would run it next to
# main's own files. On the real Dot.Projects host a leftover
# 2026_06_27_000001_create_projects_table sorts before main's
# create_projects migration, which is not guarded by hasTable, so a
# normal deploy would fail AFTER maintenance mode started (reproduced on a
# fake host). Move such files aside, never delete them; they are also
# in the rollback copy.
ORPHANS="$(git ls-files --others --exclude-standard -- database/migrations || true)"
if [ -n "$ORPHANS" ]; then
  QUARANTINE="$HOME/dot-design-quarantine-$STAMP"
  mkdir -p "$QUARANTINE"
  printf '%s\n' "$ORPHANS" | while IFS= read -r f; do mv "$f" "$QUARANTINE/"; done
  echo "== Moved host-only migration file(s) aside (not in main; they would run beside main's own):"
  printf '%s\n' "$ORPHANS" | sed 's/^/   /'
  echo "   now in $QUARANTINE"
fi

composer install --no-interaction --optimize-autoloader --no-dev

# ---- production invariants
# APP_DEBUG=true makes any error, even a harmless 405, answer every
# visitor with a ~840 KB debug page (ecosystem audit D9). Forced off
# BEFORE the config cache is built so a hand-edited .env cannot put
# it back.
if grep -q '^APP_DEBUG=' .env; then
  sed -i 's/^APP_DEBUG=.*/APP_DEBUG=false/' .env
else
  printf '\nAPP_DEBUG=false\n' >> .env
fi
echo "== APP_DEBUG forced to false: $(grep '^APP_DEBUG=' .env | tail -1)"
# APP_ENV=local on a live site mislabels errors and lets any package that
# branches on the environment behave as in development. Dot.Design's own code
# never branches on it (checked on main and on every open PR tip: no
# environment() or isLocal() anywhere in app/, config/, routes/,
# resources/), so forcing it is safe here, as APP_DEBUG is above.
if grep -q '^APP_ENV=' .env; then
  sed -i 's/^APP_ENV=.*/APP_ENV=production/' .env
else
  printf '\nAPP_ENV=production\n' >> .env
fi
echo "== APP_ENV forced to production: $(grep '^APP_ENV=' .env | tail -1)"
if grep -qE '^APP_URL=http://' .env; then echo "::warning::APP_URL is http://, not https://; set it to the https address."; fi
# ---- frontend: swap the staged build in, keep the docroot copy in step
# public/build is gitignored, so git never refreshes it. The docroot
# may serve its own build/ (a symlink, or on this host sometimes a
# separate copy: Dot.Doc 404'd assets for days that way), and the
# browser reads THAT one while @vite reads this app's manifest.
rm -rf public/build.old
[ -d public/build ] && mv public/build public/build.old
mv public/build.incoming public/build
rm -rf public/build.old
LINK="$DOCROOT/build"
if [ -L "$LINK" ]; then
  echo "== docroot build/ is a symlink; nothing to copy"
elif [ -d "$LINK" ]; then
  rsync -a --delete public/build/ "$LINK/"
  echo "== docroot build/ is a real directory; mirrored from public/build"
else
  ln -s "$APPDIR/public/build" "$LINK"
  echo "== docroot build/ did not exist; linked to $APPDIR/public/build"
fi

# ---- the other static folders: public/fonts (55 editor fonts + the interface fonts), images, js, icons
# Same trap as build/: the docroot may hold COPIES of public/ files that git never refreshes (InfoDot R-17,
# the Dopemine pilot). Every top-level entry of public/ except the build folders, index.php, .htaccess, hot
# and storage is kept in step, so a new static folder is picked up without editing this workflow:
#   a folder  - missing in the docroot: linked to <app>/public/<name>; a symlink: left alone; a real folder:
#               rsync -a (adds and overwrites the files the app ships, DELETES nothing);
#   a file    - missing in the docroot: linked; present and equal or a symlink: left alone; present and
#               different: NOT overwritten (the docroot's copy may be hand-managed), a warning names it.
# Nothing under storage/ is ever synced: uploaded designs live on the private disk
# (storage/app/private/design-assets) and must never be reachable from the docroot.
if [ "$DOCROOT_IS_PUBLIC" = "1" ]; then
  echo "== static folders: the document root is $APPDIR/public itself; nothing to sync"
else
  for ENTRY in $(cd public && ls -A); do
    case "$ENTRY" in
      build|build.incoming|build.old|index.php|.htaccess|hot|storage|.gitignore|.DS_Store) continue ;;
    esac
    SRC="public/$ENTRY"; DST="$DOCROOT/$ENTRY"
    if [ -d "$SRC" ] && [ ! -L "$SRC" ]; then
      if [ -L "$DST" ]; then echo "== static $ENTRY/: docroot entry is a symlink; nothing to copy"
      elif [ -d "$DST" ]; then
        rsync -a "$SRC/" "$DST/"
        echo "== static $ENTRY/: docroot is a real directory; mirrored from public/$ENTRY (nothing deleted)"
      elif [ -e "$DST" ]; then echo "::warning::static $ENTRY: $DST exists and is not a directory; left alone"
      else
        ln -s "$APPDIR/public/$ENTRY" "$DST"
        echo "== static $ENTRY/: did not exist in the docroot; linked to $APPDIR/public/$ENTRY"
      fi
    else
      if [ -L "$DST" ]; then :
      elif [ ! -e "$DST" ]; then
        ln -s "$APPDIR/public/$ENTRY" "$DST"
        echo "== static file $ENTRY: linked into the docroot"
      elif ! cmp -s "$SRC" "$DST"; then echo "::warning::static file $ENTRY differs from $DST in the docroot and was NOT overwritten; compare them by hand"
      fi
    fi
  done
fi

# ---- private storage the app writes to (never under the docroot)
mkdir -p storage/app/private/design-assets storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache

# ---- database
echo "== Pending migrations:"
$PHP artisan migrate:status --pending 2>&1 | tail -25 || true
if [ "$MIGRATE" = "yes" ]; then
  $PHP artisan migrate --force
  # ---- reference data: the curated templates (idempotent upsert by slug). --check validates every
  # definition and writes nothing; a refused template stops the deploy BEFORE anything is written.
  if ! $PHP artisan design:seed-templates --check; then
    echo "::error::design:seed-templates --check refused one or more templates (listed above). The site stays in maintenance mode. Fix the definition files and run again."; exit 1
  fi
  # The real seed exits non-zero only for a slug that someone saved as their own template; those are skipped
  # (never overwritten) and reported. That is a data note, not a broken release, so it warns and goes on.
  if ! $PHP artisan design:seed-templates; then
    echo "::warning::design:seed-templates skipped one or more templates whose slug belongs to a saved template (see above). Rename the slug in the definition file."
  fi
else
  echo "== Migrations NOT run (takeover). Read the list above; the next confirm=deploy runs them, or re-run with migrate=migrate."
fi

# Targeted clears, NOT optimize:clear: that also empties the cache
# store, which here is the database. If the host database lacks the
# cache table the deploy would crash with the site in maintenance
# mode (found by running this script against a fake host), and a
# release has no business flushing sessions' companions anyway.
$PHP artisan config:clear
$PHP artisan route:clear
$PHP artisan view:clear
$PHP artisan event:clear
$PHP artisan config:cache
$PHP artisan route:cache
$PHP artisan view:cache
$PHP artisan event:cache
$PHP artisan schedule:list

# ---- the environment, the data and the build, judged by the app itself. FAIL lines stop the release with
# the site still in maintenance mode; WARN, INFO and OFF lines (optional integrations that are switched
# off) never do. Skipped on a takeover that did not migrate: the schema is knowingly behind then.
if [ "$MIGRATE" = "yes" ]; then
  if ! $PHP artisan design:preflight; then
    echo "::error::design:preflight reported FAIL lines (above). The site stays in maintenance mode on purpose. Fix the cause (usually .env or a PHP extension in cPanel) and run the workflow again; it brings the site back up itself. Rollback copy: $BACKUP."; exit 1
  fi
else
  echo "== design:preflight skipped: this takeover did not run migrations."
fi

$PHP artisan up
trap - ERR
echo "== Deployed: $(git rev-parse --short HEAD)"
