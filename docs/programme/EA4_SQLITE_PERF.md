# EA-4 M-01: measured on SQLite, the production engine

Measured 2026-11-30 on a laptop (Apple silicon, PHP 8.5, SQLite 3 in WAL mode), on the R-45 perf data set
(`PerfSeeder`: 50 users, 10 workspaces, 2,000 designs, 20,000 pages, 5,000 assets, 20,000 activity rows, 200 versions
on 5 designs), with the EA-2 settings (busy timeout 5 s, WAL, synchronous NORMAL, IMMEDIATE transactions).
Every earlier figure in `docs/R45_PERF.md` was taken on PostgreSQL. The host is slower than this laptop and
shared, so read these as relative numbers and a floor, not as production latency.

## 1. One request at a time (`tests/Perf/ServerProfileTest.php`)

How to repeat: point `DB_DATABASE` at a throwaway SQLite file, `php artisan migrate`, `php artisan design:seed-templates`,
`php artisan db:seed --class=PerfSeeder`, then run the test with `PERF_PROFILE=1` and a copy of `phpunit.xml` whose
`DB_DATABASE` names that file. The table is `storage/perf/server-profile.md`.

| endpoint | status | queries | db ms | wall ms | KB | most repeated query (x) |
|---|---|---|---|---|---|---|
| GET /dashboard | 200 | 26 | 2.1 | 32.5 | 47.8 | 4x select "teams"."user_id" as "owner_id", "team_user"."id" as "member_row", "team_user"."role" as "role" from "t @ DesignAccess.php:34 < DesignAccess.php:98 < HomeSummary.php:119 |
| GET /design/projects (designs list) | 200 | 8 | 0.8 | 25.2 | 116.4 |  |
| GET /design/new (start) | 200 | 9 | 0.4 | 10 | 101.3 |  |
| GET /design/templates (page) | 200 | 19 | 0.4 | 7.8 | 40.8 | 12x select "brief" from "design_projects" where "id" = ? limit N @ ProjectMeta.php:80 < ProjectMeta.php:20 < StartScreen.php:89 |
| GET /design/templates json 24 + first_page | 200 | 3 | 0.4 | 8.5 | 143.9 |  |
| GET /design/templates json q=sale | 200 | 2 | 0.4 | 2.6 | 39.6 |  |
| GET /design/templates/facets | 200 | 2 | 0.1 | 0.9 | 2.9 |  |
| GET /design/templates/{id} | 200 | 1 | 0 | 0.9 | 6 |  |
| GET /design/formats | 200 | 0 | 0 | 0.8 | 51.5 |  |
| GET /design/brand (page) | 200 | 5 | 0.2 | 6.2 | 34.3 |  |
| GET /design/brand/kits | 200 | 1 | 0.1 | 1.2 | 0.7 |  |
| GET /design/assets (page) | 200 | 6 | 1 | 9.4 | 32.6 |  |
| GET /design/assets/library | 200 | 16 | 13.7 | 58.2 | 14.9 | 6x select "id", "design_project_id", "page_number", "elements", "background" from "design_canvases" where exists  @ AssetUsageIndex.php:32 < AssetUsageIndex.php:51 < AssetStudioController.php:366 |
| GET /design/assets/library?q=photo&sort=name | 200 | 16 | 14.8 | 58.9 | 14.9 | 6x select "id", "design_project_id", "page_number", "elements", "background" from "design_canvases" where exists  @ AssetUsageIndex.php:32 < AssetUsageIndex.php:51 < AssetStudioController.php:366 |
| GET /design/assets/meta | 200 | 6 | 1.7 | 5.2 | 0.3 |  |
| GET /design/assets/folders | 200 | 1 | 0.4 | 1.4 | 0.1 |  |
| GET /design/assets/{id}/usage | 200 | 17 | 31.8 | 126.4 | 0.2 | 6x select "id", "design_project_id", "page_number", "elements", "background" from "design_canvases" where exists  @ AssetUsageIndex.php:32 < AssetUsageIndex.php:46 < AssetStudioController.php:81 |
| GET /design/activity | 200 | 5 | 1 | 4 | 10.3 |  |
| GET /design/activity/log (page) | 200 | 11 | 0.9 | 11.2 | 55 |  |
| GET /design/review (inbox page) | 200 | 6 | 0.2 | 6.5 | 26.6 |  |
| GET /design/reviews | 200 | 1 | 0 | 0.7 | 0 |  |
| GET /design/settings | 200 | 3 | 0.2 | 2 | 0.2 |  |
| GET /design/studio-settings (page) | 200 | 4 | 0.1 | 4.7 | 29.9 |  |
| GET /design/studio/elements | 200 | 0 | 0 | 2.2 | 0 |  |
| GET /design/projects/{id} (editor boot, 21 pages) | 200 | 31 | 1.4 | 24.5 | 289.2 | 4x select "teams"."user_id" as "owner_id", "team_user"."id" as "member_row", "team_user"."role" as "role" from "t @ DesignAccess.php:34 < DesignAccess.php:118 < DesignAccess.php:166 |
| GET .../document | 200 | 13 | 0.7 | 9.4 | 179.2 |  |
| GET .../comments | 200 | 9 | 0.1 | 1.8 | 0 |  |
| GET .../shares | 200 | 5 | 0.1 | 1.6 | 0 |  |
| GET .../reviews | 200 | 5 | 0.1 | 1.2 | 0 |  |
| GET .../activity | 200 | 6 | 0.1 | 1.8 | 2.7 |  |
| GET .../grants | 200 | 5 | 0.1 | 1.4 | 0 |  |
| GET .../people | 200 | 25 | 0.3 | 2.7 | 1 | 7x select "teams"."user_id" as "owner_id", "team_user"."id" as "member_row", "team_user"."role" as "role" from "t @ DesignAccess.php:34 < DesignAccess.php:118 < DesignAccess.php:166 |
| GET /design/brand/notices | 200 | 1 | 0.1 | 1.2 | 0 |  |
| GET .../versions (200 versions) | 200 | 7 | 1.7 | 3.7 | 4.1 |  |
| GET .../versions/{id} | 200 | 7 | 0.1 | 2.1 | 60.4 |  |
| GET .../versions/{id}/diff | 200 | 7 | 0.1 | 2.3 | 0.6 |  |
| PUT page save: 300 elements (36 KB) | 200 | 17 | 0.4 | 12.9 | 0.1 |  |
| PUT page save again (CAS ok, 2nd): 300 elements | 200 | 13 | 0.2 | 7.4 | 0.1 |  |

Compared with PostgreSQL (R45_PERF section 3): the designs list 25 ms (30 on PostgreSQL), editor boot 24.5 ms (22),
a 300-element save 12.9 ms (16). The asset library (58 ms) and one asset's usage (126 ms) remain the slowest reads:
the known linear scan over visible pages (finding P-03), unchanged.

## 2. Many people at once (`scripts/perf/concurrent-saves.mjs`)

Twelve signed-in people each save their own design six times while six of them also load the designs list ten times,
all at the same moment, through a PHP server with 8 workers. Each run starts from the same state (sessions, cache and
the last two hours of versions cleared). Two runs of each setting:

| setting | saves | failed saves | save p50 | save p95 | slowest save | list p95 |
|---|---:|---:|---:|---:|---:|---:|
| R-45 (DEFERRED, rollback journal, synchronous FULL, PDO's 60 s timeout) | 72 | **43** | 44 ms | 222 ms | 264 ms | 172 ms |
| R-45, second run | 72 | **56** | 62 ms | 172 ms | 216 ms | 199 ms |
| EA-2 (IMMEDIATE, WAL, synchronous NORMAL, 5 s timeout) | 72 | **0** | 35 ms | 106 ms | 150 ms | 111 ms |
| EA-2, second run | 72 | **0** | 36 ms | 102 ms | 136 ms | 84 ms |

Under the R-45 setting most concurrent saves answered 500 with `SQLSTATE[HY000]: General error: 5 database is locked`
on `update "design_canvases"` (the page write after the revision check), and in one run a sign-in failed the same way.
Under the EA-2 setting every save and every read succeeded, and the slowest save was 150 ms.

How to repeat: a multi-worker server in `public/`
(`PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:8491 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php`;
`php artisan serve` handled one request at a time on this machine), the seeded file in `.env`, then
`PERF_PASSWORD=<the PerfSeeder password> USERS='[{"email":"perf1@example.test","project":1088,"page":13256,"rev":3}, ...]' node scripts/perf/concurrent-saves.mjs`
(one entry per person: one of their designs, its first page and that page's revision).

## 3. What this does not show

- The real host: CPU, disk and the other Dot apps on the same account change every absolute number.
- More than about a dozen simultaneous writers. SQLite has one writer at a time; IMMEDIATE turns contention into
  waiting (bounded by the 5 s timeout) instead of failure. A sustained write rate beyond what one writer can serve
  needs PostgreSQL, which the suite already runs on.
