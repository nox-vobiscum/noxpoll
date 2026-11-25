# NoxPoll — GitHub Actions FTPS deployment

**Status:** Prepared but disabled; not approved for public deployment. This is a pipeline setup, not a live release.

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
| Variable | `NOXPOLL_DEPLOY_ENABLED` | Leave **unset/false initially**. Only set `true` after an explicit production-release GO. |

The dedicated FTP account is restricted to the NoxPoll **project root**, so the workflow uses the constant `server-dir: /`. No destination-path variable is needed. Confirm that `/` in this FTP login contains or can contain `public/`, `src/`, and server-writable `var/` as siblings. **If `/` is already the public web document root instead, do not enable deployment:** the current runtime package would make `src/` web-accessible. The domain document root must point only at the project's `public/` child. Verify the FTP user cannot reach other hosted projects. The upload deliberately excludes `var/`, development documentation, tests, and all secrets.

## Safety and first activation

1. Merge this workflow only after reviewing it. Since only workflow/docs/test/tool files change, this merge should not trigger the automatic deployment path filter.
2. While `NOXPOLL_DEPLOY_ENABLED` is unset/false, a **manual** workflow run checks syntax, tests and packaging but skips FTPS transfer. This is the first recommended CI acceptance test.
3. Before enabling live transfer, verify actual All-Inkl FTP root and TLS behavior, PHP version, persistent data permissions, HTTPS, backups/restore, poll deletion and retention, and MVP-001 privacy/security release gates.
4. After the separate production GO, set `NOXPOLL_DEPLOY_ENABLED=true`. Then changes to `public/**` or `src/**` on `main` trigger automatic FTPS upload; docs-only merges do not.
5. The FTP action uses strict explicit FTPS on port 21 with `dangerous-clean-slate: false` and excluded `var/**`. Previously **tracked runtime files** can still be removed by incremental synchronization; `var/**` must never enter the tracked release artifact. Do not use a shared FTP directory.
6. Roll back code via a separately reviewed revert of runtime files. Never reset or delete actual poll data during deployment.

## First installation of poll storage

NoxPoll never creates poll storage on its own. If `polls.json` or its directory is missing, poll pages, poll creation and voting respond with HTTP 503 ("Poll data is currently unavailable"), and automatic retention cleanup does not run. The start page, FAQ and About remain available. This prevents a lost or not-yet-restored data file from silently being replaced by an empty database.

For a genuine first installation only, create the storage once by FTP:

1. Create the directory `var/` as a sibling of `public/` and `src/` (outside the web document root), unless it already exists.
2. Upload a file named `polls.json` into `var/` whose entire content is exactly `[]` (valid JSON, no BOM). If `NOXPOLL_DATA_PATH` is configured, use that path instead of `var/polls.json`.
3. Ensure PHP can read and write the file and create files in `var/` (lock file, temporary replacement files, cleanup marker and rate-limit state).
4. Open `/p/Unknown1?lang=en`: it must show "Poll not found." (HTTP 200), not the unavailable message. Without `lang=en` the localized German text "Die Umfrage wurde nicht gefunden." is expected.

`polls.json` is runtime data: it is excluded from Git (`/var/*`) and from the deployment package (`var/**`) and must stay that way.

**Never overwrite an existing `polls.json` with `[]`** — not during upgrades, redeployments, troubleshooting or recovery. If the application reports unavailable poll data on an installation that previously held polls, the storage was lost or damaged: restore `polls.json` from a backup (see NP-005 in `docs/BACKLOG.md`) instead of re-initializing it. Upload a restored file under a temporary name first and then rename it to `polls.json`, so the application never reads a partially transferred file.

The workflow does not itself validate that the production site is safe to use. All live-release decisions remain subject to `docs/MVP_001.md` and `docs/TECHNICAL_DEBT.md`.
