# Technical Debt and Release Blockers

**Status:** Updated 2026-12-08 after public-pilot concept review; see current disposition below. The reviewed package is integrated, deployed and accepted with explicit PO exceptions; formally PO-closed on 2026-11-30 with the documented residual risks and evidence limitations. Existing TD-001 to TD-013 remain open for their broader release/quality scope. The accepted limitations below no longer block this package closure, but unknown behavior is not relabeled verified. No general MVP release is approved; historical evidence remains dated.

This register captures technical and operational risk without turning deferred product features into defects. A new increment must review affected entries and update status in the same reviewed change.

## 2026-12-28 UI redesign

Released to production on 2026-12-28; the rows below keep their history.

- **TD-002:** DE/EN imprint and privacy pages use the shared `kontakt@rbsnet.at` contact address on production. Since 2026-12-29 the pages name the legal basis of every processing, and a data-processing agreement with ALL-INKL is in place (confirmed by the Product Owner). ALL-INKL states that web space backups are at most about four weeks old; the privacy page says so. Not covered or unverified: PHP error-log location and retention, host-internal logs, whether the backups cover `var/`, the staging site (its session cookie is named differently from the one in the privacy text) and self-service deletion of one's own answer. The Product Owner accepts smaller gaps for now (BACKLOG NP-003a).
- **TD-009:** two browser checks (`tests/menu_browser.mjs`, `tests/language_browser.mjs`) exist but are not part of CI and are no accessibility suite. Real devices, touch, screen readers, Firefox and Safari are unverified for the new pages.
- **TD-011:** implemented on `feature/ui-redesign` (2026-12-28): no past dates, measured by the creator's device date within one day of the server's UTC date, UTC otherwise; the error is localized. Boundaries are covered by `tests/store.php` and `tests/smoke.py`. Accepted by design: a crafted request can offer yesterday's UTC date. Not verified on the target host.
- **TD-014 (new, maintenance):** the ranking rule exists twice, in `src/store.php` and `public/assets/rank.js`; `tests/test_ranking.py` guards agreement. Change both together.
- **Review:** an independent review of the redesign (HEAD `e6c8754`) led to seven corrections (comment notice, ranking with open answers, legal links without JavaScript, two focus issues, open answers in the result summary, language cookie disclosure). An independent re-review of the corrections found one defect in the result summary, now fixed; that fix passed a further independent check. CI and the target host are unverified.

## 2026-12-08 pilot review disposition

General gates remain open, not silently waived. STORAGE-001/CAPACITY-001 (BACKLOG.md) will assess TD-001/003/008 and relevant backup/security obligations against actual pilot use and selected storage. Existing JSON-specific tests remain applicable to the current implementation; if architecture changes, verify equivalent integrity, concurrency, recovery, authorization and privacy behavior on the selected backend rather than preserving obsolete mechanisms. TD-002/005/007 retain applicable legal, retention, logging and isolation questions; no reopening of accepted MVP-001F package absent changed controls or evidence. TD-011 has a confirmed product decision, not a verified fix. TD-009 remains a release gate on the intended pilot UI. No new infrastructure investigation, load test or production probe authorized by this record.

## Release blockers (must resolve before unrestricted public hosting)

| ID | Area | Risk / observed limitation | Required decision or mitigation |
| --- | --- | --- | --- |
| TD-001 | Abuse prevention | Anyone can create polls and submit votes. MVP-001C.1 adds provisional server-enforced limits of 200 stored polls (2,000 since NP-230), 100 participants per poll and 16 MiB active JSON storage. MVP-001C.2 adds provisional IP-based fixed-window rate limits for create and vote attempts. These measures do not provide bot or DDoS protection, cannot distinguish clients behind shared IPs, and do not guarantee target-host capacity. | Verify the rate limits and quotas on the target host, decide on further abuse mitigation proportionate to the pilot, and confirm before public access. |
| TD-002 | Data lifecycle and privacy | New polls carry a server-controlled `anonymous_v1` policy: open polls expire after 180 days from creation and closed polls after 30 days from closure. Expired polls are hidden and reject mutations; traffic-triggered daily cleanup removes eligible expired records from active JSON storage, not necessarily at midnight. Legacy and unknown-policy records remain protected; incomplete or inconsistent metadata is retained. Host and cleanup deletion do not remove backups. The named results matrix intentionally exposes names and per-date availability to anyone with the participant link, which can be forwarded. A concise DE/EN FAQ and About page explain retention and visibility, but are not a complete privacy policy or legal notice. | Finalize legacy-record treatment and maintenance operations; verify target-host capability, backup lifecycle, data minimization, complete privacy/legal information and disclosure requirements. |
| TD-003 | Storage durability | **Partially mitigated:** cooperative readers/writers use a stable separate lock and temporary-file atomic replacement; corruption is rejected rather than reset. MVP-001C.1 rejects create/vote snapshots above 16 MiB. Local storage/concurrency checks passed at the [DEVENV-001 checkpoint](PROJECT_STATUS.md#devenv-001-and-mvp-001f-local-verification); the limited manual hosting restore drill passed ([NP-005](BACKLOG.md)). Broader backup lifecycle, crash/power-loss guarantees and target-host concurrent replacement remain unverified. | Verify [target-host `flock`, `rename` and `fsync` semantics](DEPLOYMENT.md#confirmed-hosting-evidence-and-outstanding-acceptance), capacity and concurrent HTTP behavior; complete backup coverage, retention and recovery acceptance. Historical Windows portability evidence remains limited; Windows is no longer the current development target. |
| TD-004 | Authorization and recovery | Host power is a bearer token in a URL; no rotation or recovery. A per-browser vote cookie can be lost; other browsers can submit duplicates. | Define secure owner/participant identity, revocation, recovery and duplicate/multi-device policy. |
| TD-005 | Secrets and deployment | **MVP-001F delivered and target-host accepted:** issued HTTPS cookies/session behavior and exact share/forwarded isolation passed ([evidence](DEPLOYMENT.md#target-host-acceptance--mvp-001f-security-hardening-sec-01020305)). The PO accepts observed invalid-Host infrastructure redirection and default-port normalization as [scoped residual risks](#mvp-001f-accepted-residual-risks-2026-11-30), without claiming exact layer attribution. Targeted private-resource isolation and restrictive permissions are confirmed; PHP display/logging flags are confirmed and `open_basedir` is confirmed not configured ([diagnostics](DEPLOYMENT.md#confirmed-hosting-evidence-and-outstanding-acceptance)). Alternative hosting-isolation mechanisms/effectiveness, account confinement/ownership and the actual PHP error-log destination/contents/retention remain unverified. | Retain broader blocker. Reassess hosting-isolation and Host residual risks before public release. Complete the [outstanding PHP error-log destination/contents/retention and FTPS jail/file-ownership checks](DEPLOYMENT.md#confirmed-hosting-evidence-and-outstanding-acceptance). Staging uses an isolated configuration for `np.rbsnet.at` and synthetic data. The [STG-07 synthetic check](DEPLOYMENT.md#staging-001--target-host-verification-2026-12-23) passed in both directions between NoxPoll and EasyTimer staging. Production FTP confinement and broader hosting and logging evidence retain their own verification scope. |
| TD-006 | Poll and vote business rules | Explicit per-poll deletion, `anonymous_v1` expiry enforcement and traffic-triggered physical cleanup are implemented. Cleanup runs on a later ordinary HTTP request after the UTC daily marker is due, not at a guaranteed midnight; it does not delete backups. Missing/unknown policies are never automatically expired. Late/duplicate changes, edit-after-modification policy and remaining date/time-zone semantics remain unspecified. | Verify cleanup on target hosting and resolve backup retention; complete remaining business rules and verify with tests before release. |
| TD-007 | Security assurance | **MVP-001F focused acceptance completed with PO exceptions:** cookie, strict-session, origin/forwarded and functional Content-Length/chunked boundaries passed ([evidence](DEPLOYMENT.md#target-host-acceptance--mvp-001f-security-hardening-sec-01020305)). Exact rejecting/buffering layer and private-state invariants remain unverified and explicitly accepted for this scheduling package. Configurable KAS access logs/statistics are disabled; provider-internal logging behavior/retention and broader threat assurance remain unknown. | Retain broader blocker. Preserve [accepted residual risks](#mvp-001f-accepted-residual-risks-2026-11-30); reassess provider-internal logging before public release, distinct from PHP error logging. Live rate limiting/capacity and target-host concurrency remain open. No infrastructure investigation/provider request now. Future image/file uploads require a separately approved size/format/storage/quota/retention/privacy/abuse policy; the scheduling 64 KiB limit does not prescribe it. |

## Quality gaps (not hidden as completed testing)

| ID | Gap | Next step |
| --- | --- | --- |
| TD-008 | Local Linux/WSL storage and 20-process checks passed at the [migration checkpoint](PROJECT_STATUS.md#devenv-001-and-mvp-001f-local-verification). This does not establish target-host concurrency, simultaneous HTTP requests, lock behavior under load or recovery. | Verify concurrent requests and transactional file behavior on actual All-Inkl hosting. Preserve historical Windows findings without making Windows portability a current development prerequisite. |
| TD-009 | No automated browser UI/accessibility suite or independent mobile acceptance. The results matrix has semantic headers, text labels and a keyboard-focusable horizontal scroll region, but these have not had real-browser accessibility/mobile acceptance. | Add or perform keyboard, responsive matrix scrolling, theme, DE/EN and date-picker browser checks. |
| TD-010 | PHP handlers, translations and HTML share one large `public/index.php` file. | Split only when a concrete change justifies a small, test-backed extraction. |
| TD-011 | Deployed builds compare scheduling dates with the UTC day, so day-boundary differences are possible there. `feature/ui-redesign` uses the creator's device date (see the 2026-12-28 note above). | Verify after release; time slots will need explicit time zone semantics (NP-218). |
| TD-012 | **MVP-001F deployment verified (2026-11-29):** mandatory CI, package allowlisting and strict non-destructive FTPS passed; [DEPLOYMENT.md](DEPLOYMENT.md#mvp-001f-deployment-evidence-2026-11-29) owns current run/revision evidence. An FTPS GitHub Actions pipeline with tests, runtime-only `main` triggers, package allowlisting and a disabled-by-default gate. **2026-11-25 (owner-reported):** enabled by the owner for an experimental POC deployment of `00ab168` to All-Inkl; the first run needed a manually created empty state file (empirical workaround, root cause unproven); a repeat run was a no-op that preserved `var/`; workflow #13 (PR #17 merge `a711153`) completed the first incremental deployment, replacing exactly the two changed runtime files with zero deletions while existing poll data stayed intact. **Not approved for MVP release.** | Keep the historical state-file workaround documented and maintain deployment/package safeguards; no additional deployment is needed for MVP-001F closure. Complete general MVP-001 release gates before release approval. |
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

- Enforces provisional limits of 200 stored polls (2,000 since [NP-230](PROJECT_STATUS.md#poll-capacity-np-230--2027-01-02)), 100 participants per poll and 16 MiB for the serialized active JSON snapshot. Creation and voting are checked under the existing exclusive storage lock; rejected writes do not replace the prior snapshot. Existing participants with valid proof can update at the participant cap. Deletion, cleanup and close/reopen do not use the capacity rejection path.
- These capacity limits are not rate limiting or bot/abuse mitigation. Backup recovery, complete privacy/legal information, target hosting and production acceptance remain open; MVP-001 is not approved for public use.
- The Product Owner reports `ALL TESTS PASSED` for the complete Windows `tests/run-all.cmd` suite on 2026-11-23 after this slice. PHP was unavailable in the agent environment, so the result was not independently repeated here.

## MVP-001C.2 server-side rate limiting

- CSRF-valid `create` and `vote` POST attempts are counted per client in fixed windows: 6 create attempts per 60 minutes and 150 vote attempts, including edits and invalid submissions, per 10 minutes. Exceeding a limit returns HTTP 429 with `Retry-After` and a localized message; blocked attempts do not extend the window or change poll data. GET pages, close/reopen, deletion and retention cleanup are not rate-limited.
- Clients are identified only by `REMOTE_ADDR`; forwarding headers are ignored because no trusted proxy is configured. IPv4-mapped addresses count as IPv4 and IPv6 clients are grouped by /64. Users behind one NAT/shared IP share the limits, and attackers with many addresses can evade them. This is a proportional MVP mitigation, not comprehensive DDoS or bot protection.
- State is kept beside the poll data in `<data>.ratelimit.json` (never in `polls.json`, outside the web root and deployment package), under its own exclusive lock with atomic replacement. Entries store only an HMAC-SHA256 of action and client identity with a private persistent key (`<data>.ratelimit.key`), the action, window end and count; no raw IP addresses. Expired entries stop affecting enforcement at their deadline but are physically removed only on a later limiter access; without subsequent create/vote requests they can remain stored longer. The private HMAC key also persists. At most 5,000 entries are kept by evicting the entry whose window ends first; an address flood can therefore evict active counters. Complete privacy disclosure and backup retention/deletion remain outstanding.
- Corrupt, inaccessible or unwritable limiter state, or a missing key with existing state, fails closed for create/vote with a generic HTTP 503 and a server log entry; state is not reset automatically. A key is initialized only when both key and state are absent; restoring the original valid key makes the original counters effective again. Backup recovery, complete privacy/legal information, target hosting, security and production acceptance remain open; MVP-001 is not approved for public use.
- On 2026-11-24 the agent ran the complete Windows `tests/run-all.cmd` suite for this slice with PHP 8.4.27: `ALL TESTS PASSED`. Confirmation by the Product Owner is pending. `tests/test_deploy_package.py` could not run locally because no WSL Linux distribution provides `bash`; it remains covered by CI.

## Hosting evidence reconciliation (2026-11-30)

The authoritative [hosting/deployment and acceptance evidence](DEPLOYMENT.md#confirmed-hosting-evidence-and-outstanding-acceptance) distinguishes historical PO confirmations, verified deployment/HTTP results and accepted limitations. This consolidation performed no new live checks. Existing broad debt entries stay open; scoped MVP-001F acceptance is no longer pending.

- **TD-003 / TD-008:** deployment preserved active data and a limited manual restore drill passed. Broader backup lifecycle, snapshot restore, post-restore authorization/voting/cleanup and target-host concurrency remain open; [NP-005](BACKLOG.md) owns detailed recovery evidence.
- **TD-005 / TD-007:** post-hardening cookie/session/origin and functional body-limit acceptance now supersede older pending wording; Host deviations and state/layer limitations are explicitly accepted below. Alternative hosting-isolation mechanisms/effectiveness (`open_basedir` is confirmed not configured) and provider-internal logging remain questions for reassessment before public release. No further provider request or infrastructure investigation now.
- **TD-001:** live rate limiting and target-host capacity/concurrency remain outstanding despite successful local regression.
- **TD-009:** historical desktop light/dark functional acceptance passed; mobile, keyboard/accessibility and full DE/EN acceptance remain open.
- **TD-012 / TD-013:** FTPS evidence and the action-runtime warning remain as recorded above.
- NP-011 to NP-013 were fixed, deployed and PO-accepted on 2026-11-25; their UX/localization history remains in [BACKLOG.md](BACKLOG.md).

DEVENV-001 is completed; the previous Windows PHP verification exception is no longer needed. The current local verification record is [PROJECT_STATUS.md](PROJECT_STATUS.md#devenv-001-and-mvp-001f-local-verification). Historical Windows evidence above is preserved and does not claim portability defects were repaired by the migration. MVP-001F implementation, review, integration/deployment and scoped target-host acceptance are consolidated in [PROJECT_STATUS.md](PROJECT_STATUS.md#mvp-001f-final-acceptance-consolidation-2026-11-30); the PO formally closed MVP-001F on 2026-11-30 with the documented residual risks and evidence limitations.

## MVP-001F accepted residual risks (2026-11-30)

The PO explicitly accepts the following for the **current scheduling MVP**. [DEPLOYMENT.md](DEPLOYMENT.md#target-host-acceptance--mvp-001f-security-hardening-sec-01020305) owns exact requests/results and cleanup evidence; this register owns the decisions and risks. These scoped exceptions remove package-closure blockers without approving a general MVP release.

- **Invalid-Host infrastructure redirect (TD-005 / TD-007): accepted residual risk.** A manipulated Host is reflected into an HTTP redirect destination; no NoxPoll form/cookie was observed. This is undesirable redirect/downgrade behavior for manipulated requests, not demonstrated compromise of ordinary canonical HTTPS traffic. The responsible infrastructure component and PHP reachability are not independently established. Remaining invalid/missing-Host variants were not run.
- **Explicit default HTTPS port behavior (TD-005): accepted deviation.** The PO accepts `noxpoll.at:443` acceptance as default-port normalization. The normalization mechanism/PHP-received Host was not independently observed; no runtime policy change or new hostname/staging policy is implied.
- **Functional request-body limits (TD-007): accepted evidence boundary.** Exact Content-Length and decoded chunked boundaries passed. This suffices for package acceptance without proving Apache enforcement, rejection-before-PHP or upstream buffering/reframing. No guard was disabled and no hosting diagnostics/configuration were added to obtain attribution. Future upload features require a new policy/acceptance scope.
- **Private-state and cleanup limitations (TD-003 / TD-006 / TD-007): accepted for this package based on existing regression and functional evidence.** No production poll/session/rate-limit/retention state comparison or isolated due-cleanup fixture was performed. HTTP deletion plus the PO's test-title-fragment inspection is accepted; exact ID-level storage absence was not verified. This does not settle backup deletion, target-host concurrency/durability or broader lifecycle assurance.

**Reassessment boundary:** preserve alternative hosting-isolation mechanisms/effectiveness and provider-internal logging questions under TD-005 / TD-007; `open_basedir` is confirmed not configured; reassess their relevance and these residual risks before public release. The actual PHP error-log destination, contents and retention are separate outstanding platform checks; display/logging flags are confirmed in the authoritative hosting record. The PO requests no further infrastructure investigation or hosting-provider assistance at this stage. The temporary diagnostic PHP file was removed by the PO; no new diagnostic upload, probe, rollback or deployment is authorized.

## Rules

1. Every implementation increment must identify whether it introduces, removes or changes debt.
2. Prefer removing debt in scope rather than merely documenting it.
3. Carry relevant debt and documentation updates in the **same reviewed change** as the implementation.
4. No unresolved release blocker may be implicitly accepted by a successful syntax test or demonstration.
5. This register does not authorize scope expansion, deployment or architectural changes.
