# Enterprise readiness: final report (Dot.Design)

Brief: `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26). Baseline and plan: `EA_ENTERPRISE_AUDIT.md`
(EA-0, 2026-11-30). This report covers Phase 12 (the scorecard) and Phase 13 (the deliverables), on 2026-12-01.

## 1. Executive summary

- **Baseline (EA-0, `c9459cb`, my own audit): 6.3 / 10.** No Critical finding. Seven High.
- **Independent re-score (EA-7, `852528a`, three fresh reviewers who did none of the work): 6.9 / 10**, or 7.1 on the
  code alone. The difference is that production still runs `c9459cb`, so none of the fixes is live.
- **EA-8 (#65)** fixes the code findings of that re-score: three High, eight Medium and several Low. It has not been
  re-scored independently. No number is claimed for it here.
- **The 9.5-10 target is not met, and this report does not claim it.** What stands between the code and it is mostly
  outside the code:
  - deploying it;
  - a working mailer;
  - an off-host copy of the backups;
  - the retention-cron decision;
  - a screen-reader pass;
  - real-host measurement.

  Inside the code, four pieces of larger work are left: an asset-usage index, retention for named versions, the
  end-to-end suite in CI, and security emails for local accounts.

Every change was merged on green CI with the owner's go-ahead:

| PR | Phase |
|---|---|
| #41 | EA-0 |
| #42 | EA-1 |
| #43 | EA-2 |
| #44 | EA-3 |
| #45 | EA-4 |
| #46 | EA-5 |
| #47 | EA-6 |
| #64 | EA-6b |
| #65 | EA-8 |

**Nothing has been deployed since `c9459cb`.** Deploys are manual and need the owner's go-ahead plus a verified backup.

## 2. Scorecard (brief's weights)

| Area | Weight | EA-0 baseline | EA-7 independent | Basis of the independent score |
|---|---:|---:|---:|---|
| Security and data protection | 20% | 7.5 | **7.0** (8.0 on code) | Thorough tenant isolation, share links, uploads, SSO, webhook, CSP; production lacks EA-1; retention not enforced (owner cron order); notification erasure and mail-link injection (both fixed in EA-8) |
| Functional correctness | 15% | 7.0 | **7.5** | Sound save path and transactions, 1,982 tests; asset-delete and restore races and page-delete loss (fixed in EA-8); E2E not in CI |
| UX/UI quality | 15% | 7.0 | **7.0** | Coherent in both themes, no overflow down to 320 px; share-page icon and placeholder bugs and an empty-state CSS collision (fixed in EA-8); small consistency slips open |
| Accessibility | 10% | 7.0 | **8.0** | 366/384 axe states clean, keyboard 49/49, contrast, labels, motion, focus all pass; 768 px target size (fixed in EA-8); no screen-reader pass |
| Email and notifications | 10% | 3.5 | **5.0** | Sound design (in-app centre, queued mail after commit, membership checks, preference, Notify dedupe); host mailer is `log`, so nothing is delivered; no security emails |
| Performance and scalability | 10% | 5.5 | **6.5** | SQLite tuning verified (0 lock errors on saves under load); the asset-delete scan holding the lock (fixed in EA-8); usage scans linear (P-03) and named versions unbounded (P-04) |
| Code quality | 10% | 6.0 | **7.5** | Gates green (Pint, PHPStan with a shrinking baseline, audits), v1 layer gone; large files, duplicate tree walkers, unused events |
| Infrastructure and operations | 10% | 5.0 | **6.0** | Deploy pinned to the tested SHA, SQLite restore point with integrity check, CI gates, Dependabot, disclosure policy; no off-host backup copy (the reviewer recorded "no scheduled backup"; see section 10), nothing deployed, mailer `log`, no alerting |
| **Weighted total** | 100% | **6.3** | **6.9** (7.1 on code) | |

**Gate:** no Critical finding was found by any reviewer. The three code Highs from EA-7 are fixed in EA-8. The two
operational Highs (R1-01, R1-02) are owner items.

## 3. What was done, by phase

| Phase | PR | Scope |
|---|---|---|
| EA-0 | #41 | Baseline audit, findings register, plan |
| EA-1 | #42 | Email address owned by InfoDot under SSO; webhook keyed on uuid; strict launch-origin check; SSO-safe profile; self-service account deletion and `design:erase-user`; Laravel 13.44 and Symfony 8.2 (composer audit clean); `security.txt` and `SECURITY.md`; privacy policy rewritten (owner approved) |
| EA-2 | #43 | SQLite busy timeout, WAL, synchronous NORMAL, IMMEDIATE transactions, with a preflight check; deploy pinned to the commit CI tested; consistent `VACUUM INTO` restore point inside maintenance mode; `backup.sh` for SQLite; runbooks |
| EA-3 | #44 | In-app notifications with a bell panel and a page; email copy with a per-person switch; invitation failure handling; mail kept out of `laravel.log`; sender fallback; `mail-config.yml` (not run) |
| EA-4 | #45 | v1 endpoints off in production; races in snapshots and asset delete; replies bounded; share SVG cached per revision; log indexes; SQLite measured (the R-45 settings lost 43 and 56 of 72 concurrent saves, the EA-2 settings none) |
| EA-5 | #46 | Legal pages readable in dark mode; guest page titles; editor double banner; a11y job in CI as a deploy gate |
| EA-6 | #47 | PHPStan running with a baseline gate; Pint repo-wide; quality job (validate, audits); Dependabot; read-only workflow tokens; log rotation default; dead files |
| EA-6b | #64 | v1 controllers, PNG exporter and mock image generator removed; tests ported to the current endpoints |
| EA-7 | none | Independent re-score by three fresh reviewers |
| EA-8 | #65 | Fixes for the re-score's code findings (section 2 and the PR) |

## 4. Status of every EA-0 High

| ID | Finding | Status |
|---|---|---|
| E-01 | Production mailer is `log` | **Owner**: run `mail-config.yml` copy, then test. The code now says so honestly (EA-8) |
| E-02 | Product notifications off | **Fixed in code** (EA-3: in-app plus own mail); delivery waits on E-01 |
| O-01 | Deploy not pinned to the tested commit | **Fixed** (EA-2) |
| O-02 | No consistent SQLite backup | **Partly**: deploy restore point and `backup.sh` fixed (EA-2); nightly host backups run at 02:40 (InfoDot `backups.yml`); the gap is an off-host copy (R1-02, corrected in section 10) |
| P-01 | Untuned SQLite | **Fixed and measured** (EA-2, EA-4) |
| Q-01 | PHPStan broken | **Fixed** (EA-6): runs, gated, baseline 172 to 169 and only allowed to shrink |
| U-01 | Legal pages unreadable in dark mode | **Fixed** (EA-5) |

## 5. Outstanding risks and external dependencies (owner)

| Item | Exact action |
|---|---|
| Deploy | Production runs `c9459cb`; `main` has #42 to #65. Back up through InfoDot `backups.yml` (mode=run, then mode=verify), then `gh workflow run deploy.yml --repo sakhilebhayi/Dot.Design --ref main -f confirm=deploy`. It runs 4 additive migrations; the first request switches the SQLite file to WAL |
| Mail | Approve `mail-config.yml` mode=copy (InfoDot's `MAIL_*` onto this host), then mode=test to an address you set in the `MAIL_TEST_TO` secret |
| Backups | Nightly backups already run at 02:40 server time for every app on the host, Dot.Design included. They stay on the same host, so set `BACKUP_OFFSITE` for an off-account copy |
| Retention | The privacy policy states fixed periods, but `design:prune-expired` and `design:prune-ai-proposals` are paused by the essential-only cron order. Either allow them as an exception (add both to `config/dot_cron.php` `essential`) or have the policy say they are paused |
| DMARC | `_dmarc.infodot.co.za` is `p=none` with no `rua`; SPF ends `~all` |
| Dot.Notify | Optional: set the secret and `DESIGN_INTEGRATION_NOTIFY=true`, then create the event rules in Notify |
| Token sets | Approve `php artisan db:seed --class=DesignSystemSeeder --force` once on the host (F-07) |
| Legal entity | Confirm the name in the terms and privacy policy ("BluePin Inc") against your records (R3-08) |
| Screen reader | One manual VoiceOver or NVDA pass by a person |
| Dependabot | #48 to #63 are open: review and merge on green as you choose (Tailwind 3 to 4 needs care) |
| Alerting | Choose an error or uptime alerting channel (R1-08); the fleet `uptime.yml` probes `/up` only |

## 6. Code work left (not done, with the reason)

- **P-03, asset-usage index.** A `design_asset_usage` table written by every page writer. The scan is safe since
  EA-8, because it no longer holds the lock, but it is linear: about 3 s per single-asset delete at 6,000 pages.
- **P-04, retention for manual, review and approved versions.** Deleting people's history is an owner decision.
- **R2-05, the E2E suite (13 specs) in CI.** One spec, `11-editor-polish` (canvas share with a panel open), fails
  locally and needs a look first.
- **R3-06, security emails for local accounts.** Password changed, 2FA off, account deleted, member added or
  removed. These are moot for InfoDot-managed accounts.
- **Q-03, the largest files.** Splitting `DocumentSanitiser`, `DesignPreflight`, `OpValidator` and others: large
  work with no defect behind it.
- **Small UX slips from EA-7.** Two size lists that disagree, a repeated milestone banner, stock Jetstream copy on the
  profile page, "Log in" on the 404 for signed-in people, clipped titles, uneven error copy (R3-09 to R3-15).
- **One transient 768 px target-size state in the editor.** "Lock in place", one state, light only.

## 7. Testing and CI at the end

- **PHPUnit:** 1,991 tests, 1,984 pass and 7 skipped, on SQLite and PostgreSQL.
- **JS:** 784 tests pass.
- **Smoke:** the signed-in production-like smoke test passes.
- **Quality:** Pint (whole repository) and PHPStan level 5 against its baseline both pass. `composer validate`,
  `composer audit` and `npm audit` (production, high and above) are clean.
- **Accessibility:** the axe job covers every page at three widths and the editor at 1440, light and dark, and passes
  with 0 serious violations; the contrast check passes.
- **Deploy gate:** `deploy.yml` runs all of the above through `ci.yml`.

## 8. Ongoing maintenance

**Per release**
- Merge Dependabot updates on green.
- Before each deploy, run a `backups.yml` run and verify.
- Read the deploy log's preflight block and smoke check.

**Monthly**
- A restore drill from the newest SQLite copy (`docs/R45_OPERATIONS.md` section 3).
- Let the PHPStan baseline only shrink.

**Quarterly**
- Run this brief again with fresh reviewers.

**Keep running in CI**
- The axe sweep and the keyboard script.
- New pages go into `scripts/dev/a11y/scenarios.mjs` when they are added.

## 9. Evidence

- Baseline: `docs/programme/EA_ENTERPRISE_AUDIT.md`.
- SQLite measurements: `docs/programme/EA4_SQLITE_PERF.md`.
- Each phase's PR description lists its checks.
- Exploit-level detail for security findings stays out of this public repository, in the owner's private audit folder.

## 10. Update, 2026-12-01 (after this report was written)

- **Backups: correction.** Sections 1, 2, 4 and 5 first said scheduled backups were paused by the 2026-11-27 cron order.
  That was wrong. The nightly backup cron line was never removed: the InfoDot `backups.yml` inventory shows a 02:40
  backup of every app on the host, and its `schedule` mode reported the line already in place. What is missing is a
  copy off the host (`BACKUP_OFFSITE`). The scores in section 2 are left as the reviewers gave them.
- **Deployed.** `b08059a` (#42 to #65) went live through `deploy.yml`, after a `backups.yml` run and verify of
  Dot.Design. Preflight had no failures, the SQLite file is in WAL mode, and the smoke check passed.
- **Mail.** `mail-config.yml` copied InfoDot's mail settings (mailer `smtp`, sender on infodot.co.za, previous `.env`
  kept on the host) and its test send was accepted (1 sent, 0 failed).

