# NoxPoll — Product Vision and Decisions

> **Status:** Concept baseline, 2026-11-18. **NoxPoll is the selected product name.**
> This document is the authoritative location for product vision, confirmed product decisions, intended MVP scope, future directions and unresolved product questions. It is **not** an implementation specification or a statement that features already exist.

For collaboration, language and delivery gates, read [`BRIEFING.md`](BRIEFING.md). For a concise project introduction, read [`../README.md`](../README.md).

## 1. Vision and motivation

NoxPoll is an independent, free and approachable polling tool within a growing **Facilitator Toolbox**. The immediate motivation is a real need: schedule a private group event without the advertisements, account friction and artificial free-tier restrictions encountered in other scheduling tools.

The long-term ambition is broader than scheduling. A host should be able to ask different kinds of questions, gather contributions and support collective decisions without exposing participants to unnecessary complexity. A poll may eventually mix dates, locations, preferences, ratings or free-form answers in one coherent experience.

Internal product direction: **“Best of all worlds, sharply consolidated.”** This is a working design maxim, not a promise to reproduce every feature of existing applications.

### Product identity

NoxPoll is the chosen independent brand; the GitHub repository is `nox-vobiscum/noxpoll`. Development runs in a Linux (WSL) checkout; see the [contributor workflow](BRIEFING.md#current-development-workflow).

- NoxPoll must provide full value **independently** of other Facilitator Toolbox tools.
- Comparable products such as Doodle, EasyPoll.eu and Mentimeter are **functional reference points**, never implementation templates or sources for copying protected code, branding, wording or distinctive design.
- The project is a personally controlled hobby/learning product, not a feature-for-feature clone or an ad-supported commercial platform.
- **NoxPoll** is the selected standalone English-language product name. A visible “Easy” or “RBS” umbrella prefix is not required. The Product Owner registered `noxpoll.at`; since 2026-11-25 it serves an experimental POC deployment, not a released product (see [PROJECT_STATUS.md](PROJECT_STATUS.md)). The current logo (calendar sheet, three bars, tick) is accepted (2026-12-28); the public tagline remains open.
- Application languages remain DE/EN with equivalent functionality; **English fallback is the desired long-term target**, but the application's default locale is German. Do not silently claim the fallback is already implemented; decide and test any locale-default change separately.

## 2. Intended users and usage contexts

**Host:** The person who creates, configures, manages and ultimately owns a poll. A host might organize a private event, run a workshop or prepare a meeting. A host must be able to perform the core workflow without creating an account.

**Participant:** A person who receives a link, provides responses and may contribute suggested options as permitted by the host. Participation in basic polling must not require login.

**Facilitator:** A host using polls during a live or asynchronous workshop, potentially with EasyTimer as an independent rundown planner and timer.

Core contexts:

1. **Private scheduling:** Invitees answer over several days to find a suitable date or time.
2. **Multi-question planning:** One poll may combine a date question, a location question and a music preference question.
3. **Workshop prioritization:** Participants distribute a limited vote budget across candidate ideas or tickets.
4. **Conditional participation:** Later choices are available only when compatible with that participant's earlier answers.
5. **Live audience polling:** People vote on-site while a facilitator displays results on a projector.
6. **Toolbox workflow:** Multiple independent polls appear as links in different phases of an EasyTimer rundown and may remain open after the workshop finishes.

Only the first context is within the initial MVP. The others are explicit expansion goals and architecture considerations, not shipped capabilities.

## 3. Product principles — confirmed

### P-01 — Anonymous first, authentication when valuable

Provide as much functionality as is sensible, secure and maintainable **without registration**. A login becomes justified when it creates significant benefit (for example reliably rediscovering and managing many polls across devices), not to impose premium-style restrictions. There is no rigid “everything must be anonymous” dogma.

Later, optional Google authentication and possibly Google AppData integration may provide personal convenience. The exact scope and provider choice are **not decided**. Shared poll data needs an appropriately shared persistence mechanism; private Google AppData is not presumed to be the authoritative store for participants' votes.

### P-02 — Host owns; participants contribute

The creator retains ownership, configuration authority, lifecycle control and final decision-making. Participants can influence a poll within explicit host-controlled boundaries; they are not co-administrators by default.

### P-03 — Simple defaults, advanced capabilities on demand

A spontaneous poll should take very few steps. Keep advanced settings discoverable but subordinate, with meaningful defaults and clear consequences. Feature breadth must not turn the core journey into a complicated form builder.

### P-04 — Free, independent, and unobtrusive

No advertisements, arbitrary premium feature gates or mandatory paid plan for users. Prefer existing low-cost hosting and avoid unnecessary operating costs. Any later infrastructure decisions must honor the project's free-first constraints without assuming unlimited capacity.

### P-05 — Modular with discipline

Design reusable concepts with clear responsibilities while avoiding an abstract “do everything” engine before concrete use cases justify it. Flexibility is an architectural goal, not a mandate to implement all possible combinations at once.

### P-06 — Accessible, bilingual, calm UX

German and English are intended application languages with equivalent behavior and wording. The interface should be responsive, keyboard accessible, focus visible, readable and touch friendly. Favor clear explanations and restrained visual design.

### P-07 — Human-controlled outcomes

Voting and timing systems support decisions. Neither a poll timer nor the end of an EasyTimer phase should silently make the host's final decision or close unrelated activities.

## 4. Conceptual product model — direction, not a database schema

The following distinctions are essential to the long-term product concept:

| Concept | Responsibility |
| --- | --- |
| **Poll** | Shared container, title/context, host ownership, settings and lifecycle; may contain multiple questions |
| **Question** | An individual decision or request for input inside a poll |
| **Option** | A selectable or evaluable candidate (date/time, location, idea, etc.) |
| **Answer mechanism** | How a participant expresses a response (Yes/No/Maybe, choice, points, rating, text, ranking, etc.) |
| **Participation / response** | Who submitted what, with suitable proof for editing their own answers |
| **Eligibility rule** | Whether a question or option can currently be answered by a given participant, and why |
| **Results / presentation** | Computation and display of responses; not inherently tied to the input mechanism |
| **Delivery mode** | Asynchronous use or later live, facilitator-directed presentation |

A poll is **not restricted to one question**. Distinct question types may coexist within one poll. Content type, response mechanism, eligibility, results and live delivery should not be irreversibly fused into a single scheduling-specific concept.

Not every theoretical combination must be valid or supported. Specialized business logic is preferable to forcing every case into a universal abstraction.

## 5. First MVP — asynchronous scheduling poll

**Confirmed MVP focus:** Deliver a complete, Doodle-like scheduling experience before expanding into multiple answer types or live facilitation.

**Pilot-scope qualification (2026-11-23):** The first limited-use implementation is deliberately **date-only**, shows named interim results to all link holders, and has no participant-proposed options or configurable hiding. The wider host-flow descriptions below remain product direction, not promises of shipped pilot features; see [MVP_001.md](MVP_001.md).

### 5.1 Host flow

- Create a poll with a clear title and proposed dates and/or time slots.
- Obtain a shareable participant link and a protected way to manage the poll **without a mandatory account**.
- Retain control of the poll and its available options.
- Configure whether participants may suggest additional options:
  1. **Disabled** — only the host can add options.
  2. **Immediate** — participant suggestions become available to everyone without approval.
  3. **Approval required** — suggestions become votable only after host approval.
- **Long-term candidate:** Configure interim-result visibility. **First scheduling pilot override:** All participant-link holders see the full named per-date matrix and totals, including interim results, with a pre-vote forwarding disclosure. See [MVP_001.md](MVP_001.md).
- Review results and explicitly close/complete the poll or determine an outcome.

The three proposal modes are a **confirmed product decision**. The default mode and precise approval/editing UX have not yet been chosen.

### 5.2 Participant flow

- Open the link and respond without sign-in.
- Express **Yes / No / Maybe** for proposed dates/time slots.
- Review and later **edit their own previous responses**, without claiming ownership through a name alone.
- Propose additional dates/options only if enabled by the host.
- Forward the participation link.
- **Long-term intent:** Enforce host-configured visibility, when implemented. **Current pilot:** named interim results are deliberately visible to all participant-link holders; hidden results are not a current feature.

### 5.3 Results and ownership

- Make it easy to compare availability and identify promising dates.
- Preserve host access to management and outcomes.
- Distinguish a participant's display name from an actual proof of permission to edit a response.
- Any eventual access/token scheme must be robust against accidental takeover and inappropriate disclosure.
- The host's explicit closing/finalization action is conceptually distinct from merely reaching a date or time limit.

### 5.4 MVP boundaries not yet finalized

The items above establish **product intent**, not a complete acceptance test or a signed-off implementation backlog. Exact poll lifecycle states, default settings, scheduling UX, duplicate participation behavior, edit-link handling, retention, deadlines and the treatment of changes after votes exist require further decisions.

**Historical snapshot (2026-11-20):** a local date-only scheduling POC existed as an experimental implementation proposed for integration. It was not the full MVP, a production backend or a public application. For today's state see [PROJECT_STATUS.md](PROJECT_STATUS.md); for the original record see [`POC_001.md`](POC_001.md) and [`TECHNICAL_DEBT.md`](TECHNICAL_DEBT.md).

## 6. Multi-question and answer-type expansion — confirmed direction

The architecture must allow a **single poll containing different questions**, not just independent linked polls.

Example: “When can you come?” (availability) + “Where shall we meet?” (location selection) + “What music would you like?” (preferences).

Candidate answer mechanisms discussed for relatively early expansion:

- Single choice and multiple choice.
- Yes / No / Maybe.
- Ratings, stars and scales (including Likert-style input).
- Short or longer free text.
- Numeric responses.
- **Cumulative point allocation (Dot Voting)** for prioritization.
- Potentially a distinct **ordered ranking** mechanism.

The catalog is **a candidate expansion set**, not a decision that all forms must launch together.

### 6.1 Cumulative point allocation is not ranking

The specifically requested example is **nine candidate options and exactly three points per participant**, which may be assigned to three different options or all three to one option. Repeated allocation to one option is allowed.

A classic ranked order (first, second, third) is a different mechanism with different counting rules. Do **not** treat them as interchangeable.

Whether other polls can choose “at most N” instead of “exactly N,” set caps per option, or share a budget across questions is still open.

## 7. Conditional polling — confirmed personal behavior

**Decided scope:** Eligibility of later questions/options is evaluated against **the current participant's own earlier answers**, not a continuously changing aggregate of all participants' votes.

Illustrative flow:

1. A participant chooses dates X and Y but not Z.
2. Restaurants A and B are available on the chosen dates; restaurant C is only open on Z.
3. Restaurant C **remains visible** but is **disabled**, with a clear reason.
4. A later music question may not apply to the available restaurants. It **remains visible**, disabled and explained.
5. The participant **may still save/submit** the poll even when a downstream question is disabled.
6. The participant can return to the date question, choose Z and immediately discover newly eligible options.

**Non-negotiable UX principle:** No silent disappearance of ineligible options or questions. Keep context visible and explain why something is unavailable.

### Open conditional-rule details

- When several dates are selected, is an option eligible if it works on **any** selected date, or only if it works on **all** of them? The example suggests “any” but this is **not yet a general approved rule**.
- What happens to a previously saved response if an edited earlier answer makes it invalid: preserve as dormant, clear it with confirmation, or require revalidation?
- How are complex conditions authored without overwhelming the simple poll editor?
- How do no-selection, contradictory answers and changes after submission affect dependent questions?

**Out of initial scope:** Eligibility based on the current collective vote count or leading result. Such aggregate-based rule evaluation was recognized as significantly more complex and is not a promised feature.

## 8. Asynchronous and live polling — separate delivery needs

**Asynchronous** is the first implementation mode. Participants can answer at different times, potentially days apart.

**Live** is a desirable later mode: a facilitator opens or presents a question during a workshop, participants respond within a short session and an audience-facing screen shows incoming results. Candidate use cases include mood checks, immediate lunch choices, prioritization and final feedback.

Product direction:

- Reuse the poll/question/response concepts, not a separate incompatible live voting engine.
- Keep live presentation and facilitation controls distinguishable from stored response data and asynchronous workflows.
- A projector/presentation view, currently active question and timely results are plausible live-specific components.
- Do not decide today whether live updates use polling, push connections or a hosted real-time service.
- Do not implement aggregate-dependent conditional rules merely because live results update quickly.

Live behavior, anonymity safeguards, presenter control, update latency, and whether an existing asynchronous poll can switch modes remain to be specified.

## 9. Host and participant privileges — confirmed boundaries

| Capability | Host | Participant |
| --- | --- | --- |
| Create and configure poll | Yes | No (for another host's poll) |
| Manage, close or finalize poll | Yes | No |
| Add options | Yes | Only if the host's chosen suggestion mode permits it |
| Approve pending suggestions | Yes | No |
| Change own response | Supported | Supported |
| Change another participant's response | **Undecided; not implicitly permitted** | No |
| See interim results | Yes | **First pilot:** visible with participant link; **later candidate:** host-configurable |
| Share participation link | Yes | Yes |

Participants should not receive host privileges simply because they know the participant link or enter the host's name.

The exact host proof, participant recovery, anonymous editing mechanism, abuse/rate-limiting approach and configurable participant permissions beyond the explicitly discussed settings remain unresolved.

## 10. Facilitator Toolbox relationship — confirmed vision

### 10.1 Independent products

- **EasyTimer** plans and runs workshop rundowns, phases, timeboxes and facilitator notes.
- **NoxPoll** handles polls, voting and results.
- **RBS' Planning Poker** handles collaborative estimation.

Each tool must remain independently useful and independently operable. A shared account, central event database, common runtime framework or mandatory synchronization service is **not required** by the vision.

### 10.2 Concrete workshop example

During one EasyTimer rundown:

- A **lunch poll** is shared in the morning and answered asynchronously.
- A **mood check** is launched live during one phase.
- A **feedback poll** is presented live near the end.
- A **follow-up date and location poll** is linked at the end and may remain answerable for several days afterward.

EasyTimer remains the connecting **rundown**, but does **not** take over the polls' lifecycles. Finishing a phase or workshop does not automatically close its polls; closing a poll does not stop the timer.

NoxPoll also supports completely independent spontaneous and planned usage without EasyTimer.

### 10.3 Integration stages

1. **Initial — links:** Add a NoxPoll participant link to EasyTimer phase notes/resources. No backend integration required.
2. **Possible later — contextual display:** Show poll status or a compact result overlay within EasyTimer/Facilitator Panel.
3. **Possible later — structured exchange:** Allow importing poll results into workshop notes or exchanging data through a documented API/export format.

Only the **loose-link relationship** is a current design intent. Later stages must remain possible without requiring premature integration work or modifying EasyTimer's timer semantics.

## 11. Design language and branding — confirmed direction

The poll application should feel like a **sibling** of EasyTimer:

- Related typography, spacing, minimal iconography, navigation/menu patterns and restrained visual language.
- Responsive UI, accessible controls and coherent light/dark/system behavior.
- A **subtle green-leaning accent** is under consideration, not a final palette.
- Shared design **principles** are desirable; a shared runtime UI library or single codebase is not required.
- Product name **NoxPoll** is selected. Domain `noxpoll.at` serves an experimental POC since 2026-11-25; release configuration, color tokens and public tagline remain undecided; the current logo is accepted (2026-12-28) (tagline candidates: NP-214).

## 12. Architecture and operational constraints — guardrails, not stack decisions

- The existing development environment and quality culture from the author's small projects are the starting point; exact technology choices require an independent NoxPoll decision.
- Hosting and infrastructure should stay within the existing free-first hobby budget wherever feasible.
- Because independent participants submit shared answers, the solution needs a reliable **shared data service**; purely local browser storage or a host's private AppData alone cannot represent the entire shared poll.
- Maintain explicit boundaries around identity/authorization, poll configuration, question/response mechanisms, eligibility, result calculation and presentation.
- Preserve stable identifiers and future data portability where useful, without imposing an unneeded API or live-sync stack in the MVP.
- Avoid promising offline-first polling when remote responses require connectivity.
- Security, privacy, retention, abuse protection and backup/restore must be designed before public operation.

**Implementation snapshot (2026-11-23):** The date-only PHP/JSON POC and a gated GitHub Actions FTPS pipeline have been committed; All-Inkl is the intended host. Their existence does not establish production approval or permanent architecture. At that historical checkpoint database, OAuth and live transport choices were undecided; see the subsequent PO decisions below.

## 13. Roadmap — candidate sequence, not delivery commitment

| Stage | Focus | Status |
| --- | --- | --- |
| **MVP** | Full asynchronous date/time availability poll | Product direction confirmed; detailed acceptance pending |
| **Expansion** | Multiple questions and additional simple response types | Confirmed direction; order/scope open |
| **Prioritization** | Cumulative point voting; distinct ranking if useful | Desired; exact configuration open |
| **Personal conditions** | Visible, explained, reversible eligibility rules | Desired behavior established; rule model open |
| **Live** | Presenter-led session and near-live results | Desired; implementation and sequencing open |
| **Accounts / integration** | Optional host login, cross-device management, toolbox data exchange | Long-term possibilities |

The desire is to add useful poll types **relatively soon** after the scheduling MVP, not to postpone all non-scheduling cases indefinitely. The order of expansion stages may change after a focused design review.

## 14. Open product questions — decision queue

These are **not** quietly resolved by the examples or by competitor behavior:

1. **MVP defaults:** What are the default proposal mode, interim-result visibility, response edit settings and poll closing behavior?
2. **Schedule model:** Dates only versus multiple time ranges, timezone semantics, day boundaries, repeated/overlapping slots and mobile calendar UX.
3. **Host access and ownership:** How can an anonymous host retain or recover administrative access securely?
4. **Participant access and privacy:** What proves ownership of a response without login, particularly after changing devices or browsers? How are duplicate/malicious votes handled?
5. **Editing after votes:** Can the host add, modify or remove dates/questions after participants have already voted, and how are affected responses handled?
6. **Suggestion moderation:** Which approvals, duplicate detection, notifications and explanatory statuses are needed?
7. **Results and closure:** Which aggregates and tie behavior are shown, when are results hidden, what is the precise difference between closed and finally decided, and can a poll be reopened?
8. **Retention:** How long do anonymous/closed/orphaned polls persist, and how does deletion/cleanup work?
9. **Conditional evaluation:** Any-vs-all selected dates, multi-question dependencies, inactive historic answers and understandable rule editing.
10. **Additional vote modes:** Which types follow the MVP first, exact point-budget semantics, rankings, mixed-answer validation and visualization.
11. **Live facilitation:** Session control, projector view, joining, update performance, audience privacy and relation to ordinary asynchronous voting.
12. **Authentication/integration:** When does optional sign-in pass the Pareto benefit threshold? What data, if any, belongs in Google AppData, and what integration is worth maintaining?
13. **Accessibility and UI:** Final design tokens, color palette, locale defaults, focus behavior and informed handling of disabled questions.
14. **Technical operations:** Server persistence, data protection, quotas/abuse control, backup, environments, CI/CD, tests and deployment path.
15. **Brand:** Domain, public tagline and final design identity (logo accepted 2026-12-28) (product name: NoxPoll).

## 15. Decision register — current conversation baseline

The following separates **confirmed intent** from **deliberately open design details**. “Confirmed” means accepted during product discussion, not implemented.

| ID | Decision / direction | Status |
| --- | --- | --- |
| D-001 | Build an independent polling tool for the Facilitator Toolbox | **Confirmed** |
| D-002 | First MVP is Doodle-like asynchronous date/time scheduling | **Confirmed** |
| D-003 | Anonymous-first usage; login only where it materially helps | **Confirmed** |
| D-004 | Creator retains ownership and complete poll management authority | **Confirmed** |
| D-005 | Participant option suggestions: off, immediate, or host-approved | **Confirmed** |
| D-006 | Own votes editable; interim-result visibility set by host | **Confirmed** |
| D-007 | A poll may eventually contain multiple different question types | **Confirmed** |
| D-008 | Cumulative budget voting allows points to pile on one option | **Confirmed target** |
| D-009 | Individual conditional eligibility; disabled items stay visible and explained, prior answers remain editable, partial conditional inapplicability does not block submission | **Confirmed target** |
| D-010 | Aggregate-result-dependent rules are not required | **Deferred / not promised** |
| D-011 | Live audience polling and presentation must remain a feasible extension | **Confirmed direction** |
| D-012 | EasyTimer and NoxPoll remain independent; link first, richer integration only later | **Confirmed** |
| D-013 | Related EasyTimer CI/UX, with potentially green accent | **Confirmed direction; palette open** |
| D-014 | Name **NoxPoll** confirmed; `noxpoll.at` registered per Product Owner; PHP/JSON POC and gated FTPS committed, production approval and long-term architecture open | **Name/domain confirmed; release not approved** |
| D-016 | First pilot: named participant-by-date matrix and interim totals visible to all participant-link holders, with pre-vote disclosure | **Confirmed and merged (MVP-001D)** |
| D-017 | First pilot: no mandatory account/password to create or participate; still requires public-creation abuse safeguards | **Confirmed; limits open** |
| D-018 | Eight-character Base64url public ID at `/p/<id>` with independent 48-character management token | **Merged (URL-001)** |
| D-015 | Poll ending must not silently terminate or control an EasyTimer rundown, nor vice versa | **Confirmed** |

## 16. PO decisions — 2026-12-08 public pilot review

- Target: public pilot (de facto production), personally operated, free and noncommercial, real users and data without an SLA or guaranteed support. Currently the PO is the only user. Public reachability is not formal release approval.
- Follow the [cross-project product strategy](https://github.com/nox-vobiscum/nox-playbook/blob/af952b8d79f6223c4bb62996f916265d03f326db/PRODUCT_STRATEGY.md) for All-Inkl-first, lifecycle simplicity, free/login-free baseline, optional Google authentication and personal AppData where suitable, and shared design/operations. Shared polls and responses remain server-side; optional identity must not be required for baseline creation or participation. No free/premium distinction. Distinguish identity, authentication and visibility.
- Scheduling normally involves up to roughly 50 participants; anticipated future all-hands live surveys involve 200+ potential respondents, concentrated submissions and several simultaneous polls. These are use cases, not limits or benchmarks. Keep future live polling feasible without implementing it in MVP.
- DATE-01–07 (**past-date parts superseded on 2026-12-28, see section 18**): calendar dates are timezone-independent; past dates are valid. Default selection starts today and permits today/future dates; prefer an optional creation-calendar toggle to enable past dates if lean. The toggle is an input aid rather than persistent poll semantics; existing dates never become invalid merely through passage of time. Validate calendar dates on the server without a UTC past-date prohibition. Operational timestamps remain UTC; decide explicit timezone semantics when time slots are introduced. See NP-009 for implementation/verification.
- Preserve current pilot named results, disclosure, retention and login-free management/participation model. No new recovery/account features authorized.
- UI-DNA-001 evolves alongside functional development; see backlog and shared strategy. No requirement to wait for MVP acceptance before starting shared design work.

## 17. PO architecture decision — STORAGE-001 / CAPACITY-001 (2026-12-09)

**Accepted by the Product Owner, ARC-01 through ARC-10.** Strategic target before formal MVP release; not implementation approval. Current runtime remains JSON until a separately authorized transition.

| ID | Accepted decision |
| --- | --- |
| ARC-01 | MariaDB is the target persistence backend. |
| ARC-02 | PHP PDO without ORM. |
| ARC-03 | InnoDB and explicit utf8mb4; preserve exact case-sensitive identifiers. |
| ARC-04 | Separate databases and credentials per environment. |
| ARC-05 | Production database access restricted to localhost. |
| ARC-06 | Preserve existing product behavior and security invariants. |
| ARC-07 | Remove JSON poll persistence after successful transition; no permanent dual backend. Rate-limiter storage choice remains open. |
| ARC-08 | Prefer provider-managed regular database backups, conditional on isolated restore verification. |
| ARC-09 | Determine capacity limits from practical evidence; no unmeasured throughput promise. |
| ARC-10 | Do not implement future live functionality prematurely. |

Rationale: current global JSON snapshot and locking create avoidable lifecycle complexity and cross-poll contention. SQLite would replace file mechanics but retain a single-writer bottleneck. Included MariaDB/InnoDB and the available web PDO driver provide a stronger basis for independent concurrent polls without a new hosting provider. Migration and regression effort are real, but current owner-only usage offers a favorable transition window. No extra recurring cost anticipated; not a guaranteed capacity or recovery result. See [discovery evidence](PROJECT_STATUS.md#storage-001--capacity-001--discovery-checkpoint-2026-12-09) and the [shared hosting observations](https://github.com/nox-vobiscum/nox-playbook/blob/464fc92431d38b25286b6d47596ab4cebde0f066/infrastructure/ALL_INKL.md).

Design remains open: schema and transaction boundaries, limiter backend and scope, data migration vs explicitly approved discard, local/CI database setup, recovery objectives and exact capacity thresholds. Preserve atomic authorization/status/quota/vote operations, independent limiter accounting even on rejected or rolled-back votes, retention metadata and fail-closed behavior. Use targeted relational persistence, not a single SQL row containing the entire former snapshot. No new framework, speculative poll engine or live transport. Establish isolated staging first; validate connection, concurrency, integrity, recovery and release separation before production transition.

## 18. Current state and next product-design work

**As of 2026-12-08:** Experimental scheduling deployment is live; DEVENV-001 and MVP-001F are closed, and PR #19 integrated closure documentation. General pilot release remains open. See [project status](PROJECT_STATUS.md), [MVP contract](MVP_001.md) and [backlog](BACKLOG.md).

Update this file when product decisions are explicitly accepted or changed. Do not reinterpret proposals as commitments, and do not duplicate the same specification in the README or developer briefing.

## 18. PO decisions — 2026-12-28 UI redesign

- The create and poll page design is accepted as the first implementation step. [UI_DESIGN.md](UI_DESIGN.md) owns behaviour, answer settings, "online only", comments and the ranking rule; implementation state is in [PROJECT_STATUS.md](PROJECT_STATUS.md).
- The application no longer calls itself a POC. A later live-poll feature may be labelled as a proof of concept again.
- The host may edit title, description and location. Editing dates is not decided and awaits a design discussion.
- Login-free basic use remains unrestricted. Optional Google sign-in with Drive is a much later possibility that only makes handling easier.
- Deferred follow-ups (shared footer, contact address, legal review) are tracked in [BACKLOG.md](BACKLOG.md#po-direction-2026-12-28--open-follow-ups).
- The current logo (calendar sheet, three bars, tick) is current and accepted. This supersedes earlier statements that the logo is open.
- Public use of the name "Facilitator Toolbox" is undecided; the NoxPoll footer on `feature/ui-redesign` does not show it.
- **Past dates:** scheduling polls have no past dates; the current day is the first selectable one. This supersedes the past-date parts of the 2026-12-08 DATE decision. Its reason was retrospective queries (for example office attendance days, or who played at the skat club when).
- Retrospective queries become a later, separate tool inside NoxPoll, the "open date query" (NP-217): the creator asks for dates instead of offering them. It belongs with the other future poll types.
- "Today" is taken from the creator's device where possible.
- Selectable times in addition to dates are a medium-priority expansion (NP-218) and need a separate design discussion first.
