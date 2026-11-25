# NoxPoll — Backlog

> **Captured 2026-11-23 from NoxPoll discussions; not implementation approval.** For approved product decisions see [PRODUCT_VISION.md](PRODUCT_VISION.md); for the pilot contract and release blockers see [MVP_001.md](MVP_001.md) and [TECHNICAL_DEBT.md](TECHNICAL_DEBT.md). An item being listed does not make it an MVP commitment.

## P0 — first real scheduling pilot (open unless noted)

| ID | Work | Decision / guardrail |
| --- | --- | --- |
| NP-001 | **MVP-001E: delete poll and responses** | MVP-001E.1 implements management-link authorization, explicit confirmation and deletion of one poll plus its responses from active storage. The Product Owner reports successful execution of the complete Windows `tests/run-all.cmd` suite (`ALL TESTS PASSED`) on 2026-11-23 after the final MVP-001E.2B.2 smoke-test correction. PHP is unavailable in the agent environment, so the Windows PHP suite was not independently repeated here. Backup deletion, browser/hosting acceptance remain open. |
| NP-002 | **Retention and expiry** | Approved for new anonymous polls: 180 days from creation while open, 30 days after closure; hosts may delete earlier. MVP-001E.2A implements logical enforcement and server-controlled `anonymous_v1` metadata. MVP-001E.2B.1 physically purges only expired records with complete, consistent `anonymous_v1` metadata on the first ordinary HTTP request after the UTC daily marker is due; execution at midnight is not guaranteed. Legacy and unknown-policy records remain protected. MVP-001E.2B.2 adds DE/EN FAQ, About and retention notices. The Product Owner reports that the complete Windows `tests/run-all.cmd` suite passed on 2026-11-23 after the final smoke-test correction; PHP was unavailable for independent execution in the agent environment. Backup retention/deletion remains unresolved; the future shared All-Inkl Cron maintenance job is deferred, and browser, hosting and production acceptance remain open. |
| NP-003 | **Privacy and legal pages (DE/EN)** | A concise DE/EN retention FAQ and About page now explain expiry, delayed traffic-triggered physical cleanup, backup uncertainty and named-result visibility; creation and poll pages link to this information. This is not a complete privacy policy or legal notice. Full privacy notice, applicable Impressum, data purpose, contact information and confirmation that disclosures meet applicable requirements remain open. |
| NP-004 | **No-login abuse/capacity limits (MVP-001C)** | MVP-001C.1 adds provisional server-enforced ceilings of 200 stored polls, 100 participants per poll and 16 MiB serialized active JSON storage, plus localized limit feedback. The Product Owner reports `ALL TESTS PASSED` for the complete Windows `tests/run-all.cmd` suite on 2026-11-23 after this slice; PHP was unavailable in the agent environment for independent execution. No mandatory creator account/password for the initial small pilot. MVP-001C.2 adds provisional IP-based fixed-window rate limits (6 create attempts/60 min, 150 vote attempts incl. edits/10 min, HTTP 429 with `Retry-After`, fail-closed limiter); the agent ran the complete Windows suite for C.2 on 2026-11-24 (`ALL TESTS PASSED`), Product Owner confirmation pending. Shared IPs share limits; this is not DDoS or bot protection. Payload/request abuse controls beyond these limits, backup recovery and validation of limits for actual hosting remain open. Intended 2–3 polls do not prevent unsolicited access. |
| NP-005 | **Backups and recovery** | **Product Owner decision (2026-11-24, KISS):** MVP-001 uses no application-managed backup engine, PHP backup rotation, additional backup scheduler, new database, Firebase or external storage service. Existing All-Inkl webspace backups are used provisionally; All-Inkl Premium with 50 included Cronjobs and visible webspace backups with selective restore are confirmed in the hosting account, but backup guarantees, actual NoxPoll `var/` coverage and exact retention periods are **not yet verified**. Back up manually before risky production operations. **Safeguard implemented (BR-1, Variant A):** missing poll storage (file or directory) never silently initializes a replacement database; poll routes, creation and voting fail closed with HTTP 503 and automatic cleanup does not record success. First installation explicitly creates `polls.json` containing `[]` (`docs/DEPLOYMENT.md`). **Open before public release:** verify hosting backup coverage/retention, document and test recovery on the target host, demonstrate target-host lock/atomic-write behavior and concurrent requests, clarify backup lifecycle for deleted/expired polls, disclose backup retention and privacy implications (with NP-003), never overwrite unrelated data. Revisit persistence/backup architecture only when surveys, additional poll types or live polling create genuine new requirements. |
| NP-006 | **Hosting and deployment acceptance (MVP-001F)** | Confirm registered `noxpoll.at` DNS and HTTPS, All-Inkl PHP, document root pointing to `public/`, protected `src/` and `var/`, Apache mod_rewrite for `/p/<id>`, FTPS jail and secure headers. |
| NP-007 | **Deployment gate evidence** | Workflow on `main` runs for `public/**` / `src/**` changes. FTPS transfer conditional on `NOXPOLL_DEPLOY_ENABLED == 'true'`. Check actual variable and workflow runs before asserting deployment; separate explicit production GO. |
| NP-008 | **Real-browser and mobile acceptance** | Mobile layout/touch, horizontal results matrix scroll, keyboard/focus/accessibility, DE/EN, light/dark/system, independent host/participants, edits, close/reopen, deletion after implemented. A desktop screenshot and PHP tests are not sufficient. |
| NP-009 | **Timezone/day-boundary decision** | Browser-local date vs server UTC cutoff around midnight (TD-011); select consistent poll-day semantics and test. |
| NP-010 | **Tokens and security** | Host bearer link must not leak in logs, referrers, screenshots or participant views. Verify session cookies, CSRF, input validation, trusted host/proxy/TLS and participant-cookie limitations on real hosting. |

## MVP-001E.2A retention core

- New anonymous polls are assigned `anonymous_v1`, with logical expiry enforced at 180 days while open or 30 days after closure. Expired polls are hidden by lookup and reject vote/close/reopen mutations. MVP-001E.2B.1 adds physical active-storage cleanup on the first ordinary HTTP request after a UTC day is due; it is not a midnight guarantee and does not delete backups.
- Reopening removes `closedAt`, but is rejected once the original 180-day open lifetime has elapsed. Missing/invalid timestamps and missing/unknown policies are not automatically expired; existing records are not silently migrated.
- Cleanup is traffic-triggered and not guaranteed at midnight; it only purges complete, consistent, expired `anonymous_v1` records. Legacy and unknown-policy records remain protected. The future shared All-Inkl Cron maintenance job is deferred. Backup retention/deletion, target-host verification, browser and production acceptance remain open. Logical expiry is immediate for access control; eligible physical deletion occurs during the next due traffic-triggered scan. MVP-001E.2B.2 provides user-facing DE/EN retention information. The Product Owner reports that the complete Windows `tests/run-all.cmd` suite passed after the final smoke-test correction on 2026-11-23; PHP was unavailable for independent execution in the agent environment.
- MVP-001E.2B.2 adds localized FAQ and About pages, links in the footer and on poll pages, and a short creation-form retention note. The FAQ states that expiry makes polls inaccessible immediately while physical active-storage cleanup may happen later. This does not resolve full privacy/legal disclosures, backup lifecycle, hosting, real-browser/accessibility or production acceptance.

## P1 — deliberately deferred UI/UX

| ID | Work | Context |
| --- | --- | --- |
| NP-101 | **Visual redesign** | Product Owner found the working interface promising functionally but not particularly attractive; design is TBD. Do not mix a large redesign into MVP correctness/security slices. |
| NP-102 | **Reduce page height / scrolling** | Desktop review found substantial vertical space before the results; improve visual hierarchy without hiding the named-data disclosure. |
| NP-103 | **Make the matrix scannable** | Consider visually clearer yes / if needed / no states and restrained cues, keeping accessible text and semantic table structure. |
| NP-104 | **Clarify totals** | Three totals in each date cell feel crowded; improve grouping/spacing and small-screen readability, not necessarily with new result semantics. |
| NP-105 | **Share UX polish** | Eight-character `/p/<id>` URLs are implemented; optional copy/link visual polish can wait. |
| NP-106 | **Calendar, focus and mobile polish** | Only after real-device acceptance; accessibility failures found there are P0, not merely cosmetic backlog. |

## P2 — longer-term product directions, not MVP commitments

| ID | Candidate | Agreed boundaries / open details |
| --- | --- | --- |
| NP-201 | **Time slots and richer scheduling** | Pilot is date-only; later time ranges, calendar UX, timezones, repetitions and ordering. |
| NP-202 | **Participant-proposed options** | Three desired host modes: off, immediate, host approval. Defaults, moderation, duplicate handling and options edited after votes open. |
| NP-203 | **Mixed questions in one poll** | Dates + location + music, etc. Confirmed vision; avoid premature general-purpose engine. |
| NP-204 | **Question/response types** | Single/multiple choice, ratings/scales/Likert, text, numeric answers; evaluate concrete use cases. |
| NP-205 | **Dot voting vs ranking** | Confirmed cumulative example: exactly 3 points across 9 choices, all 3 may go on one option. Ranked choices are a different mechanism. Other cap/budget rules undecided. |
| NP-206 | **Personal conditions** | Depend on each participant's own earlier answers, not aggregate vote leader. Inapplicable items stay visible, disabled and explained; editing previous answers may re-enable them. Any-vs-all dates and invalidated saved answers open. |
| NP-207 | **Live polls/presenter view** | Audience participation, active question and on-screen results; no live transport chosen, no forced timer lifecycle coupling. |
| NP-208 | **Optional login/host recovery** | Authentication only with clear benefits; Google/AppData candidate, not selected. Shared votes cannot be stored solely in a host's private AppData. |
| NP-209 | **EasyTimer links and optional richer integration** | First step: independent poll links in phase notes/resources. Later possible status/results in Facilitator Panel, export/API; never let EasyTimer automatically close a poll. |
| NP-210 | **Names for future subfeatures** | Brainstorm only: `wannameet?` (scheduling), `your2cts?` (survey), `voterightNOW!` (live), `letzquiz` (future quiz). Independent product name remains **NoxPoll**. |
| NP-211 | **Brand identity** | NoxPoll selected; no mandatory Easy/RBS prefix. Related but distinct EasyTimer styling, possible subtle green, icon/logo/tagline TBD. Humorous tagline candidate: “Because pollyvotythingy sounds too serious.” |
| NP-212 | **Participant recovery & duplicates** | Same-browser cookie editing works; cross-device recovery, duplicate mitigation, host edits of others' votes are undecided. Display name must never grant edit authority. |
| NP-213 | **Advanced poll settings** | Host-configurable results visibility (pilot intentionally shows named interim results to all link holders), deadlines, final outcome vs closure, editable dates after responses and tie handling. |

## Small engineering and process follow-ups

| ID | Topic | Evidence / next action |
| --- | --- | --- |
| NP-301 | **Windows PHP terminal mismatch** | PHP 8.4 works in external Windows `cmd` but was unavailable in VS Code/PowerShell agent PATH. Fix PATH later if useful; never claim skipped PHP tests were executed. |
| NP-302 | **Reliable smoke test** | An observed hang led to temporary PHP output log, 10-second HTTP timeout, bounded server startup/termination and management-token redaction in diagnostics. Exact original hang cause was not proven. |
| NP-303 | **Keep full checks repeatable** | `tests/run-all.cmd` executes seven checks from any working directory. Python HTTP tests isolate data in a temporary JSON store. The deployment package/CI has additional checks; verify their actual run status separately. |
| NP-304 | **Living documentation** | Update authoritative decisions, backlog, technical debt and status with every relevant feature; avoid stale POC wording and invented release acceptance. |

## Already completed (do not re-open by default)

- **MVP-001B branding:** NoxPoll UI and internal identifiers (`noxpoll-theme`, `noxpoll_lang`, `noxpoll_v_`, `NOXPOLL_DATA_PATH`); no production legacy migration.
- **MVP-001D (PR #6):** Named participant-by-date availability matrix, interim totals, pre-vote data visibility warning, DE/EN labels “Ja / Wenn nötig / Nein” and “Yes / If needed / No” (stored value remains `maybe`), Windows test runner. Merge `eab79496`.
- **URL-001 (PR #7):** Eight-character case-sensitive Base64url poll IDs, lock-protected collisions, `/p/<id>` links, 48-character host secret preserved, PHP/Apache routing and regression tests. Merge `a5c5692f`.
- **Local test hardening:** Isolated data, Windows path separator fix, separate DE/EN HTTP cookie clients, no unread PHP log pipe and HTTP timeouts.

The Product Owner's one-off approval for direct merges was **not** blanket authorization to merge future changes, ship to production or waive the existing review gates.
