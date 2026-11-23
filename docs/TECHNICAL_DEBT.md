# Technical Debt and Release Blockers

**Status:** POC-001 snapshot, 2026-11-19. All listed items are **open** unless explicitly marked resolved in a later reviewed change.

This register captures technical and operational risk without turning deferred product features into defects. A new increment must review affected entries and update status in the same reviewed change.

## Release blockers (must resolve before unrestricted public hosting)

| ID | Area | Risk / observed limitation | Required decision or mitigation |
| --- | --- | --- | --- |
| TD-001 | Abuse prevention | Anyone can create polls and submit votes; no rate limits, quotas or bot defenses. Unbounded records can exhaust shared hosting storage. | Define abuse controls, storage limits and realistic quotas before public access. |
| TD-002 | Data lifecycle and privacy | Names and votes persist in JSON until the host explicitly deletes that poll through its confidential management link. Deletion removes the active poll record and responses only; it does not delete backup copies or provide automatic expiry. The named results matrix intentionally exposes names and per-date availability to anyone with the participant link, which can be forwarded. Retention policy and complete privacy information are still missing. | Define data minimization, retention/expiry, backup lifecycle and public information pages; ensure the disclosure matches the final privacy policy. |
| TD-003 | Storage durability | **Partially mitigated in POC-001R:** all cooperative readers/writers lock a stable separate `.lock` file, and updates write to a temporary file before rename. Corruption is rejected rather than reset. Still no backup/restore, no database, and crash/power-loss guarantees or rename behavior have not been validated on Windows/All-Inkl. | Verify atomic replacement on target hosting, verify concurrency on Windows/All-Inkl and high-load behavior, provide backup/restore and storage limits before public deployment. |
| TD-004 | Authorization and recovery | Host power is a bearer token in a URL; no rotation or recovery. A per-browser vote cookie can be lost; other browsers can submit duplicates. | Define secure owner/participant identity, revocation, recovery and duplicate/multi-device policy. |
| TD-005 | Secrets and deployment | HTTPS, proxy handling, cookie security and referrer/header behavior have not been verified on real hosting. | Validate secure transport, HTTP headers, host validation, secrets/logging and staging setup. |
| TD-006 | Poll and vote business rules | Explicit per-poll deletion from active storage is implemented; poll aging/automatic expiry, late/duplicate changes, edit-after-modification policy and reliable time-zone semantics remain unspecified. | Approve the remaining business rules and add tests before releasing them. |
| TD-007 | Security assurance | The POC has only basic validation, CSRF protection and output escaping. No formal threat model, penetration test or public-hosting hardening. | Conduct focused review of CSRF/session fixation, token leakage, input limits, HTML output, directory permissions and failure responses. |

## Quality gaps (not hidden as completed testing)

| ID | Gap | Next step |
| --- | --- | --- |
| TD-008 | A Linux test now runs 20 independent PHP writer processes with isolated data; all 20 records survive. **Still open:** target-hosting concurrency, simultaneous HTTP requests, lock failure behavior under load and backup/recovery. | Verify real concurrent requests on Windows/All-Inkl and transactional behavior on the final storage backend. |
| TD-009 | No automated browser UI/accessibility suite or independent mobile acceptance. The results matrix has semantic headers, text labels and a keyboard-focusable horizontal scroll region, but these have not had real-browser accessibility/mobile acceptance. | Add or perform keyboard, responsive matrix scrolling, theme, DE/EN and date-picker browser checks. |
| TD-010 | PHP handlers, translations and HTML share one large `public/index.php` file. | Split only when a concrete change justifies a small, test-backed extraction. |
| TD-011 | Calendar dates are local browser days, but the server currently compares with the UTC calendar day; day-boundary differences are possible. Invalid/missing/past dates now have HTTP regression coverage, but no approved global timezone policy. | Decide whether a date means the poll owner's, participant's or explicit poll timezone's calendar date; then implement and test midnight boundaries. |
| TD-012 | An FTPS GitHub Actions pipeline is prepared with tests, runtime-only `main` triggers, package allowlisting, and a disabled-by-default production gate. It is **not validated on All-Inkl or approved for live release**. | Review and test CI, verify dedicated FTP root, FTPS, webroot, storage and privacy controls; explicitly enable after production approval. |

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
- This is intentional personal-data exposure by possession of a shareable link, not authentication or confidentiality. The disclosure does not resolve TD-002: retention, deletion, full privacy information and backup lifecycle remain release blockers.
- The matrix uses semantic table headers, textual answer labels and a focusable horizontal scroll area. Real-browser keyboard/mobile/theme acceptance remains open under TD-009.

## URL-001 short poll links (2026-11-21)

- Poll IDs now use eight cryptographically random Base64url characters (48 bits). ID collision checks and insertion happen inside the existing exclusive storage lock; the 48-character management token is unchanged.
- The PHP development router and Apache rewrite configuration map `/p/<id>` to the existing PHP entry point while retaining applicable query parameters. IDs are identifiers, not authorization secrets; host authorization continues to depend on the separate management token.
- No production legacy polls exist, so old poll IDs and historical `/?poll=...` URLs are not migrated or supported. Local routing tests are added; actual Apache/module and target-host behavior remains to be verified under TD-005.

## MVP-001E.1 active poll deletion

- The host can explicitly confirm deletion through a CSRF-protected POST. Storage rechecks the management-token hash while holding the existing exclusive lock, then removes only the requested poll and its responses through the atomic snapshot replacement.
- This removes the active JSON record only. Backup copies, retention periods and automatic expiry remain unresolved under TD-002 and NP-002; this implementation does not authorize deployment.

## Rules

1. Every implementation increment must identify whether it introduces, removes or changes debt.
2. Prefer removing debt in scope rather than merely documenting it.
3. Carry relevant debt and documentation updates in the **same reviewed change** as the implementation.
4. No unresolved release blocker may be implicitly accepted by a successful syntax test or demonstration.
5. This register does not authorize scope expansion, deployment or architectural changes.
