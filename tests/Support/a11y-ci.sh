#!/usr/bin/env bash
# EA-5 A-01: the accessibility checks that used to be manual, in CI. Boots a throwaway copy (SQLite, sign-in off, no
# InfoDot), seeds the R-45 a11y fixture (a rich design, a deck, a brand kit, a picture, a comment, a version, a share
# link), then runs axe-core (WCAG 2.0-2.2 A/AA) over every page state and fails on any serious or critical violation,
# and checks every token colour pair in both themes. Needs: vendor/, node_modules/, public/build, Chrome.
#   tests/Support/a11y-ci.sh   (CI only: it overwrites .env) pages at 1440/768/390 + editor at 1440, light and dark
set -euo pipefail
cd "$(dirname "$0")/../.."
WORK="$(mktemp -d)"
PORT=8490
BASE="http://127.0.0.1:$PORT"
die() { echo "a11y: $*" >&2; exit 1; }
trap 'kill "${SERVER:-0}" 2>/dev/null || true; rm -rf "$WORK"' EXIT

[ -f public/build/manifest.json ] || die "public/build/manifest.json is missing: run npm run build first."
[ -d node_modules/axe-core ] || die "node_modules/axe-core is missing: run npm ci."

cp .env.example .env
php artisan key:generate -q
: > "$WORK/a11y.sqlite"
export APP_ENV=local APP_DEBUG=false APP_URL="$BASE" DB_CONNECTION=sqlite DB_DATABASE="$WORK/a11y.sqlite"
export SESSION_DRIVER=file CACHE_STORE=file QUEUE_CONNECTION=sync MAIL_MAILER=array DOTSSO_ENABLED=false
export DESIGN_ENTITLEMENT_CHECK=false DESIGN_AI_ENABLED=false ANTHROPIC_API_KEY='' LOG_CHANNEL=single LOG_LEVEL=warning
php artisan migrate --force -q
php artisan design:seed-templates > /dev/null

# The scripts sign in as the dev account with the password lib.mjs already uses (a throwaway, local-only account).
PW="$(grep -o "password = '[^']*'" scripts/dev/a11y/lib.mjs | head -1 | cut -d"'" -f2)"
[ -n "$PW" ] || die "could not read the dev password from lib.mjs"
A11Y_PW="$PW" php artisan tinker --execute '(new App\Actions\Fortify\CreateNewUser)->create(["name" => "Dev Tester", "email" => "dev@example.test", "password" => getenv("A11Y_PW"), "password_confirmation" => getenv("A11Y_PW"), "terms" => true]);' > /dev/null

php artisan serve --port="$PORT" > "$WORK/serve.log" 2>&1 &
SERVER=$!
for _ in $(seq 1 60); do curl -fs -o /dev/null "$BASE/up" && break; sleep 1; done
curl -fs -o /dev/null "$BASE/up" || { cat "$WORK/serve.log"; die "the app did not start"; }

node scripts/dev/a11y/seed.mjs > /dev/null
echo "== contrast (token pairs, both themes)"
node scripts/dev/a11y/contrast.mjs
echo "== axe: every page state outside the editor, 1440/768/390, light and dark"
node scripts/dev/a11y/sweep.mjs --ci --only '^(?!editor)' --json "$WORK/pages.json" | tail -n 3
echo "== axe: every editor state at 1440, light and dark"
node scripts/dev/a11y/sweep.mjs --ci --only '^editor' --vp 1440 --json "$WORK/editor.json" | tail -n 3
