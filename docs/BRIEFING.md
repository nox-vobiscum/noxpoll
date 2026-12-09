# NoxPoll — Developer Briefing

> **Current status (2026-11-30):** Experimental PHP scheduling POC deployed, not MVP-released. DEVENV-001 is complete; the reviewed MVP-001F package is integrated, deployed and target-host accepted with explicit PO exceptions, formally PO-closed on 2026-11-30. See [current state and authoritative evidence](PROJECT_STATUS.md#mvp-001f-final-acceptance-consolidation-2026-11-30).

## 1. Purpose and authority

This is the primary onboarding and collaboration reference for human and AI contributors to NoxPoll. It records **how we work**, rather than duplicating detailed product requirements.

- [`../README.md`](../README.md) gives the concise product introduction and current public-facing project status.
- [`PRODUCT_VISION.md`](PRODUCT_VISION.md) owns detailed product decisions, MVP intent, future directions and unresolved questions. Do not duplicate those details here.
- [PROJECT_STATUS.md](PROJECT_STATUS.md), [BACKLOG.md](BACKLOG.md), [TECHNICAL_DEBT.md](TECHNICAL_DEBT.md) and [DEPLOYMENT.md](DEPLOYMENT.md) own current evidence, deferred work, risks and delivery procedures. Introduce further documents only when needed.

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

**Current-state update (2026-11-30):** Use the Linux workflow below; retain the Windows runner and historical evidence. Feature branches/PRs and the gated FTPS workflow exist. [PROJECT_STATUS.md](PROJECT_STATUS.md#mvp-001f-final-acceptance-consolidation-2026-11-30) owns MVP-001F formal closure and review/local evidence; [DEPLOYMENT.md](DEPLOYMENT.md) owns deployment/hosting/acceptance results; [TECHNICAL_DEBT.md](TECHNICAL_DEBT.md#mvp-001f-accepted-residual-risks-2026-11-30) owns PO-accepted residual risks. No further infrastructure investigation/provider request now. General MVP release gates and separate action authorizations remain in force.

### Current development workflow

DEVENV-001 is complete. Work inside Ubuntu/WSL2 with VS Code Remote WSL, opening the Linux checkout from the WSL terminal (`code .`). Ensure `php`, `python3`, `node` and `npm` resolve inside Linux; do not use Windows executable/PATH workarounds as the current workflow. Follow the [verified environment and migration checkpoint](PROJECT_STATUS.md#devenv-001-and-mvp-001f-local-verification); exact versions and detailed PASS evidence live there only. No new runner or dependencies are required.

From the repository root, initialize `var/polls.json` with exactly `[]` only for a genuinely new local installation; never overwrite existing poll data. See [storage initialization rules](DEPLOYMENT.md#first-installation-of-poll-storage). Start the local HTTP server as described in [README.md](../README.md#experimental-local-prototype). Existing checks can be run directly in Linux:

```bash
php -l public/index.php
php -l public/router.php
php -l src/store.php
node --check public/assets/app.js
php tests/store.php
python3 tests/test_parallel_writes.py
python3 tests/smoke.py
python3 tests/test_deploy_package.py
python3 tests/test_release_workflow.py
git diff --check
git status --short --branch
```

Choose checks proportionate to the approved change and applicable gates. A documentation-only correction needs factual/reference/scope review and `git diff --check`, not repetition of an already successful runtime regression suite solely because prose changed. Report checks actually run separately from historical or PO-provided results.

The former Windows PHP verification exception is no longer needed. Keep `tests/run-all.cmd` unchanged and preserve [historical Windows evidence](POC_001.md). NP-301/NP-305 are superseded by the environment migration, not resolved Windows portability defects. The accepted shared contracts were consulted for this package; [alignment status](PROJECT_STATUS.md#shared-standard-alignment) records that central v1.0 is not yet approved for adoption. This correction performs no formal adoption.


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
- **Independent tools.** NoxPoll must work without EasyTimer or Planning Poker. Shared visual principles and future interoperable data contracts are desirable; shared runtime dependencies are not presumed.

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

### Mandatory Definition of Done — all development increments

An increment may be considered ready for integration only when these are addressed in the same reviewed change:

1. **Documentation synchronized:** update the authoritative README, specifications, test instructions, debt register and relevant backlog/changelog if present.
2. **Tests current and executed:** add/update focused tests, run proportionate regression, report commands, results and unexecuted coverage. All tests must isolate test data from real polls.
3. **Technical debt explicitly assessed:** remove debt in-scope where practical; for residual debt specify impact, mitigation, next action and release-blocking status in [`TECHNICAL_DEBT.md`](TECHNICAL_DEBT.md).
4. **Security and data safety reviewed:** protect permissions, private tokens, storage and unrelated developer data.
5. **Review and acceptance recorded:** distinguish functional acceptance, technical review, independent review and production approval.
6. **Delivery evidence accurate:** report branch/commit, tested platforms and environment, remaining risks and whether integration/deployment actually happened.

Never waive a requirement silently. Unmet checks mean an open review finding, not a completed DoD.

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

As of 2026-11-25, with the experimental date-only POC deployed to `noxpoll.at` but not released as MVP:

- **Confirmed product direction:** scheduling poll as MVP; longer-term mixed question types, cumulative point voting, personal conditional rules, optional live presentation and loose linking into the Facilitator Toolbox.
- **Implemented on `main` and deployed experimentally, not release-approved:** PHP/vanilla-JS scheduling, NoxPoll branding, named results matrix, short URLs, deletion, retention, capacity and rate limits, fail-closed storage, local tests, and a gated deployment workflow. See [PROJECT_STATUS.md](PROJECT_STATUS.md).
- **Still open:** privacy/legal information, backup lifecycle and target-host recovery, hosting hardening and target-host concurrency, mobile/keyboard acceptance and the remaining release gates. See [MVP_001.md](MVP_001.md), [TECHNICAL_DEBT.md](TECHNICAL_DEBT.md), and [BACKLOG.md](BACKLOG.md).
- **Historical POC evidence:** [POC_001.md](POC_001.md) keeps older Windows test and review notes; old easyPoll identifiers have been replaced without a production legacy migration.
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
