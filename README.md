# NoxPoll

**Simple polls. Thoughtful decisions.**

NoxPoll is the selected product name for a free, independent polling tool being conceived as part of a **Facilitator Toolbox**. It aims to make group decisions simple: no advertising, no artificial premium tiers, and no sign-in requirement unless authentication provides a substantial benefit.

> **Status (2026-12-28): public reachability, no MVP release.** [noxpoll.at](https://noxpoll.at/) and staging run `e73cd68`, an owner-operated scheduling prototype with disposable test data. A redesign is implemented on `feature/ui-redesign`, neither merged nor deployed. Legal review, backup lifecycle, remaining hosting/security gates and mobile/accessibility acceptance remain open. [Project status](docs/PROJECT_STATUS.md) owns current evidence; [the release record](docs/DEPLOYMENT.md#menu-status-release--2026-12-25) owns what is deployed.

## Starting point

The first pilot is **asynchronous date-only scheduling**, in the spirit of a straightforward Doodle-style availability poll. A host proposes calendar days, shares a link, and participants answer **Yes / If needed / No** (DE: **Ja / Wenn nötig / Nein**) without an account. The pilot deliberately shows the complete named response matrix to everyone with the participant link, including interim results; configurable visibility and participant-proposed options are future candidates.

The PHP/vanilla-JS application implements date-only scheduling, named results visible to link holders, management-link close/reopen and deletion, and short share URLs. The redesign on `feature/ui-redesign` adds an optional location, host-chosen answer settings (including "online only"), comments, date ranking, editing of the poll details and imprint/privacy pages; see [UI design](docs/UI_DESIGN.md). The intended pilot is initially only two or three real polls, but public creation still requires abuse and privacy safeguards. It is **not a complete or released MVP**.

## Where it can grow

The longer-term product concept supports multiple questions of different types in one poll—for example, availability, location preferences and music requests. Potential additions include point allocation for prioritization, personally conditional questions and options, and facilitator-controlled live polling with a presentation view.

NoxPoll should remain useful **on its own**, whether a poll is answered over several days or used during a live event. It may also be linked from an EasyTimer workshop rundown. Deeper integrations, such as viewing poll results inside EasyTimer, are future possibilities, not current commitments.

The product direction favors low-friction defaults, a modular but modest design, and a visual language related to EasyTimer while keeping its own independent identity. The name does not require an “Easy” or “RBS” prefix.

## Documentation

Project knowledge is maintained in the repository rather than relying on past chats.

- **[Current project state](docs/PROJECT_STATUS.md)** — merged evidence and chat-to-repository reconciliation.
- **[Backlog](docs/BACKLOG.md)** — deferred ideas, UX follow-ups and unfinished work.
- **[MVP pilot acceptance](docs/MVP_001.md)** — binding scope and release gates.
- **[Product vision and decisions](docs/PRODUCT_VISION.md)** — authoritative product goals, confirmed decisions, MVP boundaries, future directions and open questions.
- **[Developer briefing](docs/BRIEFING.md)** — collaboration rules, language conventions, repository authority, testing expectations and approval gates.
- **[UI design](docs/UI_DESIGN.md)** — look and behaviour of the create and poll pages, ranking rule and mockups.
- **[POC-001 record](docs/POC_001.md)** — historical scope, test and Windows verification evidence.
- **[Technical debt register](docs/TECHNICAL_DEBT.md)** — open release blockers and risk boundaries.
- **[Deployment guide](docs/DEPLOYMENT.md)** — manual Owner/SHA-bound production release (see the current staging and production release record), poll storage installation and historical deployment evidence.

The product vision owns **what and why**; the developer briefing owns **how we work**. Further documents are added only when needed.

## Related tools

- [EasyTimer](https://easytimer.at/) — workshop rundown planning and timeboxing.
- [RBS' Planning Poker](https://planning-poker.at/) — collaborative estimation.

NoxPoll is an independent project. Other polling tools are used only as functional research references; no proprietary code, branding, copy or distinctive design is to be reused.

---

*“Best of all worlds, sharply consolidated” remains an internal design maxim, not a public claim. The public tagline remains open.*

## Experimental local prototype

The prototype remains intentionally smaller than the product vision. Browser preferences use `noxpoll-theme` and `noxpoll_lang`; participant response cookies use `noxpoll_v_` and carry the participant code; the optional data-path environment variable is `NOXPOLL_DATA_PATH`. The default data file is `var/polls.json`.

No compatibility migration is needed before the first public release: the Product Owner confirmed that no production legacy data exists. The new identifiers are used directly, with no legacy-key fallback.

Use Ubuntu/WSL2 with VS Code Remote WSL, with PHP 8.1+, Python 3 and Node.js available inside Linux (see the [contributor workflow](docs/BRIEFING.md#current-development-workflow)). From the repository root:

```bash
# once, for a new local installation only; never overwrites existing polls
[ -e var/polls.json ] || echo '[]' > var/polls.json
php -S 127.0.0.1:8088 -t public public/router.php
```

Then open `http://127.0.0.1:8088/`. Without `var/polls.json`, poll pages, creation and voting answer with HTTP 503; NoxPoll never creates or re-initializes it itself ([storage rules](docs/DEPLOYMENT.md#first-installation-of-poll-storage)).

Run the existing checks directly in Linux as listed in the [contributor workflow](docs/BRIEFING.md#current-development-workflow). The existing Windows runner `tests/run-all.cmd` and [Windows verification history](docs/POC_001.md) remain available as historical/fallback material; DEVENV-001 supersedes the former Windows setup work without fixing its portability issues. The [FTPS activation gate](docs/DEPLOYMENT.md) remains separate.
