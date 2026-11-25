# NoxPoll — Project status and conversation reconciliation

> **Current snapshot: 2026-11-25.** Verified GitHub `main` HEAD and currently deployed commit: `a7111534fa2188a874bf7a7d630aec6b25103e1e` (merge of PR #17; initial POC deployment was `00ab168`). This file records as-of evidence only; it does not replace [PRODUCT_VISION.md](PRODUCT_VISION.md), [MVP_001.md](MVP_001.md), [TECHNICAL_DEBT.md](TECHNICAL_DEBT.md), [BACKLOG.md](BACKLOG.md) or [DEPLOYMENT.md](DEPLOYMENT.md).

## Snapshot 2026-11-25 — experimental POC deployment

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

First target: the Product Owner's next **two or three actual scheduling polls**, replacing a third-party Doodle-like workflow. Public no-login creation is a deliberate simplification, not a substitute for abuse controls, lifecycle safety, privacy or legal notices. MVP-001E (deletion, retention, privacy and backup/restore) is the next planned design/implementation slice; pilot deployment safeguards, date/day boundary policy, mobile/keyboard checks and All-Inkl configuration also remain open. No full visual redesign has been authorized.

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

`README.md` introduces the project; `PRODUCT_VISION.md` owns confirmed product direction; `MVP_001.md` owns first-pilot requirements; `TECHNICAL_DEBT.md` owns risks; `BACKLOG.md` owns future work; `DEPLOYMENT.md` owns workflow/runbook; `POC_001.md` owns historical review evidence. This file records only an as-of snapshot.

This audit covers the **current NoxPoll conversation and accessible repository documents**. It cannot guarantee completeness against every earlier separate chat, uncommitted local change, unretrieved file, or uninspected GitHub Actions/environment setting. Report such gaps rather than inventing them.
