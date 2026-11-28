# Technical Debt and Release Blockers

**Status:** POC-001 snapshot, 2026-11-19. All listed items are **open** unless explicitly marked resolved in a later reviewed change.

This register captures technical and operational risk without turning deferred product features into defects. A new increment must review affected entries and update status in the same reviewed change.

## Release blockers (must resolve before unrestricted public hosting)

| ID | Area | Risk / observed limitation | Required decision or mitigation |
| --- | --- | --- | --- |
| TD-001 | Abuse prevention | Anyone can create polls and submit votes. MVP-001C.1 adds provisional server-enforced limits of 200 stored polls, 100 participants per poll and 16 MiB active JSON storage. MVP-001C.2 adds provisional IP-based fixed-window rate limits for create and vote attempts. These measures do not provide bot or DDoS protection, cannot distinguish clients behind shared IPs, and do not guarantee target-host capacity. | Verify the rate limits and quotas on the target host, decide on further abuse mitigation proportionate to the pilot, and confirm before public access. |
| TD-002 | Data lifecycle and privacy | New polls carry a server-controlled `anonymous_v1` policy: open polls expire after 180 days from creation and closed polls after 30 days from closure. Expired polls are hidden and reject mutations; traffic-triggered daily cleanup removes eligible expired records from active JSON storage, not necessarily at midnight. Legacy and unknown-policy records remain protected; incomplete or inconsistent metadata is retained. Host and cleanup deletion do not remove backups. The named results matrix intentionally exposes names and per-date availability to anyone with the participant link, which can be forwarded. A concise DE/EN FAQ and About page explain retention and visibility, but are not a complete privacy policy or legal notice. | Finalize legacy-record treatment and maintenance operations; verify target-host capability, backup lifecycle, data minimization, complete privacy/legal information and disclosure requirements. |
| TD-003 | Storage durability | **Partially mitigated in POC-001R:** all cooperative readers/writers lock a stable separate `.lock` file, and updates write to a temporary file before rename. Corruption is rejected rather than reset. MVP-001C.1 rejects create/vote snapshots above the provisional 16 MiB active-storage limit before replacement. Still no backup/restore, and crash/power-loss guarantees or rename behavior have not been validated on Windows/All-Inkl. | Verify atomic replacement and the provisional capacity on target hosting, verify concurrency on Windows/All-Inkl and high-load behavior, and provide backup/restore before public deployment. |
| TD-004 | Authorization and recovery | Host power is a bearer token in a URL; no rotation or recovery. A per-browser vote cookie can be lost; other browsers can submit duplicates. | Define secure owner/participant identity, revocation, recovery and duplicate/multi-device policy. |
| TD-005 | Secrets and deployment | **MVP-001F partially resolved:** session and participant-identity cookies now enforce Secure/HttpOnly attributes using a trusted HTTPS-detection helper (is_https()). Language-preference cookie hardened with HttpOnly and Secure. Shared helper used consistently for all cookie operations and absolute URL construction, without trust in arbitrary forwarded headers. Local HTTP development (PHP CLI-server) remains functional for testing. **Still open:** target-host verification of HTTPS/HSTS/CSP/referrer delivery, host validation under reverse proxy and staging hostname policy. See [Deployment.md](DEPLOYMENT.md) target-host acceptance. | (1) Verify PHPSESSID Secure flag enforcement on target host HTTPS. (2) Verify LimitRequestBody and host validation on All-Inkl Apache. (3) Decide staging hostname policy (staging.noxpoll.at or other). |
| TD-006 | Poll and vote business rules | Explicit per-poll deletion, `anonymous_v1` expiry enforcement and traffic-triggered physical cleanup are implemented. Cleanup runs on a later ordinary HTTP request after the UTC daily marker is due, not at a guaranteed midnight; it does not delete backups. Missing/unknown policies are never automatically expired. Late/duplicate changes, edit-after-modification policy and remaining date/time-zone semantics remain unspecified. | Verify cleanup on target hosting and resolve backup retention; complete remaining business rules and verify with tests before release. |
| TD-007 | Security assurance | **MVP-001F partially resolved:** Added focused security hardening for scheduling MVP: session and participant-identity cookie Secure/HttpOnly enforcement with shared HTTPS-detection helper (SEC-01/02); request-body size limit to 65536 bytes via Apache LimitRequestBody and PHP Content-Length validation, returning HTTP 413 for oversized requests (SEC-03); host validation with early HTTP 400 rejection for unexpected Host values, trusted HTTPS distinction via PHP_SAPI, canonical production origin (noxpoll.at), no silent fallback, no trust in X-Forwarded-* headers (SEC-05). Comprehensive automated regression coverage: boundary tests (65535/65536/65537 bytes), host validation (local vs. production), cookie persistence, forwarded-header rejection, existing CSRF and voting/editing/management flows. **Still open:** target-host verification of Apache directive enforcement, PHPSESSID Secure flag behavior, provider-internal logging, formal threat model and penetration testing for expanded feature set. Future image/file uploads require explicit review of formats, validation, storage, quotas, retention, privacy and abuse mitigation. See [Deployment.md](DEPLOYMENT.md) target-host acceptance. | (1) Verify .htaccess LimitRequestBody enforcement on All-Inkl with requests at boundary sizes. (2) Verify host validation rejection of spoofed Host values. (3) Conduct target-host acceptance of all four findings. (4) Document future-upload constraints. |

## Quality gaps (not hidden as completed testing)

| ID | Gap | Next step |
| --- | --- | --- |
| TD-008 | A Linux test now runs 20 independent PHP writer processes with isolated data; all 20 records survive. **Still open:** target-hosting concurrency, simultaneous HTTP requests, lock failure behavior under load and backup/recovery. | Verify real concurrent requests on Windows/All-Inkl and transactional behavior on the final storage backend. |
| TD-009 | No automated browser UI/accessibility suite or independent mobile acceptance. The results matrix has semantic headers, text labels and a keyboard-focusable horizontal scroll region, but these have not had real-browser accessibility/mobile acceptance. | Add or perform keyboard, responsive matrix scrolling, theme, DE/EN and date-picker browser checks. |
| TD-010 | PHP handlers, translations and HTML share one large `public/index.php` file. | Split only when a concrete change justifies a small, test-backed extraction. |
| TD-011 | Calendar dates are local browser days, but the server currently compares with the UTC calendar day; day-boundary differences are possible. Invalid/missing/past dates now have HTTP regression coverage, but no approved global timezone policy. | Decide whether a date means the poll owner's, participant's or explicit poll timezone's calendar date; then implement and test midnight boundaries. |
| TD-012 | An FTPS GitHub Actions pipeline with tests, runtime-only `main` triggers, package allowlisting and a disabled-by-default gate. **2026-11-25 (owner-reported):** enabled by the owner for an experimental POC deployment of `00ab168` to All-Inkl; the first run needed a manually created empty state file (empirical workaround, root cause unproven); a repeat run was a no-op that preserved `var/`; workflow #13 (PR #17 merge `a711153`) completed the first incremental deployment, replacing exactly the two changed runtime files with zero deletions while existing poll data stayed intact. **Not approved for MVP release.** | Keep the state-file workaround documented, observe further incremental deployments, and complete MVP-001 release gates before any release approval. |
| TD-013 | GitHub Actions warned (2026-11-25) that `actions/checkout@v4` and `SamKirkland/FTP-Deploy-Action@v4.3.5` target Node.js 20 and were forced to run on Node.js 24. Deployment succeeded despite the warning. | Assess future compatibility and supported upgrade options in a separate, reviewed change; do not change versions without testing the FTPS path. |

## Already reduced during the initial import

- **TD-R01 — Destructive smoke test:** The original `tests/smoke.py` deleted `var/polls.json` on entry and exit. It now uses a dedicated temporary data path; existing developer poll data is not touched.
- **TD-R02 — Validation at mutation boundary:** `record_vote()` now validates the complete answer set while holding the storage lock, rather than relying solely on earlier HTTP-layer validation. It also checks the closed state under the same lock.
- **TD-R03 — Fixed test port:** Smoke test now obtains an available local port rather than always using a hardcoded one (there remains a narrow bind-time race).

These are verified *local* reductions, not evidence of production readiness.


## POC-001R review changes (2026-11-19)

- Stable sidecar lock and temporary-file rename replace in-place truncation; complete data remains intact if a callback fails. The prior storage-format schema stays unchanged.
- Exact server-side response-key validation rejects missing, extra or substituted dates, even with the same number of answers.
- New isolated `tests/store.php` covers data preservation, corruption refusal, voting boundaries, owner token checks, and close/reopen; HTTP smoke additionally checks invalid date inputs.
- **Still open:** TD-003 durability/backup and target-platform verification, TD-008 concurrent integration, TD-011 calendar timezone policy, and all other release blockers above. Do not treat this reduction as public deployment approval.

## POC-001R hardening follow-up (2026-11-19)

- Extracted atomic snapshot replacement into `write_poll_file()` with an optional replacement callback used only to inject deterministic failures in tests.
- A denied or throwing replacement preserves the previous data snapshot and cleans up the temporary file in the local Linux test; **disk-full, interrupted write, crash durability and Windows rename behavior remain unverified** (TD-003).
- `tests/test_parallel_writes.py` uses 20 independent PHP writer processes against one isolated temporary data file. It passed locally on Linux; it is not evidence for production traffic behavior or Windows/All-Inkl file semantics (TD-008).
- The test filename avoids shadowing Python's `concurrent` standard library package. No data schema or UI changes were introduced.

## Windows integration finding (2026-11-19)

- **WIN-001 — Path spelling mismatch:** Real Windows PHP 8.4 test failed before its first write because `dirname($temp) !== $directory` compared different separators. The fix canonicalizes directory paths with `realpath()` before equality checks, retaining the same-directory safety invariant. An isolated regression re-writes an existing snapshot through a slash-normalized path. **Resolved for this specific test:** the Product Owner's Windows PHP 8.4 rerun of `php tests/store.php` passed, with screenshot evidence; the 20-process `python tests/test_parallel_writes.py` test was also reported passed. This is not All-Inkl or production readiness evidence.
- TD-003 and TD-008 remain open for real hosting, HTTP-load semantics, backup/recovery, power-loss failure and differences between target filesystems. The reported Windows test success reduces, but does not eliminate, storage portability concerns. This fix neither changes the JSON schema nor authorizes deployment.

## Branding integration follow-up (2026-11-20)

- **BRAND-POC-001 — Resolved by MVP-001B branding slices:** The experimental PHP UI and internal browser/storage identifiers now use NoxPoll naming. The Product Owner confirmed there is no production legacy data to preserve, so no compatibility migration or old-key fallback is required before the first public release. This resolution does not authorize deployment or relax the other release blockers.

## MVP-001D results matrix (2026-11-21)

- The participant-link page now shows the same named participant-by-date matrix and aggregate counts to hosts and other link holders, including after closure. A concise DE/EN disclosure appears before the voting form and explains that names and answers are visible to anyone with the participant link, which can be forwarded.
- This is intentional personal-data exposure by possession of a shareable link, not authentication or confidentiality. The DE/EN retention FAQ and notices provide concise user-facing retention/deletion information, but do not resolve TD-002: full privacy information and backup lifecycle remain release blockers.
- The matrix uses semantic table headers, textual answer labels and a focusable horizontal scroll area. Real-browser keyboard/mobile/theme acceptance remains open under TD-009.

## URL-001 short poll links (2026-11-21)

- Poll IDs now use eight cryptographically random Base64url characters (48 bits). ID collision checks and insertion happen inside the existing exclusive storage lock; the 48-character management token is unchanged.
- The PHP development router and Apache rewrite configuration map `/p/<id>` to the existing PHP entry point while retaining applicable query parameters. IDs are identifiers, not authorization secrets; host authorization continues to depend on the separate management token.
- No production legacy polls exist, so old poll IDs and historical `/?poll=...` URLs are not migrated or supported. Local routing tests are added; actual Apache/module and target-host behavior remains to be verified under TD-005.

## MVP-001E.1 active poll deletion

- The host can explicitly confirm deletion through a CSRF-protected POST. Storage rechecks the management-token hash while holding the existing exclusive lock, then removes only the requested poll and its responses through the atomic snapshot replacement.
- This removes the active JSON record only. Backup copies remain unresolved under TD-002 and NP-005; traffic-triggered physical expiry cleanup is implemented in MVP-001E.2B.1 and does not remove backups. Expiry enforcement does not authorize deployment.

## MVP-001E.2A retention core

- New anonymous polls are assigned `anonymous_v1`, with logical expiry at 180 days open / 30 days after closure. Expired polls are hidden and mutations rejected; a host may explicitly delete one through the protected management flow.
- MVP-001E.2B.1 implements a daily, ordinary-HTTP-traffic-triggered purge from active JSON storage. It runs on the first request after a UTC day is due, not at a guaranteed midnight time, and only deletes expired records with valid, complete, consistent `anonymous_v1` metadata. Legacy, malformed, incomplete and unknown-policy records remain protected. Cleanup and normal writes share the existing exclusive storage lock and atomic snapshot replacement. Automatic cleanup failures are logged server-side and do not block otherwise functional HTTP requests; later requests can retry.
- The Product Owner reports successful execution of the complete Windows `tests/run-all.cmd` suite (`ALL TESTS PASSED`) on 2026-11-23 after the final MVP-001E.2B.2 smoke-test correction. PHP was unavailable in the agent environment, so the suite was not independently run here. Physical backup retention/deletion remains unresolved, and the future shared All-Inkl Cron maintenance job is deferred. Target-host, browser/accessibility and production acceptance remain outstanding.

## MVP-001E.2B.2 retention information UI

- Added DE/EN FAQ and About pages, footer navigation, a concise retention note near poll creation and an accessible poll-page link to the FAQ. Informational URLs omit management and voter secrets; language switching retains the selected information page.
- The FAQ distinguishes immediate logical expiry from later traffic-triggered active-storage cleanup and states the backup limitation. The content is not a complete privacy policy or legal notice. Impressum, backup lifecycle, hosting, real-browser accessibility and production acceptance remain open. No production-readiness claim is implied.

## MVP-001C.1 server-side capacity limits

- Enforces provisional limits of 200 stored polls, 100 participants per poll and 16 MiB for the serialized active JSON snapshot. Creation and voting are checked under the existing exclusive storage lock; rejected writes do not replace the prior snapshot. Existing participants with valid proof can update at the participant cap. Deletion, cleanup and close/reopen do not use the capacity rejection path.
- These capacity limits are not rate limiting or bot/abuse mitigation. Backup recovery, complete privacy/legal information, target hosting and production acceptance remain open; MVP-001 is not approved for public use.
- The Product Owner reports `ALL TESTS PASSED` for the complete Windows `tests/run-all.cmd` suite on 2026-11-23 after this slice. PHP was unavailable in the agent environment, so the result was not independently repeated here.

## MVP-001C.2 server-side rate limiting

- CSRF-valid `create` and `vote` POST attempts are counted per client in fixed windows: 6 create attempts per 60 minutes and 150 vote attempts, including edits and invalid submissions, per 10 minutes. Exceeding a limit returns HTTP 429 with `Retry-After` and a localized message; blocked attempts do not extend the window or change poll data. GET pages, close/reopen, deletion and retention cleanup are not rate-limited.
- Clients are identified only by `REMOTE_ADDR`; forwarding headers are ignored because no trusted proxy is configured. IPv4-mapped addresses count as IPv4 and IPv6 clients are grouped by /64. Users behind one NAT/shared IP share the limits, and attackers with many addresses can evade them. This is a proportional MVP mitigation, not comprehensive DDoS or bot protection.
- State is kept beside the poll data in `<data>.ratelimit.json` (never in `polls.json`, outside the web root and deployment package), under its own exclusive lock with atomic replacement. Entries store only an HMAC-SHA256 of action and client identity with a private persistent key (`<data>.ratelimit.key`), the action, window end and count; no raw IP addresses. Expired entries stop affecting enforcement at their deadline but are physically removed only on a later limiter access; without subsequent create/vote requests they can remain stored longer. The private HMAC key also persists. At most 5,000 entries are kept by evicting the entry whose window ends first; an address flood can therefore evict active counters. Complete privacy disclosure and backup retention/deletion remain outstanding.
- Corrupt, inaccessible or unwritable limiter state, or a missing key with existing state, fails closed for create/vote with a generic HTTP 503 and a server log entry; state is not reset automatically. A key is initialized only when both key and state are absent; restoring the original valid key makes the original counters effective again. Backup recovery, complete privacy/legal information, target hosting, security and production acceptance remain open; MVP-001 is not approved for public use.
- On 2026-11-24 the agent ran the complete Windows `tests/run-all.cmd` suite for this slice with PHP 8.4.27: `ALL TESTS PASSED`. Confirmation by the Product Owner is pending. `tests/test_deploy_package.py` could not run locally because no WSL Linux distribution provides `bash`; it remains covered by CI.

## POC live deployment evidence (2026-11-25)

Owner-reported evidence for commit `00ab168` on `https://noxpoll.at/`; details in [DEPLOYMENT.md](DEPLOYMENT.md#deployment-evidence-2026-11-25) and NP-005/NP-008 in [BACKLOG.md](BACKLOG.md). No register entry is resolved by this evidence:

- **TD-003 / TD-008:** live poll creation and persistence work; a no-op redeployment and an incremental redeployment (workflow #13) preserved `var/`; a manual download/rename/re-upload drill restored a test poll. Target-host `flock`/`rename`/`fsync` semantics, concurrent HTTP requests, All-Inkl snapshot restore and post-restore authorization/voting/cleanup remain unverified.
- **TD-005 / TD-007:** HTTPS is reachable and six targeted `src/`, `var/` and state-file URLs return 404. HTTP→HTTPS enforcement, HSTS, cookie `Secure` behaviour, PHP `display_errors`/logging, permissions and a broader security review remain open.
- **TD-009:** desktop light/dark functional acceptance passed; mobile, keyboard/accessibility and full DE/EN acceptance remain open.
- **TD-012 / TD-013:** see the table above.
- Live findings NP-011 to NP-013 (plural form, English closed-poll error in German UI, stale save confirmation) were UX/localization defects tracked in the backlog, not technical debt; they were fixed, deployed (workflow #13) and owner-accepted on 2026-11-25.

## Rules

1. Every implementation increment must identify whether it introduces, removes or changes debt.
2. Prefer removing debt in scope rather than merely documenting it.
3. Carry relevant debt and documentation updates in the **same reviewed change** as the implementation.
4. No unresolved release blocker may be implicitly accepted by a successful syntax test or demonstration.
5. This register does not authorize scope expansion, deployment or architectural changes.
