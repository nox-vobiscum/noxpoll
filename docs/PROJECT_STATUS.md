# NoxPoll — Project status and conversation reconciliation

> **Historical documentation checkpoint: 2026-12-09.** DEVENV-001 is complete. The reviewed MVP-001F security-hardening package is integrated, deployed and accepted for the current scheduling MVP with explicit Product Owner decisions on residual risks and evidence limitations. **Formally PO-closed on 2026-11-30**, with the documented residual risks and evidence limitations. General MVP release approval and remaining release gates are separate and remain open.

## Language addresses (2027-01-02)

**State:** released to staging and production on 2027-01-02 (NP-228, [record](DEPLOYMENT.md#language-addresses-np-228--2027-01-02)). Start page and info pages have one address per language (`/de/`, `/en/faq/` …) and show only that language. The old addresses redirect; poll links are unchanged. [UI_DESIGN.md](UI_DESIGN.md#search-engines) owns the behaviour.

**Verification (local):** all suites with the file and with MariaDB 11.8, on PHP's development server and in headless Chromium. NOT RUN by the agent: Apache with the changed `public/.htaccess`, real devices, Firefox, Safari, screen readers, link previews in real messengers.

## Live updates (NP-109) — 2027-01-02

**State:** implemented locally on `feature/live-update`, on top of NP-230; not released. No database change. [UI_DESIGN.md](UI_DESIGN.md#live-updates-np-109) owns the behaviour.

**How it works.** `GET /p/ID?live=VERSION` answers 204 if nothing changed, otherwise the public state of the poll with its new version, a hash of that state. 404 with `{"deleted":true}` means the poll is gone; an error page of the web server counts as a failure. The request starts no session, skips the daily cleanup, does not count towards the rate limits and never carries the host link. The interval is `NOXPOLL_LIVE_SECONDS` in `src/store.php`.

**Switching it off without a deployment:** an empty file `live-off` in the data folder (production `var/`, staging `var/staging/` in the separate staging account) stops the updates, with the database as well. For emergencies only. An empty file `live-off-false` is prepared in both folders and has no effect; rename it to `live-off` to switch off, and back to switch on again. Pages that are already open stop with their next question and start again only after a reload.

**Measurement** on one development computer with MariaDB 11.8 and PHP's development server, **not the hosting server**; median / 95th percentile. 100 visible tabs ask about 14 times a second, with 4 SELECTs each.

| Poll | Nothing new | Changed | Whole page |
| --- | --- | --- | --- |
| 8 dates, 12 people | 1.9 / 2.5 ms, empty | 1.9 / 2.6 ms, 3 KB | 2.9 / 3.7 ms, 42 KB |
| 40 dates, 100 people | 4.3 / 5.5 ms, empty | 4.8 / 5.8 ms, 108 KB | 12 / 14 ms, 674 KB |

**Verification (local):** all suites with the file and with MariaDB, including the new `tests/live_browser.mjs`, in headless Chromium. NOT RUN by the agent: the hosting server, real devices, Firefox, Safari and screen readers.

## Poll capacity (NP-230) — 2027-01-02

**State:** implemented locally, not released. `NOXPOLL_MAX_STORED_POLLS` is 2,000 instead of 200. No database change is needed.

**Measurement** with MariaDB 11.8 and a 64 MB buffer pool on one development computer, **not the hosting server**. Times are median / 95th percentile in milliseconds. "Typical" has 8 dates and 12 people per poll, "full" has 40 dates and 100 people in every poll.

| Polls | Content | Size | Open | Answer | Create | Delete all polls in one go |
| --- | --- | --- | --- | --- | --- | --- |
| 200 | typical | 4 MB | 1.6 / 2.4 | 3.5 / 5.4 | 3.3 / 6.0 | 0.2 s |
| 2,000 | typical | 28 MB | 1.4 / 2.0 | 4.5 / 7.1 | 4.6 / 8.4 | 2 s |
| 5,000 | typical | 65 MB | 2.2 / 2.8 | 4.2 / 5.9 | 3.8 / 4.8 | 7 s |
| 200 | full | 72 MB | 6.8 / 9.6 | 8.8 / 11 | 13 / 72 | 6 s |
| 1,000 | full | 343 MB | 7.6 / 11 | 9.8 / 82 | 13 / 100 | 34 s |
| 2,000 | full | 679 MB | 9.2 / 13 | 12 / 96 | 18 / 95 | 65 s |

**Reasons for 2,000.** Speed does not limit the number; disk space does. 2,000 typical polls need about 28 MB, and even the worst case stays below 1 GB. 5,000 would be fast enough but could reach about 1.7 GB (calculated), and the database quota of the hosting package is not known. The limit also bounds abuse: one address can create 6 polls an hour, so it needs about two weeks to fill the store.

**Cleanup.** It runs inside a visitor's request and deleted everything expired in one transaction. With a large backlog that could take longer than a request may last, and would then start again from zero each time. It now removes at most 20 polls per request (about 0.7 s in the worst case here) and marks the day as done only when nothing expired is left. Expired polls stay invisible in the meantime.

**Other limits.** 100 people per poll and the request limits are unchanged. The 16 MiB ceiling applies only to the old file storage, which shares the poll limit and would reach the ceiling first. `convert.php restore` refuses a result above it, so a large store cannot go back to the file.

## Times (2027-01-02)

**State:** released to staging and production on 2027-01-02 ([record](DEPLOYMENT.md#times-np-218--2027-01-02)) (NP-218). [UI_DESIGN.md](UI_DESIGN.md#times-np-218) owns the behaviour. A date is stored as text: a day, or a day with its time (`2027-01-16T14:00/18:00`). Everything that works with dates therefore stays the same, and polls with whole days are unchanged. The tables already had the columns, so the database needs no change.

**Verification (local):** all suites with the file and with MariaDB 11.8, a new browser suite (`tests/times_browser.mjs`), and a comparison of whole-day polls before and after in six window widths. The only difference there is a fix: with "online only", answers stuck out of their card in windows of about 1000 to 1150 pixels. NOT RUN by the agent: real devices, Firefox, Safari and screen readers.

## MariaDB storage (2027-01-01)

**State 2027-01-01:** staging and production run on MariaDB (steps 1 to 3 of 4; restore test waived by the Product Owner). Step 4 from mid-January 2027: remove the file storage code and delete `polls.json.before-database` on both servers. The Product Owner accepted moving to MariaDB first and adding times (NP-218) afterwards. [The procedure](DEPLOYMENT.md#moving-polls-to-mariadb-storage-001) has the steps, the way back and the records of both switches.

**Local measurement** (one computer, not the host): with 2,000 stored polls and 242,000 answers, reading a poll took 1.5 to 2.5 ms and saving an answer 2 to 5 ms, about the same as with 200 polls. The limit was raised afterwards, see [NP-230](#poll-capacity-np-230--2027-01-02).

## Search engine basics (2027-01-01)

**State:** released to staging and production on 2027-01-01 ([record](DEPLOYMENT.md#search-engine-basics--2027-01-01)): NP-224 to NP-227 and the part of NP-228 that works with the existing addresses ([backlog](BACKLOG.md#seo-review-2027-01-01--open-follow-ups)). [UI_DESIGN.md](UI_DESIGN.md) owns the behaviour. Open at that time: separate language addresses (since built, see above), landing pages (NP-229), capacity (NP-230) and Search Console, which needs the Product Owner's account.

**Verification (local):** all test suites and the layout check in headless Chromium. NOT RUN by the agent: real devices, Firefox, Safari, screen readers, and any effect on search results.

## Tighter voting card (2027-01-01)

**State:** released to staging and production on 2027-01-01 ([record](DEPLOYMENT.md#tighter-voting-card--2027-01-01)). [UI_DESIGN.md](UI_DESIGN.md) owns the behaviour. Result of the Product Owner's first phone test of the airy layout: share button beside the title and lower answer rows on phones, folded code explanation, rearranged desktop rows, neutral sample code, automatic footer year.

**Verification (local):** all test suites and the layout check in headless Chromium. NOT RUN by the agent: real devices, Firefox, Safari and screen readers.

## Airy layout and one favourite (2027-01-01)

**State:** released to production on 2027-01-01 ([record](DEPLOYMENT.md#airy-layout-and-one-favourite--2027-01-01)). [UI_DESIGN.md](UI_DESIGN.md#result-field-top) owns the behaviour.

- The earlier target of ten dates in a 1366×650 window was given up for more space (Product Owner decision).
- On a tie only the earliest date is shown as favourite, with the number of equally good dates next to it. The ranking itself is unchanged.

**Verification (local):** all test suites, and a layout check of 15 window sizes, 15 page states and both languages in headless Chromium. NOT RUN: real devices, Firefox, Safari and screen readers.

## Participant code and deleting your own answer (2026-12-31)

**State:** released to staging and production on 2026-12-31 ([record](DEPLOYMENT.md#participant-code-and-deleting-your-own-answer--2026-12-31)), followed by the [link preview](DEPLOYMENT.md#link-preview--2026-12-31) ([NP-220 and NP-222](BACKLOG.md#po-direction-2026-12-28--open-follow-ups)). [UI_DESIGN.md](UI_DESIGN.md#participant-code-and-withdrawing-an-answer) owns the behaviour.

- **Security:** a code has 40 random bits. The cookie is the code plus an HMAC of it with a random salt stored next to the answer, and storage keeps only the hash of that cookie value. The code alone therefore does not work as a cookie, so guesses have to pass the code form, which allows 20 entries per connection in 10 minutes. The code travels only in the POST body and in the owner's page, never in a URL. Somebody holding a copy of the storage file could compute codes from it; that copy already contains all names and answers.
- **Stored fields added, both optional:** answer `codeSalt`, poll `withdrawn` (counter). Older polls and answers work without conversion, and the previous release ignores both fields.
- **Known limit:** a tab that still shows an answer withdrawn elsewhere creates a new answer when it saves.

**Verification (local):** `verify-staging.sh`, `tests/participant_code_browser.mjs` and `tests/menu_browser.mjs` in headless Chromium. The Product Owner tested the flow on staging. NOT RUN: Firefox, Safari and screen readers.

## Localized error messages (2026-12-30)

**State:** released to staging and production on 2026-12-30 ([record](DEPLOYMENT.md#localized-error-messages--2026-12-30)). Errors that could still appear in English in the German interface are now shown in the interface language ([NP-306](BACKLOG.md#small-engineering-and-process-follow-ups)). No storage or data change.

**Verification (local):** `verify-staging.sh` passed as a whole; `tests/menu_browser.mjs` passed in headless Chromium. `tests/language_browser.mjs` stops at its second vote ("Bob") with a timeout; the same failure occurs on unchanged `main` (`6777119`), so it predates this change and is not fixed here. The switch of an error text in the browser is therefore only covered through the shared dictionary. NOT RUN: CI, staging, real devices.

## UI redesign (2026-12-28)

**State:** released to staging and production on 2026-12-28 (`cf6e808`), together with the shared Toolbox footer and the shared landing page top; see the [release record](DEPLOYMENT.md#ui-redesign-footer-and-landing-page-top--2026-12-28). The answer-header fix and shared contact address were released on 2026-12-29 at `330b35d`; see [deployment evidence](DEPLOYMENT.md#contact-address-and-answer-headers--2026-12-29). The rewritten information pages followed on the same day at `210315f`; see [deployment evidence](DEPLOYMENT.md#information-pages--2026-12-29). [UI_DESIGN.md](UI_DESIGN.md) owns behaviour.

**After the release:** "Notfalls" and "If needed" above the answer buttons were cut off; fixed and deployed to staging and production on 2026-12-29.

- Redesigned create and poll pages: result field, chronological/best-first/calendar views, "who has to attend", matrix, host side drawer, copy participant link. POC wording and the "Facilitator Toolbox" name removed from the pages.
- Poll settings (location, "If needed" on/off, "online only", "prefer on site", online-only days), per-answer online flags and comments, ranking rule.
- Host editing of title, description and location; DE/EN imprint and privacy pages; "back to poll" button on information pages; text limits counted in characters; dragging in the calendar no longer selects past days; the server checks dates against the creator's device date (localized error).
- **Stored fields added, all optional:** poll `location`, `allowMaybe`, `allowOnline`, `preferOnsite`, `onlineDays`; answer `online`, `comment`. Older polls work without conversion.

**Verification (local, 2026-12-28; full run at `78e99e9`, affected checks repeated after later changes):** PASS for PHP and JavaScript syntax, storage, parallel writes, HTTP smoke, ranking, staging, deploy package and release-policy tests. The two browser checks passed in a headless browser during implementation. NOT RUN: CI, `verify-staging.sh` as a whole, real devices and touch, screen readers, Firefox, Safari, target host.

**Acceptance:** the Product Owner tested functionally on a local machine and was very satisfied, then requested visual corrections and approved the host drawer. No release acceptance and no independent review.

**Corrections after independent review (2026-12-28, on top of `e6c8754`):** the comment notice names comments; an online-only day is weighed against on-site days by attendance, not by "No"; imprint and privacy are reachable without JavaScript; focus stays on the same person in the attendance filter and on a usable calendar control; the result summary shows open answers apart from "No"; the privacy text covers when the language cookie is set. PASS locally: PHP and JavaScript syntax, storage, ranking, staging, parallel writes, HTTP smoke, deploy package, release policy, both browser checks (headless Chromium without its own sandbox) and `git diff --check`. Desktop fit at 1366×650 is unchanged for the sample poll on first load and in the preview; at 1024px DE the preview can be taller than before. An independent re-review of the corrections found one defect ("No" answers counted as open in the result summary); it is fixed with regression tests and passed a further independent check. No findings for the other corrections. CI and the target host are still unverified.

**Desktop fit (headless Chromium, 2026-12-28; 10 dates, location, one-line description, 12 responses, 2 comments):** at 1366×650 the save button ends at 614px in DE and EN, light and dark, for participant and host, with the "× N open" button showing and after saving. A two-line description still fits (637px), as do 1366×625 and 1343×620. Does not fit: a title wrapping to two lines (672px), an 800-character description (748px), 1366×600 (14px over), 1000 and 1024px wide at 650px height (DE 694px, EN 668px). Not measured with real Windows fonts, browser zoom, Firefox or Safari. The page itself is 711px tall in the target case, so the footer still needs scrolling. The failed-delete state and, with 10 dates, the create page still scroll.

Open follow-ups: [BACKLOG.md](BACKLOG.md#po-direction-2026-12-28--open-follow-ups).

## Menu pilot production update (2026-12-25)

The shared menu, in-place language switching and the visually hidden success status are live on staging and production at `e73cd68`. [The release record](DEPLOYMENT.md#menu-status-release--2026-12-25) owns CI, FTPS and live verification. The iPhone and VoiceOver acceptance applies to the earlier staging build `3b3c1c3`. Approval of the public scheduling pilot remains separate.

## STAGING-001 — live staging verification (2026-12-23)

The first verified 12-file JSON candidate was deployed to staging on 2026-12-23. The scoped STG-07 PHP isolation test and the live STG-08 synthetic JSON smoke passed. [DEPLOYMENT.md](DEPLOYMENT.md#staging-001--target-host-verification-2026-12-23) owns the evidence and [production promotion review](DEPLOYMENT.md#production-promotion-review--2026-12-23). Production and public-pilot approvals remain separate.

## STAGING-001 — historical concept acceptance (2026-12-09)

- Owner-provided agent report: NoxPoll local main synchronized fast-forward to `3d43c5f28247455202dee5c792cd19d1d75ac763`, clean 0/0; Playbook `6f89b542c8bf08c4c6f84d06348e24ca0cb93e67` reviewed. EasyTimer reference main `f430c78a2e1e762d01178b8b31894643ab97f0b7`, develop `d6b0c94f11fb6816460352e95e0bc51de6dba7b8`. Workflow source inspected; some API calls failed; no live probes or runtime tests.
- PO accepted STG-01–08; [DEPLOYMENT.md](DEPLOYMENT.md#staging-001--accepted-concept-2026-12-09) owns the decisions. Owner created staging hostname and empty public directory. DNS/TLS and PHP filesystem isolation remain unverified. No runtime changes.
- Slice 02 implementation checkpoint: local main safely fast-forwarded to accepted `ededb139112054f4152ffd42c363b2ff6d0572ad`; dedicated branch `feature/staging-001-production-release-protection` (uncommitted at that original implementation checkpoint). Shared strategy/infrastructure and collaboration references read at Playbook `8aef8f3d7220d9af16aeb31116b96ab0d795a87e`; alignment only, no formal adoption. [Production workflow](../.github/workflows/deploy.yml) is manual-only in this working branch, with duplicate full-SHA confirmation, main/Owner/original-and-re-run checks, pinned checkout and dispatch/workflow/checkout/current-main equality. Current main is refreshed before tests and again before FTPS. Credentials, destination, strict FTPS, six-file allowlist, state exclusions and serialized deployment remain unchanged; the gate is separated by F-001 below. [DEPLOYMENT.md](DEPLOYMENT.md#reference-and-triggers) owns procedure and GitHub Free limitations; no paid Environment protections assumed.
- **PASS, locally executed:** PHP/JS and package-script syntax; isolated storage, parallel-write, HTTP smoke and package regression (4/4); [release safeguard regression](../tests/test_release_workflow.py) (11/11, including negative paths and disabled-gate condition checks); YAML parsing and package byte/inventory verification; `git diff --check`. The first HTTP smoke attempt failed at socket creation due to sandbox restrictions, before application startup; the same unchanged suite passed with authorized local loopback access. Both results retained in review evidence. Release tests use mock GitHub responses and inspect workflow conditions; they do not execute GitHub Actions or FTPS.
- **Refreshed operational evidence (initial implementation):** read-only Actions API on 2026-12-09 reported exactly 14 runs, all completed/success, none active/queued. Latest is [#14](https://github.com/nox-vobiscum/noxpoll/actions/runs/46307800213), 2026-11-29, SHA `f32e6a2b4f5788e2039e63bd77da22dacce596e9`. Owner confirms `NOXPOLL_DEPLOY_ENABLED=false`; connector cannot independently read repository variables. Remote main still contains the historical automatic workflow until separately authorized integration; the legacy gate must remain permanently false/unset.
- **F-001 focused correction:** independent review confirmed the original archive's integrity, 11/11 release-policy tests, 4/4 package tests and release safeguards, but identified legacy reactivation through a shared gate. PO approved permanent `NOXPOLL_DEPLOY_ENABLED` retirement and exclusive `NOXPOLL_PRODUCTION_DEPLOY_ENABLED` use in the new workflow, disabled when absent. Credential/FTPS conditions, skip messages and tests corrected; [DEPLOYMENT.md](DEPLOYMENT.md#production-gate-separation--f-001-2026-12-09) owns required Owner configuration and remaining trusted-repository-write boundary. `NOXPOLL_STAGING_DEPLOY_ENABLED` is reserved only; no staging implementation. Historical evidence and the previous archive remain intact.
- **PASS, focused local verification:** 12/12 release-policy tests (original safeguards plus independent historical/new-gate activation and absent-gate cases), 4/4 package tests, YAML and diff checks. Correction scope preserves the reviewed validator, all other release safeguards, credentials/destination/state and runtime/package files. No unrelated runtime suite repeated; original verification remains historical evidence.
- **Independent focused re-review and PO acceptance: PASS (2026-12-09, PO-provided).** F-001 resolved; no outstanding findings. PO confirms 12/12 release-policy and 4/4 deployment-package tests and a screenshot showing both `NOXPOLL_DEPLOY_ENABLED=false` and `NOXPOLL_PRODUCTION_DEPLOY_ENABLED=false`. Values are Owner evidence, not independently queried. The accepted correction archive SHA256 is `87b0614de17a4c4d0fdb5ed38417c4bc5cccdc47ecdcfb88bd35bff2cdcd4e0d`; pre-integration verification confirmed its digests and byte equality of all 26 snapshot files, unchanged runtime and baseline `ededb139112054f4152ffd42c363b2ff6d0572ad`.
- **Authorized acceptance/integration checkpoint:** commit and normal push of the existing feature branch, regular PR merge, fast-forward local main and preservation of the feature branch. Exactly one fresh Owner dispatch from the resulting main SHA is authorized, with duplicate SHA confirmation and both gates remaining false. No production transfer is authorized. Acceptance documentation is the only addition to the reviewed correction.
- **Actions acceptance: VERIFICATION PENDING.** The connector supports PR/integration and run inspection but exposes no workflow-dispatch capability; local GitHub CLI and browser are not authenticated. A successful Owner-authenticated main dispatch, validation/regression/package results and explicit skipped credential/FTPS steps remain required. Do not substitute local tests or integration success for this evidence; STOP if unavailable. Final integration and verification evidence belongs to the persistent project/day archive and PR record. No GitHub variables, credentials, runtime, staging pipeline or MariaDB changes are authorized; future staging slices and general MVP release gates remain open.

## STORAGE-001 / CAPACITY-001 — discovery checkpoint (2026-12-09)

- Slice 01 accepted: owner-provided agent static analysis at `804cb5bacebda043c8d0dea63bf8d4c65571df37`. All polls share one JSON snapshot and exclusive write lock; individual reads load the whole snapshot. Rate-limiter state has separate file locking and global per-action/network counters. Existing concurrent tests cover creation/cleanup and limiter contention, not concurrent voting or live polling. Local CLI PDO had no drivers. No runtime tests executed in discovery.
- Slice 02 evidence collection complete for architecture evaluation: [central All-Inkl hosting evidence](https://github.com/nox-vobiscum/nox-playbook/blob/464fc92431d38b25286b6d47596ab4cebde0f066/infrastructure/ALL_INKL.md). KAS and read-only database queries support a MariaDB/InnoDB candidate; scoped web diagnostic confirms pdo_mysql. Provider-managed database backups and restore options observed, not tested. Owner showed authenticated diagnostic HTTP 200 and subsequent HTTP 404; physical file absence and local secret deletion not separately confirmed. No new database or restore performed.
- Slice 03: PO accepted ARC-01 through ARC-10 on 2026-12-09; [architecture decision](PRODUCT_VISION.md#17-po-architecture-decision--storage-001--capacity-001-2026-12-09) is authoritative. Prefer replacing custom persistence mechanics rather than storing the entire JSON snapshot in SQL. Preserve current behavior and security invariants, atomic authorization/status/quota/vote operations, independent limiter accounting even on rejected or rolled-back votes, exact case-sensitive IDs, retention metadata and failure semantics. Rate-limiter backend/scope, data transition, schema, numeric limits and recovery objectives remain open. No speculative future question model or live transport.
- Actual DB connection, concurrency, integrity, isolated restore and deployment separation belong to subsequent authorized staging verification. PHP worker capacity and effective account quotas unknown. No measured capacity guarantee. Current production unchanged except temporary diagnostic exposure; no new application deployment. General MVP acceptance remains open. Next checkpoint: STAGING-001 concept and isolated environment establishment, then storage transition design and separately approved implementation.

## Recovery and public-pilot concept checkpoint (2026-12-08)

- Owner-provided agent report: PR #19 merged closure documentation into main at `a7093920d236fb9c2e97f181bccf8e3cfdfce4e8`; local main tracked origin/main, 0/0, clean; feature preserved at `eb005779e9c0a1074516ef53c573853c013af3d7`. No new workflow or deployment observed. Runtime unchanged; current production not re-probed.
- PO confirmed public-pilot target and product/architecture/operations direction in [PRODUCT_VISION.md](PRODUCT_VISION.md), [MVP_001.md](MVP_001.md), [BACKLOG.md](BACKLOG.md) and [DEPLOYMENT.md](DEPLOYMENT.md). No general release approval; MVP-001F remains closed.
- Next: STORAGE-001/CAPACITY-001 joint evaluation; storage decision, separate staging, any approved migration, remaining gates and final pilot acceptance. UI-DNA evolves alongside functional development. No implementation or new runtime testing in this documentation checkpoint.
- Shared strategy: [Nox Playbook product strategy](https://github.com/nox-vobiscum/nox-playbook/blob/af952b8d79f6223c4bb62996f916265d03f326db/PRODUCT_STRATEGY.md); decision alignment only, not formal playbook adoption or v1.0 release.

## DEVENV-001 and MVP-001F local verification

This section is the authoritative detailed record of the Product Owner-provided migration and local security verification. The documentation contributor did not execute these checks. Evidence applies to the exact migration checkpoint, not automatically to later runtime changes.

- Repository: `nox-vobiscum/noxpoll`; branch: `feature/mvp-001f-security-hardening`.
- Migration checkpoint (runtime unchanged): `e07dfaf463e4dc21fadcfb5cd62af8f8216c3d50`; remote `main` at documentation preflight: `aacdff50ae881ed5b568e908c00dd48ed2186b60`.
- Environment: Ubuntu/WSL2, VS Code Remote WSL, PHP CLI 8.5.4, Python 3.14.4, Node.js 22.22.1, npm 9.2.0.
- **PASS (PO-reported):** `php -l public/index.php`, `php -l public/router.php`, `php -l src/store.php`, `node --check public/assets/app.js`, `php tests/store.php`, `python3 tests/test_parallel_writes.py`, `python3 tests/smoke.py`, `python3 tests/test_deploy_package.py` (4/4), `git diff --check` and `git status --short --branch`. Working tree and index were clean afterwards.
- **PASS (PO-reported security regression):** valid local hosts and exact absolute share origins; forwarded-header isolation; local HTTP cookie policy for all three cookie types; participant identity preserved on vote edits; invalid/missing hosts and invalid ports rejected.
- **PASS (PO-reported request boundaries):** 65535 and 65536 encoded bytes returned HTTP 303 and created polls; 65537 returned HTTP 413 with and without an existing session. Rejected requests changed neither cookies nor relevant state; due retention cleanup occurred only on admissible requests.

DEVENV-001 replaces Windows as the current development workflow. The previously approved Windows PHP verification exception is no longer needed. NP-301 and NP-305 are superseded by this migration, without asserting that Windows PATH or packaging portability problems were fixed; historical evidence and the existing Windows runner remain preserved.

### Historical review closure and Product Owner acceptance (2026-11-29)

- **Independent review and focused re-review: PASS.** F-001 and F-002 are resolved; no outstanding material review findings remain.
- **Product Owner acceptance:** the documentation correction package is accepted; review closure, commit and normal push to the existing feature branch are authorized.
- Existing runtime review and the WSL regression evidence recorded above remain valid; runtime code, tests and workflows are unchanged from the migration checkpoint. Runtime tests are not repeated solely for documentation changes.
- **At this review checkpoint, MVP-001F was integration-ready** and merge, deployment and live probes still required separate Product Owner authorization. Those later authorizations and results are recorded below.

## MVP-001F final acceptance consolidation (2026-11-30)

- **Implementation and review: PASS.** The migration checkpoint above supplies runtime and WSL regression evidence. Independent review and focused re-review passed on 2026-11-29; F-001 (outstanding hosting verification) and F-002 (actual forwarded-header cookie issuance) are resolved, with no outstanding material review findings. The PO accepted the documentation correction package; feature checkpoint `e2e84e8e34881c688f2555f7269f2021553016d0` preserved the reviewed runtime/tests/workflows.
- **Integration and deployment: PASS, separately PO-authorized.** [PR #18](https://github.com/nox-vobiscum/noxpoll/pull/18) integrated the exact approved feature tree. The resulting main revision, mandatory CI checks, strict FTPS transfer and accepted pre-integration backup are recorded once in [deployment evidence](DEPLOYMENT.md#mvp-001f-deployment-evidence-2026-11-29). Existing runtime review and local regression remain valid; no local runtime suite was rerun solely for documentation changes.
- **Target-host acceptance: verified results plus explicit PO acceptance of deviations/limitations.** [DEPLOYMENT.md](DEPLOYMENT.md#target-host-acceptance--mvp-001f-security-hardening-sec-01020305) owns SEC-01/02/03/05, the session strict-mode check, focused Host investigation, runtime diagnostics, full-cycle results and test-data cleanup. [TECHNICAL_DEBT.md](TECHNICAL_DEBT.md#mvp-001f-accepted-residual-risks-2026-11-30) owns the accepted residual risks and their reassessment boundary. Unobserved private state and infrastructure behavior are not relabeled verified.
- **Formal closure: PO-approved, 2026-11-30.** MVP-001F is closed with the documented residual risks and evidence limitations. The PO's scoped acceptance removes the previously outstanding limitations as package-closure blockers, without relabeling unknown infrastructure behavior as verified. No further infrastructure investigation or provider support request is required at this stage.

General MVP release is **not approved**. Privacy/legal disclosures, backup lifecycle and recovery, target-host concurrency/durability, live abuse controls, mobile/accessibility/full DE/EN acceptance and remaining product/authorization/timezone decisions stay governed by [MVP_001.md](MVP_001.md), [BACKLOG.md](BACKLOG.md) and the open technical debt register. The PO authorized this final documentation correction, commit and safe feature-branch push only; no new probes, runtime/configuration changes or deployment.

## Shared-standard alignment

The accepted foundation (FOUND-001) and collaboration/quality contracts (COLLAB-001) in [nox-playbook](https://github.com/nox-vobiscum/nox-playbook/tree/86b7faba54cbd3abfa2b7ade876ef1d8f92105c8) were consulted for this correction: [principles](https://github.com/nox-vobiscum/nox-playbook/blob/86b7faba54cbd3abfa2b7ade876ef1d8f92105c8/PRINCIPLES.md), [collaboration](https://github.com/nox-vobiscum/nox-playbook/blob/86b7faba54cbd3abfa2b7ade876ef1d8f92105c8/COLLABORATION.md) and [quality](https://github.com/nox-vobiscum/nox-playbook/blob/86b7faba54cbd3abfa2b7ade876ef1d8f92105c8/QUALITY.md). Central v1.0 adoption release is not yet approved; this is an alignment check, not formal adoption or project migration to that standard. Apply LEAN, KISS, Knowledge DRY, capability/feasibility preflight and exception-based reporting within this authorized package.

---

> **Historical snapshot: 2026-11-25.** The following records that date, including deployed revision `a7111534fa2188a874bf7a7d630aec6b25103e1e` (PR #17; initial deployment `00ab168`). Newer local and hosting evidence above supersedes older unknowns; this is not a statement of today's deployed HEAD.

## Historical snapshot 2026-11-25 — experimental POC deployment

| State | Evidence |
| --- | --- |
| **Implemented on `main`** | Everything in the 2026-11-23 snapshot below plus deletion (MVP-001E.1), retention/cleanup and FAQ/About (MVP-001E.2A–2B.2), capacity limits (MVP-001C.1), rate limiting (MVP-001C.2), fail-closed poll storage (BR-1, merged via PR #16) and the NP-011 to NP-013 UX/i18n corrections (merged via PR #17). |
| **Deployed (owner-performed)** | `00ab168` to `https://noxpoll.at/` via the FTPS workflow; first run needed an empty-state-file workaround; a later no-op run preserved `var/`. Poll storage was initialized once with `[]` as a genuinely new installation. `a711153` was then deployed automatically by workflow #13 as the first incremental synchronization (exactly `public/index.php` and `src/store.php` replaced, no deletions, existing poll data intact). Details and run links: [DEPLOYMENT.md](DEPLOYMENT.md#deployment-evidence-2026-11-25). The agent could not access the workflow runs; evidence is owner-reported or from the independent review. |
| **Live acceptance (owner-reported)** | Desktop functional pass (NP-008), six targeted 404 checks for `src/`, `var/` and the state file (MVP-09), manual restore drill with test data (NP-005), live acceptance of NP-011 to NP-013 including vote editing after reopen (BACKLOG). |
| **Not evidenced** | Mobile/touch, keyboard/accessibility, full DE/EN (English stale-form rejection only by automated tests), post-restore authorization/voting/cleanup, target-host locking/atomic replacement under concurrency, HTTPS enforcement/headers/PHP settings, All-Inkl snapshot restore. |
| **Not released** | Public reachability is not MVP release approval. Release blockers TD-001 to TD-007, quality gaps TD-008 to TD-013 and NP-003 (privacy/legal) remain open. |

**Operational context (until revoked by the Product Owner):** the owner is the sole actual user; polls contain disposable test data only; destructive tests may be performed within explicitly agreed test scope. This temporary condition does **not** weaken security, privacy or persistence requirements.

**Completed slice:** NP-011 to NP-013 (singular/plural counts, localized closed-poll error, no stale save confirmation) are implemented, merged (PR #17), deployed incrementally (workflow #13) and owner-accepted on 2026-11-25. No next slice is authorized yet. While `NOXPOLL_DEPLOY_ENABLED` is `true`, merging any runtime change to `main` deploys it.

---

> **Historical snapshot: 2026-11-23.** Verified GitHub `main` HEAD: `a5c5692f602780d6817ad85a2e0b04e412a97668`. Statements below reflect that date (for example "no deletion yet" and "no production availability claim") and are superseded where the 2026-11-25 snapshot above differs.

## Confirmed identity and implementation

- Product is **NoxPoll**, an independent, free-first Facilitator Toolbox application. The Product Owner reports registration of **`noxpoll.at` at All-Inkl**. Domain registration is not verified public DNS/HTTPS or live service.
- Repository `nox-vobiscum/noxpoll`; local Windows folder `D:\dev\noxpoll`. Experimentally deployed stack is **not claimed**: committed source is PHP 8.1+ with vanilla JS/CSS, shared JSON file under `var/`, separate cooperative file lock and temporary-file atomic replacement. No database or mandatory login for the first scheduling pilot.
- Browser can create a date-only scheduling poll with title, description and 1–24 future days. Participants respond with names and Yes/If needed/No, editing later in the same browser via per-poll proof cookie. Host can close/reopen via separate management secret. No deletion yet.
- **Confirmed pilot-specific visibility:** The full named participant × date matrix and aggregate totals are visible to anyone holding the participant URL, including before closing. The notice warns about link forwarding. This supersedes the earlier generalized *host-configurable visibility* concept **for the first pilot only**. Configurable hiding remains later candidate.
- **Merged delivery:** MVP-001D results matrix and `tests/run-all.cmd` merged via [PR #6](https://github.com/nox-vobiscum/noxpoll/pull/6) (merge `eab79496`). URL-001 eight-character Base64url public ID and `/p/<id>` routes merged via [PR #7](https://github.com/nox-vobiscum/noxpoll/pull/7) (merge `a5c5692f`). Host management token remains independently 48 characters long.
- **Local verification:** The Product Owner reported `ALL TESTS PASSED` for all seven Windows runner checks after URL-001 corrections on 2026-11-22. Previous independent diff reviews addressed URL routing and language-test isolation findings. Actual Apache/mod_rewrite on All-Inkl, mobile/a11y acceptance, CI deployment outcome and production security remain unverified.
- **Prepared, not authorized release:** GitHub Actions runs on pushes to `main` affecting `public/**` or `src/**`. FTPS transfer is conditional on `NOXPOLL_DEPLOY_ENABLED == 'true'`. The variable and actual run/transfer states were not inspected; no production availability claim is justified.

## Scope and open decisions

First target: the Product Owner's next **two or three actual scheduling polls**, replacing a third-party Doodle-like workflow. Public no-login creation is a deliberate simplification, not a substitute for abuse controls, lifecycle safety, privacy or legal notices. Historical next slice was MVP-001E; deletion and active retention are implemented. Current priorities are the 2026-12-08 recovery and public-pilot concept checkpoint above; privacy, backup/recovery and final acceptance remain open. No full visual redesign has been authorized.

### Valuable small observations

- The functional results UI tested in desktop light/dark looked promising; user explicitly deferred visual polishing. The results appear far down the page, the table is not yet easily scanned, and multiple totals per date feel cramped. These are tracked in [BACKLOG.md](BACKLOG.md).
- PHP in external Windows `cmd` was available while VS Code/PowerShell/agent terminals could not resolve it. PowerShell 5.1 rejects `&&`; run `tests/run-all.cmd` externally if needed.
- The smoke test launches an isolated PHP server and data directory; tests must never remove real `var/polls.json`. A DE/EN test once leaked a locale cookie by sharing an HTTP client, resolved with separate clients.
- An observed HTTP test hang triggered use of a temporary server log instead of an unread `stderr` pipe, bounded HTTP and startup timeouts, bounded subprocess shutdown and management-secret-redacted errors. Root cause of the original hang was not conclusively proven.
- Local and Apache routing both distinguish `/p`, `/p/` and `/p/<id>` and preserve query parameters. No legacy `/?poll=…` migration: Product Owner confirmed no production poll data predating release.
- A public poll ID is a URL locator **not** administrative proof. The confidential `manage` parameter must not leak to participants; the token remains long.

## Documentation reconciliation checklist

| Source | Finding and disposition |
| --- | --- |
| Product vision | Broad long-term configurable results and unstarted architecture claims had become misleading; clarify actual pilot exception and new merged state without discarding long-term ideas. |
| MVP contract | Feature descriptions were largely correct but some still said “implemented locally” after merge. Correct evidence without falsely asserting public release. |
| Developer briefing | Former easyPoll branding and “no CI/deployment pipeline” statements were stale; update the current-state section and preserve evergreen process rules. |
| Historical POC record | Old Windows verification and PR review evidence should remain historical, while obsolete “unchanged poll URLs” and pending PR wording need a dated clarification. |
| README | Update experimental status, registered domain, current features and links to new backlog/status documents. |
| Deferred ideas | New [BACKLOG.md](BACKLOG.md) records product expansion, UX observations, operational blockers and Windows test lessons with status and priority. |

## Document ownership and limits

`README.md` introduces the project; `PRODUCT_VISION.md` owns confirmed product direction; `MVP_001.md` owns first-pilot requirements; `TECHNICAL_DEBT.md` owns risks; `BACKLOG.md` owns future work; `DEPLOYMENT.md` owns workflow/runbook; `UI_DESIGN.md` owns page look and behaviour; `POC_001.md` owns historical review evidence. This file records only an as-of snapshot.

This audit covers the **current NoxPoll conversation and accessible repository documents**. It cannot guarantee completeness against every earlier separate chat, uncommitted local change, unretrieved file, or uninspected GitHub Actions/environment setting. Report such gaps rather than inventing them.
