# EasyPoll — Developer Briefing

> **Status:** Initial collaboration and development contract, 2026-11-18. EasyPoll is a working title. The product is in the concept phase; no application architecture, deployment pipeline or runtime has been approved.

## 1. Purpose and authority

This is the primary onboarding and collaboration reference for human and AI contributors to EasyPoll. It records **how we work**, rather than duplicating detailed product requirements.

- [`../README.md`](../README.md) gives the concise product introduction and current public-facing project status.
- [`PRODUCT_VISION.md`](PRODUCT_VISION.md) owns detailed product decisions, MVP intent, future directions and unresolved questions. Do not duplicate those details here.
- Future backlog, changelog, ADR and release documents are to be introduced when needed, not presumed to exist.

**The Product Owner has final authority** over product behavior, priorities, scope, acceptance, architecture decisions and releases. An AI agent is a contributor, not a product owner. Its proposal, output or confidence is never a substitute for approval.

The repository is the durable project memory. The current source, decisions and verified deployment evidence outrank recollections from chats. Do not silently resolve contradictions: identify them and ask for direction.

## 2. Communication and language contract

- **Chat with the Product Owner: German.** Explain findings, tradeoffs, risks and next steps clearly and without unnecessary jargon.
- **Coding-agent task prompts: English.** Write bounded instructions with explicit scope, constraints, acceptance criteria and expected evidence.
- **Repository documentation: English.** This includes this briefing, design notes, ADRs, commit messages, technical instructions and code comments.
- **Code: English.** Use English for identifiers, comments, technical messages and test names unless an explicit existing convention requires otherwise.
- **Application languages: German and English.** User-visible copy should use localization rather than hardcoded language-specific UI text; changes require semantic parity across languages.
- Preserve agreed terminology consistently. Distinguish **poll**, **question**, **option**, **vote/response**, **host** and **participant**. Any final naming convention should be recorded with the product specification; avoid prematurely freezing the working brand name in technical contracts.
- When communicating complex implementation work, favor small, understandable steps. Provide exact paths, precise instructions and complete copy-ready files when requested. Avoid vague patch directions.

## 3. Collaboration contract: inspect, discuss, approve

The normal sequence is:

1. **Inspect the actual state:** repository, branch, HEAD, working tree, relevant files, documentation, open decisions and (when applicable) deployed system.
2. **State the IST:** summarize what is implemented and what remains unknown; separate observation, proposal and assumption.
3. **Clarify scope:** articulate the requested behavior, invariants, data impact, edge cases and acceptance criteria.
4. **Challenge the concept constructively:** examine simpler alternatives, operational cost, accessibility, privacy, maintenance and future extension points. Never treat an attractive idea as automatic implementation permission.
5. **Obtain explicit GO for implementation** of the defined increment.
6. **Implement only the approved change**, in the smallest coherent and reviewable slice; do not refactor unrelated areas.
7. **Verify** with focused tests first and proportionate regression, accessibility and manual checks.
8. **Review** the diff, actual behavior, documentation impact and outstanding risks. Present evidence, not just a claim that tests pass.
9. **Obtain separate authorization for committing and pushing**, unless the owner expressly authorized those actions in the same bounded request.
10. **Deploy to staging only with its own authorization**, verify the actual deployment; release to production only with a further, separate authorization and live verification.

Analysis, editing, commit, push, staging and production are separate gates. Permission for one never silently includes subsequent gates.

For a narrowly requested documentation-only change, the owner's explicit instruction may authorize creation and commit in one step; report precisely what was done. Never infer permission to deploy.

### Small-step and agent rules

- Prefer **one file or one coherent change per review step**, unless a small multi-file atomic change is necessary for correctness or expressly approved.
- Review the current file before proposing changes. Never fabricate an as-is state or copy from stale memory.
- A snippet is acceptable only when the replacement location is unambiguous. Otherwise provide a complete file or request the exact context.
- Preserve unrelated user edits. Never silently reset, stash, overwrite, stage, discard or force-push them.
- For uncertain, conflicting or consequential decisions, stop and ask. Label alternatives as proposals, not settled facts.
- Prefer reusable, token-efficient agent prompts that name the exact task and avoid dumping irrelevant context. Do not optimize token use at the expense of correctness or verification.
- Independent review is valuable for nontrivial changes. Reviewer and implementer should have clear, separate responsibilities where practical.
- An agent must report what it **actually inspected and executed**. Never claim local tests, browser checks or deployment verification without evidence.

## 4. Version control and source-of-truth hierarchy

Before any implementation, inspect at least the relevant repository contents and Git status. Where working locally, use the equivalent of:

```bash
git status --short
git branch --show-current
git rev-parse HEAD
git remote -v
git fetch --no-tags origin
```

Compare the active local branch to its remote before changing code. A fetch does not synchronize the working tree. Synchronize only with a safe, understood procedure and owner approval where necessary; do not blindly pull, merge, rebase or reset.

Source hierarchy:

1. **Current implementation and tests:** what the code presently does.
2. **Git history:** what was committed.
3. **Verified environments/CI runs:** what was deployed and actually checked.
4. **Approved product/architecture decisions:** what behavior is intended.
5. **Backlog and proposals:** what may happen in the future.
6. **Historical handovers and chats:** contextual evidence, never a replacement for current state.

When these disagree, investigate and make the conflict explicit. A successful commit, push or workflow trigger is not proof of a working deployment.

The project currently has a private GitHub repository with a `main` branch. A branching model, CI checks, staging and release pipeline are **not yet established**. Do not copy EasyTimer's or Planning Poker's pipelines by assumption.

## 5. Engineering principles

- **User value before technology.** KISS and YAGNI: choose the simplest sustainable design that satisfies approved requirements.
- **Small, working increments.** Each completed slice should leave the project understandable, testable and, once deployment exists, releasable.
- **Preserve behavior and data.** Avoid undocumented format changes, insecure migrations and regressions.
- **Modularity with purpose.** Create extension boundaries based on real use cases; do not build a generic framework for hypothetical combinations.
- **Reuse before introducing.** Check existing modules, design tokens and platform capabilities before adding files, dependencies or infrastructure.
- **Separate concerns.** Keep presentation and styling, domain rules, persistence, identity/permissions and transport appropriately distinct without premature abstraction.
- **Centralized styling.** Avoid inline CSS and ad hoc styling logic; use shared styles/tokens once the frontend structure is approved.
- **Security and privacy by design.** Never equate a participant's display name with authorization. Protect host administration and response editing appropriately; validate untrusted inputs server-side when a backend exists, and never expose secrets in repositories, URLs unintentionally, logs or reports.
- **Free-first operation.** Reuse existing hosting where sensible and avoid unnecessary recurring infrastructure cost. The exact technology and operational architecture remain open.
- **Independent tools.** EasyPoll must work without EasyTimer or Planning Poker. Shared visual principles and future interoperable data contracts are desirable; shared runtime dependencies are not presumed.

## 6. UX, accessibility and localization

- Prioritize **simple, low-friction default journeys**; progressively reveal advanced settings instead of burdening every host or participant.
- **Anonymous first, authentication when valuable:** do not create artificial login or premium gates. No-login usage still requires defensible ownership, access and abuse controls.
- Keep hosts in control and allow participant contribution within explicit settings. Explain the consequences of destructive or ambiguous actions.
- Preserve responsive layouts across mobile and desktop; use adequate touch targets, keyboard navigation, visible focus, semantic controls and accessible labels.
- Treat light/dark/system theme behavior and DE/EN parity as design goals. Coordinate visual language with EasyTimer (minimal icons, typography, layout and navigation) while preserving an independent product identity.
- Clearly distinguish available, disabled and conditionally unavailable controls. Where a condition disables an option, keep it visible with a human-readable explanation and allow earlier answers to be revised.
- Avoid unneeded motion, UI noise and complex navigation. Favor functional clarity over visual novelty.

Detailed product-specific UX behavior belongs in the future product specification, not as implied implemented functionality here.

## 7. Testing, evidence and definition of done

Testing should be proportional to risk, but never purely ceremonial.

- New or changed domain logic requires focused automated tests where practicable; critical vote counting, eligibility, permissions and identity rules deserve explicit positive, negative and regression coverage.
- UI changes require appropriate keyboard, focus, responsive, mobile, theme and language checks.
- Persistence, migration, authentication and deployment changes require dedicated safety and recovery checks.
- Run syntax/static checks appropriate to the actual chosen stack. Do not prescribe inherited Maven, Spring, WordPress or PWA commands before that stack is selected.
- Review diffs and whitespace. Record commands, results, unexecuted checks and residual risks.
- Automated tests do not replace Product Owner acceptance or verification of the real deployed app.

### Mandatory Definition of Done — no exceptions for development increments

A development increment cannot be declared complete or recommended for integration until **all** of the following are addressed:

1. **Documentation current:** update all relevant authoritative documents **in the same reviewed increment**, including user-facing README, specification/decision record, backlog/changelog if present, tests/deployment notes where affected. No silent drift or missing references.
2. **Tests current and consolidated:** add or adjust focused tests, execute the relevant available checks, report reproducible commands/results and identify unexecuted or missing coverage. Tests must use **isolated test data** and must never overwrite or delete real development/production records.
3. **Technical debt evaluated:** prefer fixing in-scope debt. Record each unresolved technical/security/operational limitation explicitly with impact, risk, next action and release blocking status in [`TECHNICAL_DEBT.md`](TECHNICAL_DEBT.md), once the register exists.
4. **Security and data preservation:** review permissions, data privacy, storage and migration impact; preserve owner data and unrelated changes.
5. **Review and approval:** inspect the cumulative diff and verification evidence, then obtain owner acceptance. Do not confuse a locally working demo with production readiness.
6. **Accurate delivery state:** report exact branch, commit(s), tests, uncommitted work, deployment evidence and remaining risks. Never describe an unverified release as shipped.

**No bypass by labeling an incomplete change “done”.** If a requirement cannot be met, report the blocker, leave the work clearly unfinished and request a decision; do not silently waive it. Tooling that produces one commit per file is not a waiver of reviewing the coherent final increment and its documentation together.

A development change is not done until its approved behavior is implemented, relevant verification is completed, regressions are considered, affected documentation is updated, and outstanding concerns are reported.

The final report for an increment should state: scope and decisions, changed files, checks and results, review findings, branch/commit/push status, deployment status where applicable, uncommitted/unrelated work and the next recommended action.

## 8. Documentation governance

Documentation is part of the product and its definition of done, not optional cleanup.

- Durable knowledge must live in the repository; a new contributor should be able to continue **without access to previous chats**.
- Give each permanent topic **one authoritative home**. Refer to it rather than reproducing diverging versions in multiple files.
- The `README.md` provides product orientation; this `docs/BRIEFING.md` owns work, language, review and delivery rules. [`PRODUCT_VISION.md`](PRODUCT_VISION.md) owns product decisions, MVP intent and unresolved product questions.
- Use a backlog for future work and unresolved requirements once created; do not record future intentions as delivered functionality.
- Use a changelog for meaningful delivered changes once created, distinguishing committed, deployed and released state.
- Significant architecture, data-model, security-boundary or deployment decisions should have a recorded rationale (for example an ADR once the project adopts that structure).
- **Every future development commit should carry its affected documentation updates in the same reviewed change.** Routine backlog/changelog upkeep within an approved change is part of the developer's work, not a separate excuse to defer documentation; it does not authorize product scope expansion or a commit.
- Keep documentation accurate: fix broken links, stale status claims and ambiguous references. Do not generate empty ceremony or numerous overlapping documentation files.

## 9. Boundaries and current unknowns

As of 2026-11-19, considering the experimental POC-001 source on `poc/initial-scheduling-reviewed` and the POC-001R review fixes on `fix/poc-001r-review`:

- **Confirmed product direction:** scheduling poll as MVP; longer-term mixed question types, cumulative point voting, personal conditional rules, optional live presentation and loose linking into the Facilitator Toolbox.
- **Not yet decided for production:** application framework, database and hosting implementation, exact auth/token design, storage lifecycle, long-term branching strategy, automated test stack and CI/CD. The POC's PHP/file-store choice is exploratory, not a permanent architecture commitment.
- **Experimental only:** a local PHP/vanilla-JS scheduling POC exists on a dedicated branch; see [`POC_001.md`](POC_001.md). This is not accepted MVP functionality or a release.
- **Open release blockers:** [`TECHNICAL_DEBT.md`](TECHNICAL_DEBT.md) records unresolved security, retention, reliability and hosting concerns. No public deployment is approved.
- **External references:** Doodle, EasyPoll.eu and Mentimeter are functional research references, not sources for copying proprietary code, branding, copy or distinctive design.

Do not turn planned capabilities into implementation claims. When future documents establish a decision or verified state, update this section or replace it with a concise authoritative reference.

## 10. Cold-start checklist for the next contributor

1. Read `README.md` and `docs/BRIEFING.md`.
2. Locate and read the currently authoritative product specification, backlog, architecture/ADRs and deployment instructions **if they exist**.
3. Inspect branch, repository files, relevant implementation, CI and deployments; state what could not be verified.
4. Summarize the requested change and its boundaries in German to the Product Owner.
5. Identify questions, acceptance criteria, smallest safe implementation slice and tests.
6. Obtain the appropriate GO for each stage.
7. Implement, verify, review, document and report without assuming permission for the next stage.

---

*This briefing consolidates transferable process and collaboration practices from the author's EasyTimer, RBS' Planning Poker and NOX-QUOTES projects. It deliberately omits their project-specific technology, release procedures and data models.*
