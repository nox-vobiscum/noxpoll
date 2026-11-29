# NoxPoll — GitHub Actions FTPS deployment

**Historical deployment status (2026-11-25):** Experimental POC deployment of commit `00ab16889b8caabeb0cc4fc0e6a717881b3ab38f` to `https://noxpoll.at/`, performed by the owner (see [Deployment evidence](#deployment-evidence-2026-11-25)). Public reachability is **not** MVP release approval; the release gates in [MVP_001.md](MVP_001.md) and [TECHNICAL_DEBT.md](TECHNICAL_DEBT.md) remain in force.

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
7. Roll back code only after explicit Product Owner authorization for the rollback, merge and deployment, via a separately reviewed revert of runtime files. Never reset or delete actual poll data during deployment.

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

Initially deployed commit: `00ab16889b8caabeb0cc4fc0e6a717881b3ab38f`; last deployed revision evidenced in this record: `a7111534fa2188a874bf7a7d630aec6b25103e1e` (workflow #13). The agent could not open the workflow runs (GitHub API/web returned 404 for its credentials); the following is **owner-reported** evidence with run links.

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

## Confirmed hosting evidence and outstanding acceptance

The following consolidates historical hosting evidence supplied by the Product Owner for this documentation closure. These checks were not executed by the documentation contributor and do not establish deployment or acceptance of MVP-001F:

- HTTP redirects to HTTPS; certificate verification passed.
- HSTS `max-age=600000`, restrictive CSP, `Referrer-Policy: no-referrer`, `X-Content-Type-Options: nosniff` and `Cache-Control: no-store` were confirmed.
- Private resources were not publicly accessible (targeted paths are recorded in the [deployment evidence](#deployment-evidence-2026-11-25)).
- `var/` has permissions `0700` with functional PHP read/write access; sensitive files have `0600`, lock files `0644`.
- Configurable KAS access logs and visitor statistics are disabled. This does not establish the behavior or retention of provider-internal logs.
- Initial, no-op and incremental FTPS deployments passed as recorded above. The manual storage restore drill passed for its limited scope; [NP-005](BACKLOG.md) owns the drill details and broader backup lifecycle gaps.

**Still outstanding:** HTTPS cookie policy after hardening deployment, actual webserver request-limit enforcement, production hostname policy, `open_basedir` / hosting isolation, provider-internal logs, live rate limiting and target-host concurrency. Broader backup lifecycle acceptance remains open. See [TD-001 to TD-007](TECHNICAL_DEBT.md). Public reachability is not MVP release approval.

The following platform verification also remains outstanding on the target host; the confirmed evidence above does not settle these checks:

- Actual target-host PHP version and `display_errors` configuration, plus PHP error-logging configuration and behavior. PHP error logging is distinct from configurable KAS access logs/statistics and provider-internal logs.
- FTPS jail confinement to the NoxPoll project and file ownership. Confirmed restrictive permission values and functional PHP read/write access do not establish ownership or account confinement.
- Target-host `flock`, `rename` and `fsync` semantics: cooperative locking, atomic replacement and durability, including behavior under concurrent HTTP requests. Local checks and the limited restore drill do not establish these target-host semantics.

## Target-host acceptance — MVP-001F security hardening (SEC-01/02/03/05)

**Prepared procedures; NOT RUN in this documentation correction.** MVP-001F is locally verified at the [DEVENV-001 checkpoint](PROJECT_STATUS.md#devenv-001-and-mvp-001f-local-verification), pending final review, integration, authorized deployment and target-host acceptance. Obtain explicit Product Owner authorization before live testing, and separately for merge, deployment or rollback. Use only authorized disposable test data; keep management URLs, cookie jars and captures out of Git and shared logs. Confirm tools, host access and safe state observation before testing; unavailable evidence remains pending.

### SEC-01/02 — Complete cookie policy

After authorized hardening deployment, inspect actual `Set-Cookie` responses and browser storage in a fresh HTTPS session at `https://noxpoll.at/`:

| Cookie | Trigger | Required policy |
| --- | --- | --- |
| `PHPSESSID` | First admissible page request | `Secure`, `HttpOnly`, `SameSite=Lax`; PHP uses strict session mode. Lifetime/path/domain are inherited from PHP session configuration (usual defaults: session lifetime, `Path=/`, no Domain). Record actual target settings and verify appropriate lifetime and application scope without an unnecessarily broad domain. |
| `noxpoll_v_<poll-id>` | Successful vote, including edit | `Secure`, `HttpOnly`, `SameSite=Lax`, `Path=/`, host-only (no Domain), expiry approximately 31536000 seconds (one year) from issuance. Poll ID is the eight-character public ID, not a UUID. |
| `noxpoll_lang` | Explicit `?lang=de` / `?lang=en`, including the language switch | `Secure`, `HttpOnly`, `SameSite=Lax`, `Path=/`, host-only (no Domain), expiry approximately 31536000 seconds (one year) from issuance. |

Create a poll, vote from a separate participant session, then edit the response. Verify one participant remains with updated answers and the same identity; cookie proof values may be refreshed. Switch language and verify persistence after navigation without a `lang` parameter. Confirm the session remains usable through create, vote and management requests; strict mode alone is not a complete session-fixation test.

For local CLI-server HTTP, all three cookies retain `HttpOnly` and `SameSite=Lax`, but have no `Secure` attribute; the persistent cookie scope/lifetimes stay as above. This is intentional local behavior, already covered by the reported regression evidence. PHP's `HTTPS` server variable controls cookie Secure flags; arbitrary forwarded headers are ignored. Canonical production link generation alone does not prove HTTPS detection is correct. Escalate a target mismatch; do not automatically roll back.

### SEC-03 — Exact encoded request sizes (scheduling MVP only)

The 65536-byte / 64 KiB limit is exclusively for the current scheduling MVP. Future image/file uploads require a separate approved request, format, validation, storage, quota, retention, privacy and abuse policy.

The PHP guard checks `CONTENT_LENGTH` before session initialization, retention cleanup and request handling. Apache's `LimitRequestBody 65536` is configured in `public/.htaccess`; its actual target-host enforcement is not yet verified. A 413 response alone cannot identify the rejecting layer.

**Linux/WSL preparation (Python 3 and curl):** use a private temporary directory. Generate URL-encoded bytes with an asserted final length; do not pad JSON or count unencoded characters. The following only prepares files:

```bash
umask 077
probe_dir=$(mktemp -d)
export PROBE_DIR="$probe_dir"
python3 - <<'PY'
import os
from pathlib import Path
from urllib.parse import urlencode
root = Path(os.environ['PROBE_DIR'])
for size in (65535, 65536, 65537):
    base = urlencode({'probe': '', 'padding': ''}).encode('ascii')
    body = base + b'x' * (size - len(base))
    assert len(body) == size
    (root / f'probe-{size}.form').write_bytes(body)
PY
wc -c "$probe_dir"/*.form
```

**Non-creating request-limit probes:** after live-test authorization, send each file without `action`, CSRF token or cookies. Do not follow redirects. This avoids create/vote attempts and their rate counters, but admissible requests can still initialize sessions and trigger due retention cleanup. Record this side effect; these are not wholly state-free requests.

```bash
for size in 65535 65536 65537; do
  curl --http1.1 --silent --show-error --max-time 30 \
    -H 'Content-Type: application/x-www-form-urlencoded' -H 'Expect:' \
    --data-binary "@$probe_dir/probe-$size.form" \
    -D "$probe_dir/headers-$size.txt" -o "$probe_dir/response-$size.html" \
    -w "$size bytes: HTTP %{http_code}, uploaded %{size_upload} bytes\n" \
    'https://noxpoll.at/'
done
```

65535 and 65536 must pass the size guard; without valid CSRF/action these probes normally render HTTP 200 with a validation error and create no poll. That is not functional poll-creation evidence. 65537 must return HTTP 413. Validate actual body length/Content-Length using a private request capture if needed; early upstream rejection can stop transmission before all bytes are uploaded.

**Valid functional boundary cases:** use a fresh cookie jar, GET the form, extract its actual hidden `csrf` value, and prepare `application/x-www-form-urlencoded` fields `csrf`, `action=create`, a test `title`, and `dates` containing a JSON array of 1–24 valid future dates. Add `padding=''`, encode using `urlencode`, append ASCII `x` padding to that final field and assert final byte length as above. Keep the CSRF value paired with its cookie jar. The following prepares all three functional bodies and sends only the two admissible cases; it creates two disposable polls and requires corresponding live-test authorization:

```bash
curl --silent --show-error --max-time 30 -c "$probe_dir/session.cookies" \
  -o "$probe_dir/form.html" 'https://noxpoll.at/'
python3 - <<'PY'
import json, os, re
from datetime import datetime, timedelta, timezone
from pathlib import Path
from urllib.parse import urlencode
root = Path(os.environ['PROBE_DIR'])
page = (root / 'form.html').read_text(encoding='utf-8')
csrf = re.search(r'name="csrf" value="([a-f0-9]+)"', page)
assert csrf, 'No CSRF field; stop and investigate the GET response'
date = (datetime.now(timezone.utc) + timedelta(days=7)).date().isoformat()
for size in (65535, 65536, 65537):
    fields = {'csrf': csrf[1], 'action': 'create', 'title': f'Size acceptance {size}',
              'dates': json.dumps([date]), 'padding': ''}
    base = urlencode(fields).encode('ascii')
    assert len(base) <= size
    body = base + b'x' * (size - len(base))
    assert len(body) == size
    (root / f'create-{size}.form').write_bytes(body)
PY
for size in 65535 65536; do
  curl --http1.1 --silent --show-error --max-time 30 \
    -b "$probe_dir/session.cookies" -c "$probe_dir/session.cookies" \
    -H 'Content-Type: application/x-www-form-urlencoded' -H 'Expect:' \
    --data-binary "@$probe_dir/create-$size.form" \
    -D "$probe_dir/create-headers-$size.txt" -o "$probe_dir/create-response-$size.html" \
    -w "$size bytes, valid create: HTTP %{http_code}\n" 'https://noxpoll.at/'
done
```

Expect HTTP **303**, a valid poll Location and exactly one created poll per request. Follow each Location separately with the same jar and verify stored title/dates and share links. Respect existing create quotas/rate limits; a 429, CSRF failure or invalid date is not successful boundary acceptance.

Send a 65537-byte valid-form body both with its existing session and without cookies: expect 413, no `Set-Cookie`, no poll/session/rate-limit/retention state changes. Verify via authorized private state observation, including a due cleanup case with isolated fixtures. Never alter live retention markers or unrelated records for a probe. If safe observation is unavailable, report state invariants unverified rather than infer them from HTTP alone. A later admissible request may perform due cleanup.

```bash
for mode in existing-session no-session; do
  cookie_args=()
  if [ "$mode" = existing-session ]; then
    cookie_args=(-b "$probe_dir/session.cookies")
  fi
  curl --http1.1 --silent --show-error --max-time 30 "${cookie_args[@]}" \
    -H 'Content-Type: application/x-www-form-urlencoded' -H 'Expect:' \
    --data-binary "@$probe_dir/create-65537.form" \
    -D "$probe_dir/rejected-$mode.txt" -o "$probe_dir/rejected-$mode.html" \
    -w "65537 bytes, $mode: HTTP %{http_code}\n" 'https://noxpoll.at/'
done
```

**Prove webserver enforcement separately:** retain effective Apache configuration / provider confirmation and server-side request evidence that an oversized body was rejected before PHP. The application-specific body `Payload Too Large: Request body exceeds 64 KiB limit.` identifies the PHP guard; it does not prove `LimitRequestBody` worked. Status/body style alone is insufficient proof of upstream enforcement.

For HTTP/1.1 chunked requests, omit Content-Length and let curl frame the same bodies:

```bash
for size in 65535 65536 65537; do
  curl --http1.1 --silent --show-error --max-time 30 \
    -H 'Content-Type: application/x-www-form-urlencoded' -H 'Expect:' \
    -H 'Transfer-Encoding: chunked' -H 'Content-Length:' \
    --data-binary "@$probe_dir/probe-$size.form" \
    -D "$probe_dir/chunked-headers-$size.txt" \
    -o "$probe_dir/chunked-response-$size.html" \
    -w "$size decoded bytes, chunked: HTTP %{http_code}\n" \
    'https://noxpoll.at/'
done
```

The sizes refer to decoded entity bytes, excluding chunk framing. Record whether upstream accepts chunked transfer and whether it buffers/reframes before PHP. PHP's Content-Length-only guard cannot independently cover a body reaching it without Content-Length. 65537 decoded bytes must be rejected by the webserver limit; accepted boundary bodies should reach normal validation if chunked transfer is supported. An upstream blanket rejection of chunked requests proves only that transport policy, not the size boundary. If layer attribution is unavailable, webserver acceptance remains pending even with a 413. Do not disable the PHP guard, change hosting configuration or add diagnostic runtime code to obtain evidence under this procedure.

### SEC-05 — Host validation, actual share origins and forwarded isolation

Application policy is exact `noxpoll.at` under non-CLI-server SAPIs; aliases, `www.noxpoll.at`, explicit production ports and missing/invalid Hosts are rejected. CLI-server development accepts only `localhost` or `127.0.0.1`, optionally with a port from 1 through 65535. This implemented policy is not final Product Owner acceptance of the production hostname policy and makes no staging-hostname decision.

After authorized deployment, GET the valid production origin, create a disposable poll, and inspect the actual participant and management share values on its created page. Expect exactly `https://noxpoll.at/p/<id>` and `https://noxpoll.at/p/<id>?manage=<token>`; management secrets must remain private. Repeat GET of that created-page URL with `X-Forwarded-Host: attacker.invalid`, `X-Forwarded-Proto: http` and `Forwarded: host=attacker.invalid;proto=http`. The exact share values must remain unchanged. Inspect real generated values, not just absence of the attacker's text on the start page. Local equivalents use exactly `http://localhost:<port>` or `http://127.0.0.1:<port>` according to the accepted Host; forwarded claims of HTTPS must not change them.

For forwarded-header cookie isolation, capture baseline `Set-Cookie` response headers without manipulated forwarded headers, then repeat the corresponding cookie-issuing requests with `X-Forwarded-Host: attacker.invalid`, `X-Forwarded-Proto: http` and `Forwarded: host=attacker.invalid;proto=http`, keeping the actual HTTPS origin and valid Host unchanged:

| Cookie | Required cookie-issuing request under manipulated forwarded headers |
| --- | --- |
| `PHPSESSID` | An admissible page request in a fresh session, without an existing session cookie, that actually issues `Set-Cookie: PHPSESSID=...`. Use a separate fresh session for the baseline. |
| `noxpoll_lang` | A request with an explicit `?lang=de` or `?lang=en` parameter that actually issues the language `Set-Cookie` header; use the same language parameter for the baseline. |
| `noxpoll_v_<poll-id>` | A successful authorized vote or vote edit on disposable test data, with valid CSRF and participant proof as applicable, that actually issues the participant-identity `Set-Cookie` header. Use the corresponding successful baseline operation and verify identity-preserving edits. |

Compare the attributes of each actual issued cookie with its baseline and the [SEC-01/02 policy](#sec-0102--complete-cookie-policy): Secure, HttpOnly, SameSite, Path, Domain/host-only scope and lifetime/expiry. Allow expected value changes and issuance-time shifts in expiry; forwarded headers must not alter policy. Existing browser cookie attributes alone are insufficient evidence, and a response without the respective `Set-Cookie` header does not verify that cookie's isolation. For the local HTTP equivalent, use forwarded claims of HTTPS and compare newly issued cookies with the local HTTP baseline; Secure must remain absent. These procedures require live-test authorization and were not executed in this correction.

Use the canonical HTTPS URL so DNS/TLS/SNI stay valid while testing HTTP Host separately:

```bash
curl --http1.1 --silent --show-error --max-time 30 \
  -H 'Host: attacker.invalid' -D - 'https://noxpoll.at/'
curl --http1.1 --silent --show-error --max-time 30 \
  -H 'Host: www.noxpoll.at' -D - 'https://noxpoll.at/'
curl --http1.1 --silent --show-error --max-time 30 \
  -H 'Host: noxpoll.at:443' -D - 'https://noxpoll.at/'
```

If a request reaches NoxPoll, expect HTTP 400 with `Bad Request: Invalid Host header.` before sessions, cleanup or mutations. Confirm no cookie or relevant state changes using authorized observation. Also verify missing/empty Host and invalid ports where the upstream permits such requests to reach PHP. HTTP/1.1 may reject missing Host upstream; use an appropriate raw client or HTTP/1.0 for layer-specific investigation without treating upstream behavior as PHP evidence.

A different virtual host, upstream 400/403/421, redirect, DNS failure or TLS failure does not demonstrate application Host rejection. Calling `https://www.noxpoll.at/` tests separate DNS/certificate/virtual-host behavior; do not expect PHP 400 merely because DNS resolves. Do not bypass certificate validation. Record upstream isolation separately and keep application acceptance pending if PHP was not reached. Valid forwarded headers must never rescue an invalid Host.

### Full-cycle acceptance and rollback gates

With authorized disposable fixtures, verify create, vote, identity-preserving edit, close/reopen and explicitly confirmed host deletion. Verify unexpired records survive cleanup; follow [NP-005](BACKLOG.md) for backup/restore acceptance rather than assuming active-data deletion changes backups.

If any check fails, report exact request, observed layer and failure to the Product Owner, preserving private evidence. Investigate within authorized scope and record unresolved acceptance. A revert requires separate review and **explicit Product Owner authorization for rollback, merge and deployment** before any action; a runtime merge can trigger deployment. Never reset/delete actual poll data. Redeploy only after the proposed correction and delivery are authorized. All release decisions remain subject to [MVP_001.md](MVP_001.md) and [TECHNICAL_DEBT.md](TECHNICAL_DEBT.md).
