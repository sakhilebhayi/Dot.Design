# Enterprise readiness audit: Phase 1 baseline and remediation plan (Dot.Design)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26).
- Run on Dot.Design on 2026-11-30.
- Structure copied from InfoDot R-72 (`InfoDot/docs/programme/R72_ENTERPRISE_AUDIT.md`) and from the Dot.Files EA run. Every finding here was measured afresh.

**What was audited:** `main` at `c9459cb`. `gh repo view` confirms `main` is the default branch. That commit is also what production runs: deploy run 46030723454 on 2026-11-27 logged `Code: c9459cb`.
- Live site: `https://design.infodot.co.za`.
- Deploys are manual only (`deploy.yml`, `workflow_dispatch` with `confirm=deploy`), so merging does not deploy.

**Method:**
- Three read-only code audits in parallel:
  - security, tenancy and privacy;
  - functional correctness, performance, code quality and CI;
  - email, notifications, cron and operations.
- The tooling: the full PHPUnit suite, the JS suite, the frontend build, PHPStan, Pint, `composer audit`, `composer validate` and `npm audit`.
- Live checks from an ordinary client: headers, cookies, status codes, the SSO sign-in path, exposure probes and mail DNS. Plus the preflight output of the last production deploy.
- A rendered pass on a local copy (SQLite, signed in as a throwaway test account):
  - the repository's own axe-core sweep (`scripts/dev/a11y/sweep.mjs`, WCAG 2.2 A/AA) over every non-editor page state at 1440, 768 and 390 px, light and dark: 198 states;
  - screenshots of the main pages at 1440 and 390 px in both themes.
- Every High finding was re-checked against the code or the deploy log.

Nothing in production was changed and no real data was touched. The repository is public, so exploit detail for the security findings is kept out of it, in the owner's private audit folder (`~/Dot/design-audit-private/`).

## 1. Measured baseline

| Measure | Value | Source |
| --- | --- | --- |
| Size | 300 PHP files in `app/`. No studio Livewire components: Livewire is used only by Jetstream. The editor is vanilla ES modules (`resources/js/studio`). 151 PHP test files | file counts |
| PHP tests | **1,965 tests: 1,958 pass, 7 skipped** (Jetstream features that are switched off), 100,310 assertions, 23.6 s on SQLite. CI also runs them on PostgreSQL | `php artisan test` |
| JS tests and build | **784/784 pass** in 1.4 s. `npm run build` succeeds; the manifest check passes; the editor bundle is 122.0 KB gzip against a 130 KB budget | `npm run test:js`, `npm run build` |
| Static analysis | **Does not run.** `phpstan.neon.dist` excludes `app/Console/Kernel.php`, which no longer exists, so PHPStan exits before analysing anything. With that line removed: **178 level-5 errors**. Not run in CI | `phpstan analyse` |
| Style | `pint --test` **fails on 19 files**. `docs/R45_REPORT.md` says Pint passes; that is no longer true. Not run in CI | `pint --test` |
| Dependencies | `composer audit`: **15 advisories in 7 packages**: symfony http-foundation ×5, routing ×3, http-kernel ×2, mailer ×2, mime (medium, header injection), yaml (dev only), laravel/framework (low). `composer validate`: the lock file is out of date with `composer.json`. `npm audit`: 0 in production dependencies, 2 moderate in dev dependencies | audits |
| Live headers | CSP **enforced** and nonce-based, with `frame-ancestors 'none'`, `form-action 'self'` and a report URI. HSTS 180 days without `includeSubDomains`. `X-Frame-Options: DENY`, nosniff, COOP, Permissions-Policy. No `X-Powered-By` | `curl -I` |
| Live cookies | `dotdesign-session`: secure, httponly, `samesite=lax`, 2 hours. XSRF-TOKEN: secure, lax | `curl -I` |
| Live sign-in | `/login`, `/forgot-password` and `/reset-password/x` all 302 to `/sso/login`. `/register` 302 to `/sso/login?screen=register`. `/sso/login` 302 to InfoDot's authorize URL with state | `curl` |
| Live exposure | `.env`, `.git/config` and `storage/logs/laravel.log` return 403 (host page, nothing leaked). `vendor/*`, `phpinfo.php` and `composer.json` return 404. A bogus route gets a branded 404 with no trace. `/api/user` returns 401. **`/contact` (linked from the privacy policy) returns 404. `/.well-known/security.txt` returns 404** | `curl` |
| Production state (deploy preflight, 2026-11-27) | **Mail driver is `log`: nobody receives mail.** Database is **SQLite**. No design-system token sets are seeded. The Dot.Analytics snapshot is only partly configured. Preflight: 34 pass, 4 warnings | deploy run 46030723454 |
| Mail DNS (infodot.co.za) | SPF `~all` (softfail). DMARC `p=none` with no reporting address. DKIM `default._domainkey` is present | `dig` |
| Accessibility (axe) | **189 of 198 page states clean.** Dark mode only: cookies, terms and privacy have serious contrast failures at every width (54 nodes on privacy; the page title measures 1.07:1). The editor's 186 states were not re-swept (see A-02) | `sweep.mjs` |
| Response times | Measured once, locally, on PostgreSQL (`docs/R45_PERF.md`): saving 300 elements took 16 ms, the designs list 30 ms. **Never measured on SQLite, which is what production runs** | docs |

## 2. Initial scorecard (brief's weights)

| Area | Weight | Initial | Basis |
| --- | ---: | ---: | --- |
| Security and data protection | 20% | **7.5** | **No Critical or High.** Tenant isolation is thorough:<br>• a workspace global scope;<br>• a child-of-parent check on every nested route;<br>• asset ownership enforced on every document write path.<br>Share tokens are stored hashed with a uniform 404. Uploads are re-encoded. The SSO client is strict (RS256, nonce, PKCE, `jti` replay guard), the webhook is HMAC with replay protection, and the nonce CSP is enforced. 16 dedicated security test files.<br>Points lost on:<br>• the unverified local email change, which undermines email-keyed revocation and SSO linking (S-01);<br>• 15 framework advisories (S-02);<br>• no self-service deletion for SSO accounts (D-01);<br>• a privacy policy that lags well behind the product, including the undisclosed AI transfer abroad and a dead `/contact` link (D-02);<br>• retention jobs paused (D-03). |
| Functional correctness and regression stability | 15% | **7.0** | 1,958 PHP and 784 JS tests are green on SQLite and PostgreSQL. The editor's save path has revision conflicts, idempotent page adds and transactional restores.<br>Points lost on:<br>• dead v1 endpoints still live (F-02);<br>• a non-transactional v1 project create (F-01);<br>• token sets never seeded on production (F-07);<br>• invitations that 500 on mail failure (E-04);<br>• small race windows (F-05, F-06). |
| UX/UI quality and usability | 15% | **7.0** (partially verified) | "The Light Table" design is coherent at 1440 and 390 px in both themes, with no horizontal overflow on any page checked.<br>Points lost on:<br>• legal pages unreadable in dark mode (U-01, seen in screenshots);<br>• a profile page offering password, 2FA and email changes to people who only sign in through InfoDot (U-02);<br>• untitled legal pages (U-03);<br>• the "Start at a size" grid on Home, whose tiles sit on uneven baselines (U-04).<br>Checked against an unseeded template library locally; the live library has 64 templates. |
| Accessibility | 10% | **7.0** (partially verified) | R-45 left a strong base: the 384-state axe sweep was clean, plus keyboard, focus-obscured, motion and label scripts.<br>Points lost on:<br>• a regression since then (U-01: 9 states with serious contrast failures);<br>• no accessibility check in CI, so the regression went unnoticed (A-01);<br>• the editor not re-swept since R-51/R-54 (A-02);<br>• no manual screen-reader pass yet. |
| Email and notification reliability | 10% | **3.5** | The notification design is good: queued, after-commit, idempotent, membership-checked.<br>But delivery is essentially zero:<br>• production mail is `log`, so invitations, password resets and SSO claim codes reach nobody (E-01);<br>• every product notification (comments, mentions, reviews) is switched off (E-02);<br>• sharing notifies nobody (E-05);<br>• there is no notification centre (E-08);<br>• DMARC is `p=none` (E-07). |
| Performance and scalability | 10% | **5.5** | Good indexes on the hot lookups, bundle budgets and pinned query counts.<br>But:<br>• production is an untuned SQLite file (no busy timeout, no WAL, deferred transactions) that also holds sessions, cache and the queue (P-01);<br>• every number was measured on PostgreSQL;<br>• public share pages render every page's SVG on every view (P-02);<br>• version storage is unbounded (P-04). |
| Code quality and architecture | 10% | **6.0** | Clean service layer, one document schema shared by PHP and JS, a large test suite.<br>Points lost on:<br>• the broken static-analysis gate hiding 178 errors (Q-01);<br>• Pint failing on 19 files (Q-02);<br>• a stale lock file;<br>• 13 files over 500 lines;<br>• dead v1 code and root files;<br>• docs that contradict each other on which database production uses. |
| Infrastructure and operational reliability | 10% | **5.0** | Deploy engineering is strong: forced production settings, a broad smoke check, a safe crontab write with read-back, a database-aware `/up`, fleet uptime probes.<br>Points lost on:<br>• no regular, consistent backup of the live SQLite database, with the repo's backup tooling and runbooks written for PostgreSQL (O-02);<br>• deploy not pinned to the commit CI tested (O-01);<br>• no dependency scanning or Dependabot (O-04);<br>• no disclosure policy (O-05);<br>• contradictory logging guidance (O-03). |
| **Weighted total** | 100% | **6.3 / 10** | |

**Gate:** no Critical finding is open, so the score stands. The brief still requires every High to be resolved before the target can be claimed.

**Accepted owner decisions** (recorded, not scored as defects):
- **Cron:** every platform runs only essential jobs (email and notification) until the ecosystem is built.
  - Here `config/dot_cron.php` has an empty `essential` list, and that is **correct**.
  - None of the four scheduled jobs sends mail or notifications: the token-drift scan, the metrics snapshot and the two prune jobs.
  - Mail is sent inside requests or by the queued Notify listener. The queue worker has its own crontab line, outside `schedule:run`, so the order does not stop it.
  - The side effect is D-03: retention pruning is paused too.
- **Backups:** nightly backups are paused. InfoDot's `backups.yml` (mode=run, then mode=verify) is the pre-deploy backup for every EA deploy.
- **Branch protection** is the owner's call.

## 3. Findings register

Severity follows the brief. "Owner" marks an item that needs the owner's access, credentials, DNS or a decision.

### Security and data protection
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| S-01 | Medium | A signed-in user can change their local email address with no verification, although identity comes from InfoDot. Membership revocation and SSO account linking both look people up by email | `UpdateUserProfileInformation.php:20-37`; `User.php` (no `MustVerifyEmail`); `ApplyMembershipChange.php:45-49`; `DesignProvisioner.php:24-26`; private file |
| S-02 | Medium | 15 published advisories in 7 locked PHP packages, including a symfony/mime header injection; the lock file is stale | `composer audit`, `composer validate` |
| S-03 | Low | The InfoDot launch-POST origin check falls back to any subdomain, or to `Sec-Fetch-Site`, when the redeem URL is unset | `EcosystemAuthController.php:55-79`; private file (**Owner**: confirm `INFODOT_REDEEM_URL` on the host) |
| S-04 | Low | Password features (change password, confirm password, 2FA, delete with password) stay live for SSO-only accounts that never had a password | `config/fortify.php:149-153`; `profile/show.blade.php:12-36`; `ProvisionUserFromInfoDot.php:85` |
| S-05 | Low | HSTS without `includeSubDomains`; `/up` loads fonts.bunny.net, which the app's own CSP blocks, adding noise to the CSP report log | live headers |
| S-06 | Low | Local Jetstream invitations can add members who are not in the InfoDot company, and the InfoDot sync never removes them | `config/jetstream.php:64`; `ApplyMembershipChange.php:52-75` |
| S-07 | Low | No `security.txt` (other fleet hosts serve one) and no root `SECURITY.md` disclosure policy | live 404 |
| D-01 | Medium | SSO users cannot delete their own account: the dialog asks for a password they never had, and no operator erasure command exists | `delete-user-form.blade.php:28-36`; `DeleteUser.php:26` |
| D-02 | Medium | The privacy policy (last updated 6 Aug 2026) does not name the AI provider or the transfer abroad (POPIA s72). It does not cover share links, guest commenters, the Files/Notify/Analytics integrations or the data export. It gives retention as "a reasonable period" though the code sets fixed periods. It links to a `/contact` page that is 404 | `resources/markdown/policy.md:13-14,28,40,70`; `PruneExpiredData.php:25-31` |
| D-03 | Medium | Retention pruning (`design:prune-expired`, `design:prune-ai-proposals`) is paused by the cron order, so the periods promised in `R45_PRIVACY.md` §3 are not enforced. Neither the policy nor the privacy record says so | `routes/console.php:17-26`; `EssentialCron.php:23-35` (**Owner**: decide) |
| D-04 | Low | `R45_PRIVACY.md` and `R45_OPERATIONS.md` assume backups exist for erasure and restore; there are none for SQLite (O-02) | docs |

### Functional correctness
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| F-01 | Medium | The v1 project create writes the project, its meta and its first page without a transaction; a failure leaves a project with no pages, which the editor cannot open | `DesignProjectController.php:66-73` |
| F-02 | Medium | Four v1 endpoints are reachable but unused by any view or script: `canvases.store/update`, server-side `export.svg/png` (rendered in the request) and `ai-generations.store` (mock). This is dead attack surface | `routes/web.php:94-100` |
| F-03 | ~~Low~~ Withdrawn | The audit read the queue line as hourly. It is not: `QMIN` is `0-59/2` or `1-59/2`, so the worker runs every 2 minutes (corrected in EA-3) | `deploy.yml` (`QMIN=...-59/2`) |
| F-04 | Low | A manual version snapshot reads pages outside a transaction; two automatic snapshots can race | `VersionService.php:57-89` |
| F-05 | Low | Deleting an asset checks usage, then deletes (check-then-act); a save in between can lose a placed picture | `AssetStudioController.php:217-232` |
| F-06 | Low | Comment listing caps threads at 500 but loads replies without a limit | `CommentController.php:37` |
| F-07 | Medium | Production has no design-system token sets (preflight warning): the Token sets and Components library pages are empty, and the drift scan has nothing to check | deploy run 46030723454 |

### UX/UI and accessibility
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| U-01 | **High** | In dark mode the cookies, terms and privacy pages are unreadable: dark grey text on a near-black ground (title 1.07:1, body 1.84:1). This regressed since R-45 | axe: 9 states, 54 nodes on privacy; screenshot |
| U-02 | Medium | Profile and security offers password change, 2FA, email change and password-confirmed delete to people who only sign in through InfoDot (ties to S-01, S-04 and D-01) | screenshot `/user/profile` |
| U-03 | Low | Legal pages have the bare title "Dot.Design" (R-45 gave every other page a named title) | sweep |
| U-04 | Low | Home's "Start at a size" tiles sit on uneven baselines with large gaps at 1440 px | screenshot `/dashboard` |
| A-01 | Medium | No accessibility check runs in CI: only 7 PHPUnit a11y tests. The axe sweep, keyboard and contrast scripts exist but are manual, which is how U-01 slipped in | `ci.yml` |
| A-02 | Medium | The editor (186 sweep states) and the R-50 to R-61 shell changes (switcher, dashboard, SSO pages) have not been re-swept or keyboard-walked since R-45. No manual screen-reader pass is recorded | `docs/R45_A11Y.md` |

### Email and notifications
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| E-01 | **High** | Production mail is `log`: team invitations, password resets and SSO claim codes are never delivered. Existing unlinked accounts cannot finish the InfoDot claim flow. Preflight only warns | deploy preflight 2026-11-27; `config/mail.php:17`; `ClaimService.php:199` (**Owner**: approve copying InfoDot's `MAIL_*`, as done for Dot.Files) |
| E-02 | **High** | Every product notification is off: comments, mentions, review requested and review decided go nowhere. `DESIGN_INTEGRATION_NOTIFY` is false, personal workspaces are excluded, and Notify needs a rule per event | `.env.example:170`; `NotificationPlanner.php:121` (**Owner**: Notify secret) |
| E-03 | Medium | With `log` mail, full messages (claim codes, reset links, signed invite URLs) go into `laravel.log`, and `server-logs.yml` prints the last 120 lines into GitHub Actions logs | `config/mail.php:73-76`; `server-logs.yml:57-63` |
| E-04 | Medium | Invitations send synchronously after the row is written, with no catch: an SMTP failure gives a 500, and the orphaned invite then blocks the retry | `InviteTeamMember.php:32-37` |
| E-05 | Medium | Sharing a design, even with a named member, notifies nobody. Adding or removing a member, accepting an invitation, and security events (password changed, 2FA off, account deleted) send nothing either | `NotificationPlanner.php:63-67` |
| E-06 | Low | `.env.example` sender `hello@infodot.co.za` differs from the fleet's `no-reply@infodot.co.za`; the config fallback is `hello@example.com` | `.env.example:77`; `config/mail.php:114` |
| E-07 | Medium | DMARC `p=none` with no `rua`; SPF softfail | `dig` (**Owner**: DNS) |
| E-08 | Low | No in-app notification centre: the bell is only a "reviews waiting" count (no list, no mark-read, no preferences) | `partials/app-header.blade.php:37` |

### Performance and scalability
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| P-01 | **High** | Production runs SQLite with `busy_timeout`, `journal_mode` and `synchronous` all unset and `DEFERRED` transactions. Sessions, cache and the queue share the same file. The save path reads and then writes inside a deferred transaction, where `lockForUpdate` does nothing, so concurrent saves and share views can fail with "database is locked" | `config/database.php:41-44`; `PageStore.php:74-90`; `.env.example:52-62` |
| P-02 | Medium | Each public share view renders every page's SVG in the request, uncached, and writes a view row | `PublicShareController.php:41-50`; `ShareService.php:112` |
| P-03 | Medium | The asset library and usage endpoints scan every visible page's JSON (about 25 ms per 1,000 pages, no index table) | `docs/R45_PERF.md:97` |
| P-04 | Medium | Manual, review and approved versions are full copies kept forever: storage per project has no bound | `VersionService.php:57-99` |
| P-05 | Low | `ai_generation_logs` and `design_projects.template_id` have no index; operator-only token and component lists are unbounded | migrations |
| M-01 | Medium | No response time or concurrency figure exists for the production engine (SQLite) | none |

### Code quality
| ID | Sev | Finding |
| --- | --- | --- |
| Q-01 | **High** | The PHPStan configuration is broken: it fails before analysing, hides 178 level-5 errors, and CI does not run it (`phpstan.neon.dist:8-9`) |
| Q-02 | Medium | `pint --test` fails on 19 files, a regression since R-45 |
| Q-03 | Medium | Files over 500 lines. PHP: `DocumentSanitiser` (1,021), `OpValidator` (798), `DesignPreflight` (786), `TemplateChecker` (730), `BrandKitService` (623). JS: `engine/input`, `commands`, `output/resize`, `render`, `vector-pdf`, `doc/schema`, `pages/brief`, `studio` |
| Q-04 | Low | Dead files at the root: `index.html` ("Coming Soon"), `styles.css`, an empty `iki.md`, `dot.logos8.png`. A v1 controller layer overlaps the v2 studio (`PageStore::savePrepared` serves only the dead v1 route) |
| Q-05 | Low | `.env.example` uses pgsql against a database named `infodot`, which is neither production nor a safe default. Tailwind 3 and 4 are both installed. `R45_PERF.md` and `deployment.md` say production is PostgreSQL |

### Operations and CI
| ID | Sev | Finding | Owner |
| --- | --- | --- | --- |
| O-01 | **High** | Deploy is not pinned to the commit CI tested. CI and the asset build run on the dispatched ref, then the host runs `git reset --hard origin/main`. There is no check that the run came from `main`, and no SHA match. A run from another branch, or a merge during the gate, ships untested code with assets from another tree (`deploy.yml:145-155, 357-360`) | |
| O-02 | **High** | No regular, consistent backup of the live SQLite database:<br>• `scripts/ops/backup.sh` refuses anything but pgsql;<br>• the runbooks describe `pg_dump` and `pg_restore`;<br>• the only restore point is the deploy's `tar` of the app folder, taken hot, before maintenance mode, without `.backup` or an integrity check, so it can be torn (`deploy.yml:246-277`). | partly: InfoDot `backups.yml` covers the app on demand |
| O-03 | Medium | Logging guidance contradicts itself: `deployment.md` says `LOG_LEVEL=warning`, but the `security.*` audit lines are `info`. `LOG_STACK` defaults to `single`, which means no rotation if the host `.env` omits it | |
| O-04 | Medium | CI gates: PHPUnit on SQLite and PostgreSQL, JS tests, the build, the manifest, the bundle budget and a signed-in smoke test. Missing: PHPStan, Pint, `composer audit`, `npm audit`, `composer validate`, the E2E suite (`tests/e2e`, not wired in) and the axe sweep. No Dependabot | |
| O-05 | Low | Preflight's expected schedule and the deploy header omit `design:prune-expired` | |
| O-06 | Low | `ci.yml` and `server-logs.yml` declare no `permissions:` block | |
| O-07 | Low | No automatic rollback (a documented choice). The restore steps assume PostgreSQL | |

## 4. Verified sound (positive evidence)

**Tenant isolation**
- A global workspace scope covers projects, assets, canvases and AI logs (`HasWorkspaceScope.php:30-46`). Brand kits and templates use `ScopesToWorkspace`.
- Every nested route checks the child belongs to the project before authorising: comments, grants, shares, reviews, versions, pages, canvases and exports.
- Grants are limited to workspace members.

**Asset ownership**
- `ProjectAssets::allowedForSave` runs on every write path: canvas update, page store, page controller and copy.
- Templates strip `asset_id`. The brief's logo, photos and kit are ownership-checked. The export resolver re-checks ownership.

**Share links**
- 40-character random tokens, stored as SHA-256 and compared with `hash_equals`.
- No session or cookie on share routes. Revoked, expired and unknown links all get the same 404.
- Per-IP probe lockout, a per-link comment cap and a honeypot. Signed asset URLs are limited to pictures placed in the project.

**XSS and uploads**
- The SVG exporter escapes every attribute and text node, which protects the one raw SVG output on the share page.
- Uploads accept only JPEG, PNG and WebP. They are re-encoded through GD, given server-generated names, and served with `CSP: sandbox` and nosniff.

**SSO and the webhook**
- SSO: RS256 only, with issuer, audience, expiry, nonce and azp checks. Single-use state with PKCE. Back-channel logout is replay-protected by `jti`.
- The deep-link sanitiser blocks `//`, backslashes, `..` and their encoded forms. Local auth GET and POST are intercepted.
- The membership webhook uses HMAC over timestamp and body, a 5-minute window and a replay cache, and fails closed.

**SSRF**
- All outbound HTTP goes to configured hosts with redirects off. No user-supplied URL is ever fetched.

**Editor integrity**
- Saves are revision-guarded: a stale save becomes a conflict, not an overwrite.
- Page adds are idempotent. Page add, delete and restore are transactional, and restore snapshots first.
- One JSON schema is shared by PHP and JS. Request and canvas size limits are in place.

**Operations**
- `/up` runs a database query. The fleet `uptime.yml` probes `/up` and `/.env` every 10 minutes.
- Deploy forces `APP_DEBUG=false` and `APP_ENV=production`, and smoke-tests that no debug page appears.
- Branded error pages for 403, 404, 419, 429, 500 and 503.
- Crontab writes use flock with a verified read-back.

**Notifications design**
- The Notify listener runs after commit, uses idempotency keys, has a circuit breaker and timeouts, and never breaks the request.

## 5. Remediation plan

One PR per phase, each merged on green CI with the owner's go-ahead. Deploys:
- one at a time, never overlapping another Dot deploy;
- each preceded by InfoDot `backups.yml` for this app: mode=run, then mode=verify.

Phases run in the brief's priority order. Design work in EA-5 goes through the installed design skills and ends with the Impeccable check.

| Phase | Scope | Findings |
| --- | --- | --- |
| **EA-1 Security and privacy** | Make email read-only under SSO, synced from the ID token, and key the webhook on `infodot_user_uuid` (with regression tests for both attack paths). Strict redeem-origin check. Hide the password, 2FA and email panels for SSO-only accounts and add an SSO-safe self-deletion path (confirm by typing the workspace name) plus a `design:erase-user` operator command. Update composer packages and refresh the lock. Add `security.txt` and `SECURITY.md`. Draft the privacy policy update for the owner's approval: AI provider and transfer, sharing, guests, integrations, fixed retention periods, export, a working contact link | S-01, S-02, S-03, S-04, S-05, S-07, D-01, D-02, U-02 (behaviour) |
| **EA-2 Database and deploy safety** | SQLite tuning (WAL, `busy_timeout`, `synchronous=NORMAL`, `IMMEDIATE` transactions on the save path), with a concurrency test. A consistent pre-migration backup in `deploy.yml` (`sqlite3 .backup` or `VACUUM INTO`, inside maintenance mode, then `PRAGMA integrity_check`). `backup.sh` and the runbooks handle SQLite. Pin the deploy to the CI-tested SHA and refuse runs not dispatched from `main`. Fix `.env.example` to SQLite. Retention exception if the owner agrees | P-01, O-02, O-01, O-07, Q-05 (env), D-03, D-04 |
| **EA-3 Communication** | With the owner's go-ahead, copy InfoDot's `MAIL_*` to the host through a mail-config workflow, as for Dot.Files, then one controlled test send. Make preflight fail, not warn, on `log` in production. Redact mail bodies from logs. Invitations: send after commit, catch failures, allow a retry. Share, member-added and security notifications. A queue worker every 2 minutes. A minimal notification list behind the bell with mark-read. Turn on Notify once the owner sets the secret | E-01, E-02, E-03, E-04, E-05, E-06, E-08, F-03 |
| **EA-4 Functional and performance** | Wrap the v1 create in a transaction. Retire the four dead v1 endpoints (or route them to v2). Close the snapshot and asset-delete races. Bound replies. Seed token sets on the host (`DesignSystemSeeder`, owner go-ahead). Cache share renders by revision. Version retention policy for manual snapshots. Missing indexes. Measure save, list and share response times and concurrency on SQLite, and record them | F-01, F-02, F-04, F-05, F-06, F-07, P-02, P-03, P-04, P-05, M-01 |
| **EA-5 UX and accessibility** | Legal pages in dark mode (fix the shared prose tokens at the source) and titles. Simplify the profile page for SSO. Align the Home size grid. Re-sweep the editor and the R-50+ shell, with a keyboard walk. Wire the axe sweep (`--ci`) and the contrast script into CI | U-01, U-02, U-03, U-04, A-01, A-02 |
| **EA-6 Code quality, CI and operations** | Fix the PHPStan config, bring level 5 to zero (or a baseline with a falling count) and gate CI on it. Pint clean and gated. `composer validate`, `composer audit` and `npm audit` in CI, plus Dependabot. Wire the E2E suite. `permissions:` blocks. Remove dead files and the v1 layer. Split the largest classes where it pays off. Reconcile the docs (SQLite, logging), add `prune-expired` to preflight | Q-01, Q-02, Q-03, Q-04, Q-05, O-03, O-04, O-05, O-06 |
| **EA-7 Independent re-score** | Three fresh reviewers who did not do the work, on the merged result. Fix what they find. Write the final report `docs/programme/EA_FINAL_REPORT.md` with the Phase 12 scorecard and the Phase 13 deliverables | all |

## 6. Owner items (not done here)

| Item | Exact action |
| --- | --- |
| Mail | Approve copying InfoDot's `MAIL_*` settings into Dot.Design's host `.env` (as for Dot.Files, 2026-11-27), then approve one test send to an address you name |
| DMARC | Move `_dmarc.infodot.co.za` from `p=none` to `p=quarantine` with a `rua` reporting address once mail is confirmed; tighten SPF from `~all` to `-all` |
| Notify | Set the Dot.Notify secret and `DESIGN_INTEGRATION_NOTIFY=true`, and create the event rules in Notify (`docs/R45_INTEGRATIONS.md`) |
| Redeem URL | Confirm `INFODOT_REDEEM_URL` is set in the host `.env` (S-03) |
| Retention | Decide whether `design:prune-expired` and `design:prune-ai-proposals` run as a recorded exception to the essential-only cron order, or whether the privacy record says "paused since 2026-11-27" |
| Privacy policy | Approve the updated wording (EA-1 drafts it) |
| Token sets | Approve running `DesignSystemSeeder` once on production (EA-4) |
| AI | Optional: `ANTHROPIC_API_KEY` to switch the assistant on (it is honestly off today) |
| Branch protection | Your call; not changed |
| Screen reader | A manual VoiceOver or NVDA pass by a person (none can be driven here) |
