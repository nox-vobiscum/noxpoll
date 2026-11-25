# NoxPoll

**Simple polls. Thoughtful decisions.**

NoxPoll is the selected product name for a free, independent polling tool being conceived as part of a **Facilitator Toolbox**. It aims to make group decisions simple: no advertising, no artificial premium tiers, and no sign-in requirement unless authentication provides a substantial benefit.

> **Status — experimental pilot under development (2026-11-23).** The PHP date-only prototype, named results matrix and short `/p/<id>` URLs are merged into `main`; no live production service or final MVP acceptance is claimed. The domain `noxpoll.at` was reported registered; hosting, privacy, deletion and operational safeguards remain outstanding. See [project status](docs/PROJECT_STATUS.md).

## Starting point

The first pilot is **asynchronous date-only scheduling**, in the spirit of a straightforward Doodle-style availability poll. A host proposes calendar days, shares a link, and participants answer **Yes / If needed / No** (DE: **Ja / Wenn nötig / Nein**) without an account. The pilot deliberately shows the complete named response matrix to everyone with the participant link, including interim results; configurable visibility and participant-proposed options are future candidates.

The PHP/vanilla-JS POC implements date-only scheduling, a named participant-by-date results matrix visible to link holders, management-link close/reopen and short share URLs. The intended pilot is initially only two or three real polls, but public creation still requires abuse and privacy safeguards. It is **not a complete or publicly released MVP**.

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
- **[POC-001 test and scope reference](docs/POC_001.md)** — local execution, tested behaviors, limitations, and Windows verification.
- **[Technical debt register](docs/TECHNICAL_DEBT.md)** — open release blockers and risk boundaries.
- **[Deployment guide](docs/DEPLOYMENT.md)** — prepared main-path-filtered FTPS workflow and production safety gate.

The product vision owns **what and why**; the developer briefing owns **how we work**. Implementation, architecture, backlog and release documentation will be added only when needed.

## Related tools

- [EasyTimer](https://easytimer.at/) — workshop rundown planning and timeboxing.
- [RBS' Planning Poker](https://planning-poker.at/) — collaborative estimation.

NoxPoll is an independent project. Other polling tools are used only as functional research references; no proprietary code, branding, copy or distinctive design is to be reused.

---

*“Best of all worlds, sharply consolidated” remains an internal design maxim, not a public claim. Domain `noxpoll.at` is reported registered; logo and public tagline remain open and live hosting is not verified.*

## Experimental local prototype

The prototype remains intentionally smaller than the product vision. Its visible brand and internal browser/storage identifiers now use NoxPoll naming. Browser preferences use `noxpoll-theme` and `noxpoll_lang`; participant response cookies use `noxpoll_v_`; the optional data-path environment variable is `NOXPOLL_DATA_PATH`. The default data file remains `var/polls.json`.

No compatibility migration is needed before the first public release: the Product Owner confirmed that no production legacy data exists. The new identifiers are used directly, with no legacy-key fallback.

From the repository root, with PHP 8.1+, after creating the local poll storage `var/polls.json` with the content `[]` once (NoxPoll never creates or re-initializes it automatically; see [POC-001](docs/POC_001.md) and [deployment documentation](docs/DEPLOYMENT.md#first-installation-of-poll-storage)):

```bash
php -S 127.0.0.1:8088 -t public public/router.php
```

Windows: run `tests/run-all.cmd` in an external `cmd` terminal when PHP is unavailable on the VS Code/PowerShell PATH. It runs seven isolated syntax and regression checks. See [POC-001](docs/POC_001.md) for individual tests and [deployment documentation](docs/DEPLOYMENT.md) for the separate FTPS activation gate.
