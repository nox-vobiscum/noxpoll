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

## Target-host acceptance — MVP-001F security hardening (SEC-01/02/03/05)

The following procedures verify the four security findings in MVP-001F and are required before marking the slice complete on the target host.

### SEC-01/02 — Cookie hardening (PHPSESSID, noxpoll_v_*, noxpoll_lang)

On the production target host (https://noxpoll.at/), using a fresh browser session:

**Verify session cookie Secure/HttpOnly attributes:**
1. Open Developer Tools (F12 → Storage/Application → Cookies) on https://noxpoll.at/
2. Create a new poll by filling in the form and submitting (e.g., poll with 2 dates, text title).
3. Inspect the PHPSESSID cookie: confirm **Secure=true** and **HttpOnly=true**.
4. If PHPSESSID shows Secure=false in production HTTPS, the hardening is not in effect and indicates a PHP/server override or reverse-proxy behavior not detected by is_https().

**Verify participant-identity cookie Secure/HttpOnly attributes:**
1. After poll creation, vote on the poll in the same browser.
2. Inspect the noxpoll_v_* cookie (name includes a UUID): confirm **Secure=true** and **HttpOnly=true**.

**Verify language cookie hardening:**
1. Click language toggle (DE/EN) or navigate with `?lang=de` / `?lang=en` query string.
2. Inspect noxpoll_lang cookie: confirm **Secure=true** and **HttpOnly=true**.
3. Verify poll results page still displays in the selected language (HttpOnly does not affect functionality).

**Verdict:** All three cookie attributes must be Secure=true and HttpOnly=true in production HTTPS. If Secure=false for PHPSESSID, escalate to Product Owner and restore previous version until the root cause (PHP ini override, reverse proxy, CDN) is identified.

### SEC-03 — Request-body size limit (65536 bytes = 64 KiB)

**Exact boundary test with curl (Windows PowerShell):**

```powershell
# 1. Test 65535 bytes (must NOT be rejected)
$payload = @{title = "Test"; dates = @("2025-01-15", "2025-01-16"); name = ""} | ConvertTo-Json
$body = $payload -replace '""', ('"' + ('x' * 65472) + '"')  # Pad to exactly 65535 encoded bytes
$bodyBytes = [System.Text.Encoding]::UTF8.GetBytes($body)
Write-Host "Payload length: $($bodyBytes.Length) bytes"
$response = Invoke-WebRequest -Uri "https://noxpoll.at/" -Method Post -Body $body -SkipHttpErrorCheck
Write-Host "65535 bytes: HTTP $($response.StatusCode)"
# Expected: HTTP 200 (poll created) or HTTP 400 (validation error), NOT 413

# 2. Test 65536 bytes (must NOT be rejected)
$body = $payload -replace '""', ('"' + ('x' * 65473) + '"')
$bodyBytes = [System.Text.Encoding]::UTF8.GetBytes($body)
Write-Host "Payload length: $($bodyBytes.Length) bytes"
$response = Invoke-WebRequest -Uri "https://noxpoll.at/" -Method Post -Body $body -SkipHttpErrorCheck
Write-Host "65536 bytes: HTTP $($response.StatusCode)"
# Expected: HTTP 200 or HTTP 400, NOT 413

# 3. Test 65537 bytes (must be rejected with HTTP 413)
$body = $payload -replace '""', ('"' + ('x' * 65474) + '"')
$bodyBytes = [System.Text.Encoding]::UTF8.GetBytes($body)
Write-Host "Payload length: $($bodyBytes.Length) bytes"
$response = Invoke-WebRequest -Uri "https://noxpoll.at/" -Method Post -Body $body -SkipHttpErrorCheck
Write-Host "65537 bytes: HTTP $($response.StatusCode)"
# Expected: HTTP 413 (Request Entity Too Large)
```

Adjust the padding calculation to achieve exact byte lengths. Use Content-Length headers to verify transmission size:

```powershell
$uri = "https://noxpoll.at/"
$body = ...  # 65537 bytes as above
$request = [System.Net.HttpWebRequest]::CreateHttp($uri)
$request.Method = "POST"
$request.ContentLength = $body.Length
# ... send request and inspect response code
```

**Verdict:**
- 65535 bytes: HTTP 200 or 400 (accepted by size guard).
- 65536 bytes: HTTP 200 or 400 (accepted by size guard).
- 65537 bytes: HTTP 413 (rejected by size guard).

If 65537 bytes returns HTTP 400 instead of 413, the application-level size guard is not in effect. If it returns HTTP 200, neither the Apache nor PHP guard is enforced.

### SEC-05 — Host validation

**Test 1: Valid production hostname**
```powershell
$response = Invoke-WebRequest -Uri "https://noxpoll.at/" -SkipHttpErrorCheck
# Expected: HTTP 200 (start page loads)
```

**Test 2: Localhost still works in development (local only)**
```powershell
# Local PHP CLI-server (not applicable on production All-Inkl)
# If a development server is running on localhost:8088:
$response = Invoke-WebRequest -Uri "http://localhost:8088/" -SkipHttpErrorCheck
# Expected: HTTP 200 (start page loads, no Host rejection)
```

**Test 3: Invalid Host header rejection (requires curl to set arbitrary Host)**
```bash
# Using Git Bash or WSL on Windows:
curl -H "Host: evil.com" "https://noxpoll.at/" -v
# Expected: HTTP 400 (Bad Request), no session created, no poll data accessed
```

**Test 4: Forwarded-Host cannot override (requires curl)**
```bash
curl -H "X-Forwarded-Host: evil.com" "https://noxpoll.at/" -v
# Expected: HTTP 200 (request accepted), but generated links use https://noxpoll.at/, not evil.com
# Inspect page source or JSON response for absolute URLs; none should use X-Forwarded-Host value
```

**Test 5: WWW subdomain rejected**
```bash
curl "https://www.noxpoll.at/" -v
# Expected: HTTP 400 (Bad Request) if the DNS resolves www.noxpoll.at to the same server
# If www.noxpoll.at does not resolve, this test is not applicable
```

**Verdict:**
- Production hostname (noxpoll.at) must return HTTP 200.
- Invalid Host headers must return HTTP 400 before session creation.
- Forwarded headers must not influence origin decisions.
- If a request with Host: evil.com is accepted (HTTP 200), the validation is not in effect.

### SEC-01/02/03/05 — Full cycle acceptance

1. Create a poll with votes in a fresh production session (verifies no session fixation, cookie handling, host acceptance).
2. Edit a vote and confirm results update (cookie persistence across requests).
3. Close and reopen the poll (authorization, storage access).
4. Delete the poll with the host link (bearer-token verification, storage mutation).
5. Verify poll data persists in backup and cleanup does not remove unexpired records.

**Verdict:** All existing workflows must continue to function without behavioral changes.

### Rollback procedure

If any target-host acceptance step fails:

1. Contact Product Owner and report the specific failure (e.g., "PHPSESSID Secure=false in HTTPS" or "65537 bytes HTTP 200 instead of 413").
2. Merge a revert of the security-hardening feature branch on the development repository (do not modify production data).
3. Analyze the root cause (e.g., PHP ini_set override, All-Inkl reverse-proxy header behavior, different hosting configuration).
4. File a separate issue or task with the finding and required investigation.
5. Do not re-deploy until the specific failure is explained and an alternative implementation is approved.

The workflow does not itself validate that the production site is safe to use. All live-release decisions remain subject to `docs/MVP_001.md` and `docs/TECHNICAL_DEBT.md`.
