# Technical Debt and Release Blockers

**Status:** POC-001 snapshot, 2026-11-19. All listed items are **open** unless explicitly marked resolved in a later reviewed change.

This register captures technical and operational risk without turning deferred product features into defects. A new increment must review affected entries and update status in the same reviewed change.

## Release blockers (must resolve before unrestricted public hosting)

| ID | Area | Risk / observed limitation | Required decision or mitigation |
| --- | --- | --- | --- |
| TD-001 | Abuse prevention | Anyone can create polls and submit votes; no rate limits, quotas or bot defenses. Unbounded records can exhaust shared hosting storage. | Define abuse controls, storage limits and realistic quotas before public access. |
| TD-002 | Data lifecycle and privacy | Names and votes persist indefinitely in a JSON file; no deletion, retention policy or user-facing privacy information. | Define data minimization, retention, deletion, backups and public information pages. |
| TD-003 | Storage durability | **Partially mitigated in POC-001R:** all cooperative readers/writers lock a stable separate `.lock` file, and updates write to a temporary file before rename. Corruption is rejected rather than reset. Still no backup/restore, no database, and crash/power-loss guarantees or rename behavior have not been validated on Windows/All-Inkl. | Verify atomic replacement on target hosting, test real concurrency, provide backup/restore and storage limits before public deployment. |
| TD-004 | Authorization and recovery | Host power is a bearer token in a URL; no rotation or recovery. A per-browser vote cookie can be lost; other browsers can submit duplicates. | Define secure owner/participant identity, revocation, recovery and duplicate/multi-device policy. |
| TD-005 | Secrets and deployment | HTTPS, proxy handling, cookie security and referrer/header behavior have not been verified on real hosting. | Validate secure transport, HTTP headers, host validation, secrets/logging and staging setup. |
| TD-006 | Poll and vote business rules | No deletion, poll aging, late/duplicate changes, edit-after-modification policy or reliable time-zone semantics have been specified. | Approve business rules and add tests before releasing them. |
| TD-007 | Security assurance | The POC has only basic validation, CSRF protection and output escaping. No formal threat model, penetration test or public-hosting hardening. | Conduct focused review of CSRF/session fixation, token leakage, input limits, HTML output, directory permissions and failure responses. |

## Quality gaps (not hidden as completed testing)

| ID | Gap | Next step |
| --- | --- | --- |
| TD-008 | Integration test uses PHP's built-in development server; no real concurrent write test. | Test simultaneous requests and transactional behavior on chosen persistence backend. |
| TD-009 | No automated browser UI/accessibility suite or independent mobile acceptance. | Add keyboard, responsive, theme, DE/EN and date-picker browser tests. |
| TD-010 | PHP handlers, translations and HTML share one large `public/index.php` file. | Split only when a concrete change justifies a small, test-backed extraction. |
| TD-011 | Calendar dates are local browser days, but the server currently compares with the UTC calendar day; day-boundary differences are possible. Invalid/missing/past dates now have HTTP regression coverage, but no approved global timezone policy. | Decide whether a date means the poll owner's, participant's or explicit poll timezone's calendar date; then implement and test midnight boundaries. |
| TD-012 | No CI, deployment pipeline or staging environment exists for this POC branch. | Agree on a deployment model and implement checks before public rollout. |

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

## Rules

1. Every implementation increment must identify whether it introduces, removes or changes debt.
2. Prefer removing debt in scope rather than merely documenting it.
3. Carry relevant debt and documentation updates in the **same reviewed change** as the implementation.
4. No unresolved release blocker may be implicitly accepted by a successful syntax test or demonstration.
5. This register does not authorize scope expansion, deployment or architectural changes.
