# NoxPoll — GitHub Actions FTPS deployment

**Status (2026-11-25):** Experimental POC deployment of commit `00ab16889b8caabeb0cc4fc0e6a717881b3ab38f` to `https://noxpoll.at/`, performed by the owner (see [Deployment evidence](#deployment-evidence-2026-11-25)). Public reachability is **not** MVP release approval; the release gates in [MVP_001.md](MVP_001.md) and [TECHNICAL_DEBT.md](TECHNICAL_DEBT.md) remain in force.

## Reference and triggers

The workflow follows EasyTimer's strict FTPS, dedicated technical account, release allowlist and non-destructive sync conventions. EasyTimer's *production* workflow is manual; NoxPoll is intentionally configured for **automatic deployment after runtime changes on main**, as requested. Planning Poker's Actions cover CI/E2E and its application runs on Koyeb rather than All-Inkl FTPS.

The workflow runs for pushes/merges to `main` touching `public/**` or `src/**`. Both are runtime paths: `src/store.php` is not publicly accessible but is required at runtime. Pure changes to documentation, tests, scripts, or workflow YAML do **not** trigger an automatic deploy. Mixed commits containing runtime changes do. A manual `workflow_dispatch` is also available on `main`.

Before uploading, the workflow runs PHP/JS syntax checks, isolated storage/20-process/HTTP regression tests, deploy-package tests and builds an explicitly allowlisted release artifact. Any failure prevents transfer. A newly introduced runtime file fails packaging until deliberately added to the allowlist.

## Secrets and variables

Under repository **Settings → Secrets and variables → Actions** configure:

| Kind | Name | Value |
| --- | --- | --- |
| Secret | `NOXPOLL_FTPS_HOST` | All-Inkl FTPS host with a valid TLS certificate |
| Secret | `NOXPOLL_FTPS_USER` | Dedicated technical FTP user limited to the NoxPoll directory |
| Secret | `NOXPOLL_FTPS_PASSWORD` | Strong, unique password |
| Variable | `NOXPOLL_DEPLOY_ENABLED` | Leave **unset/false initially**. Only set `true` after an explicit owner GO. On 2026-11-25 the owner enabled it for the experimental POC deployment; this is not an MVP release approval. |

The dedicated FTP account is restricted to the NoxPoll **project root**, so the workflow uses the constant `server-dir: /`. No destination-path variable is needed. Confirm that `/` in this FTP login contains or can contain `public/`, `src/`, and server-writable `var/` as siblings. **If `/` is already the public web document root instead, do not enable deployment:** the current runtime package would make `src/` web-accessible. The domain document root must point only at the project's `public/` child. Verify the FTP user cannot reach other hosted projects. The upload deliberately excludes `var/`, development documentation, tests, and all secrets.

## Safety and first activation

1. Merge this workflow only after reviewing it. Since only workflow/docs/test/tool files change, this merge should not trigger the automatic deployment path filter.
2. While `NOXPOLL_DEPLOY_ENABLED` is unset/false, a **manual** workflow run checks syntax, tests and packaging but skips FTPS transfer. This is the first recommended CI acceptance test.
3. Before enabling live transfer, verify actual All-Inkl FTP root and TLS behavior, PHP version, persistent data permissions, HTTPS, backups/restore, poll deletion and retention, and MVP-001 privacy/security release gates.
4. After the separate production GO, set `NOXPOLL_DEPLOY_ENABLED=true`. Then changes to `public/**` or `src/**` on `main` trigger automatic FTPS upload; docs-only merges do not. **While the variable stays `true`, merging a runtime change into `main` is a deployment.** The agent has not inspected its current value; check it before every runtime merge.
5. **New FTP account only:** before the first enabled run, create an empty, zero-byte `/.noxpoll-ftps-state.json` in the dedicated FTP account root (see [evidence](#deployment-evidence-2026-11-25)). Never empty or replace an existing populated state file.
6. The FTP action uses strict explicit FTPS on port 21 with `dangerous-clean-slate: false` and excluded `var/**`. Previously **tracked runtime files** can still be removed by incremental synchronization; `var/**` must never enter the tracked release artifact. Do not use a shared FTP directory.
7. Roll back code via a separately reviewed revert of runtime files. Never reset or delete actual poll data during deployment.

## First installation of poll storage

NoxPoll never creates poll storage on its own. If `polls.json` or its directory is missing, poll pages, poll creation and voting respond with HTTP 503 ("Poll data is currently unavailable"), and automatic retention cleanup does not run. The start page, FAQ and About remain available. This prevents a lost or not-yet-restored data file from silently being replaced by an empty database.

For a genuine first installation only, create the storage once by FTP:

1. Create the directory `var/` as a sibling of `public/` and `src/` (outside the web document root), unless it already exists.
2. Upload a file named `polls.json` into `var/` whose entire content is exactly `[]` (valid JSON, no BOM). If `NOXPOLL_DATA_PATH` is configured, use that path instead of `var/polls.json`.
3. Ensure PHP can read and write the file and create files in `var/` (lock file, temporary replacement files, cleanup marker and rate-limit state).
4. Open `/p/Unknown1?lang=en`: it must show "Poll not found." (HTTP 200), not the unavailable message. Without `lang=en` the localized German text "Die Umfrage wurde nicht gefunden." is expected.

`polls.json` is runtime data: it is excluded from Git (`/var/*`) and from the deployment package (`var/**`) and must stay that way.

**Never overwrite an existing `polls.json` with `[]`** — not during upgrades, redeployments, troubleshooting or recovery. If the application reports unavailable poll data on an installation that previously held polls, the storage was lost or damaged: restore `polls.json` from a backup (see NP-005 in `docs/BACKLOG.md`) instead of re-initializing it. Upload a restored file under a temporary name first and then rename it to `polls.json`, so the application never reads a partially transferred file.

## Deployment evidence (2026-11-25)

Initially deployed commit: `00ab16889b8caabeb0cc4fc0e6a717881b3ab38f`; currently deployed: `a7111534fa2188a874bf7a7d630aec6b25103e1e` (workflow #13). The agent could not open the workflow runs (GitHub API/web returned 404 for its credentials); the following is **owner-reported** evidence with run links.

**Initial FTPS deployment — [workflow #11](https://github.com/nox-vobiscum/noxpoll/actions/runs/45607242893):**

- The first enabled attempt failed with `ECONNRESET (data socket)` after trying to retrieve the not-yet-existing state file `/.noxpoll-ftps-state.json`.
- Write permissions of the dedicated FTP account were verified manually.
- After the owner created an empty, zero-byte `/.noxpoll-ftps-state.json` in the FTP account root, a subsequent enabled deployment succeeded with unchanged workflow and application code. The action then populated the state file (observed size 1832 bytes).
- Strict FTPS, port 21, certificate validation and non-destructive synchronization were not changed.
- This is an **empirically successful workaround**, not a proven root cause of the underlying protocol failure. Related upstream report: [SamKirkland/FTP-Deploy-Action#489](https://github.com/SamKirkland/FTP-Deploy-Action/issues/489).

**Storage initialization:** `https://noxpoll.at/` was reachable, but the first poll creation failed because poll storage did not exist yet (expected fail-closed behaviour). The owner created `/var/polls.json` containing `[]` once, following [First installation](#first-installation-of-poll-storage); the application then created its own lock, rate-limit and retention-marker files, and poll creation and persistence worked. This was a genuinely new installation; it is not a pattern for missing or damaged storage on an installation that held polls.

**Repeat deployment — [workflow #12](https://github.com/nox-vobiscum/noxpoll/actions/runs/45624838421):** successful FTPS run reporting Local Files 9, Server Files 9, 0 changed files/folders, 0 B uploaded, deleted and replaced, and an updated state file. (The allowlisted package has six files; the reported count presumably includes directories — not verified.) An existing test poll (one participant, three Yes answers) remained available in a fresh incognito browser afterwards. This proves a **no-op synchronization that preserved `var/`**; the first incremental deployment with changed runtime content followed in workflow #13 (below).

**Incremental deployment — [workflow #13](https://github.com/nox-vobiscum/noxpoll/actions/runs/45656996986) ([FTPS job](https://github.com/nox-vobiscum/noxpoll/actions/runs/45656996986/job/139356242886)):** triggered automatically by merging [PR #17](https://github.com/nox-vobiscum/noxpoll/pull/17) (NP-011 to NP-013; merge commit `a7111534fa2188a874bf7a7d630aec6b25103e1e`). Syntax, regression and packaging checks passed; the strict FTPS deployment succeeded and replaced exactly the two changed runtime files `public/index.php` and `src/store.php` (55.2 kB) while the four other runtime files stayed unchanged, with zero deletions and an updated state file (FTPS step 7.9 s). The existing test poll and its responses remained intact afterwards (Product Owner confirmed). Run details were verified in the independent review; the agent still could not open the run (API 404). Together with workflows #11 and #12 this verifies the **initial deployment, a no-op synchronization and an incremental synchronization** of the experimental POC; it is not MVP release approval. The Node.js runtime warning persists (TD-013).

**Public resource isolation:** the owner reported HTTP 404 for `/src/`, `/src/store.php`, `/var/`, `/var/polls.json`, `/.noxpoll-ftps-state.json` and `/var/polls.json.ratelimit.key`. This is targeted evidence that the document root is not the FTP root, not a comprehensive security audit.

**Manual restore drill:** see NP-005 in [BACKLOG.md](BACKLOG.md). The local backup copy is kept outside the Git repository and must never be committed.

**Runtime warning:** GitHub Actions reported that `actions/checkout@v4` and `SamKirkland/FTP-Deploy-Action@v4.3.5` target Node.js 20 and were forced to run on Node.js 24; the deployment succeeded regardless (TD-013).

The workflow does not itself validate that the production site is safe to use. All live-release decisions remain subject to `docs/MVP_001.md` and `docs/TECHNICAL_DEBT.md`.
