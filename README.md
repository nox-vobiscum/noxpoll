# NoxPoll

**Simple polls. Thoughtful decisions.**

NoxPoll is the selected product name for a free, independent polling tool being conceived as part of a **Facilitator Toolbox**. It aims to make group decisions simple: no advertising, no artificial premium tiers, and no sign-in requirement unless authentication provides a substantial benefit.

> **Status — experimental local POC (2026-11-20).** A working date-only scheduling prototype is proposed for integration; no production application has been deployed. NoxPoll is the selected brand. Technology, domain and release plan are not final.

## Starting point

The first MVP is **asynchronous group scheduling**, in the spirit of a straightforward Doodle-style availability poll. A host proposes dates or time slots, shares a link, and participants can respond **Yes / No / Maybe** without an account. The host retains control of the poll and can configure how participants contribute and whether interim results are visible.

The experimental PHP/vanilla-JS POC demonstrates the date-only core workflow, but is **not a complete or publicly released MVP**. Exact flows and edge cases are still being refined.

## Where it can grow

The longer-term product concept supports multiple questions of different types in one poll—for example, availability, location preferences and music requests. Potential additions include point allocation for prioritization, personally conditional questions and options, and facilitator-controlled live polling with a presentation view.

NoxPoll should remain useful **on its own**, whether a poll is answered over several days or used during a live event. It may also be linked from an EasyTimer workshop rundown. Deeper integrations, such as viewing poll results inside EasyTimer, are future possibilities, not current commitments.

The product direction favors low-friction defaults, a modular but modest design, and a visual language related to EasyTimer while keeping its own independent identity. The name does not require an “Easy” or “RBS” prefix.

## Documentation

Project knowledge is maintained in the repository rather than relying on past chats.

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

*“Best of all worlds, sharply consolidated” remains an internal design maxim, not a public claim. Domain, logo and tagline remain undecided.*

## Experimental local prototype

The prototype remains intentionally smaller than the product vision. Its visible brand and internal browser/storage identifiers now use NoxPoll naming. Browser preferences use `noxpoll-theme` and `noxpoll_lang`; participant response cookies use `noxpoll_v_`; the optional data-path environment variable is `NOXPOLL_DATA_PATH`. The default data file remains `var/polls.json`.

No compatibility migration is needed before the first public release: the Product Owner confirmed that no production legacy data exists. The new identifiers are used directly, with no legacy-key fallback.

From the repository root, with PHP 8.1+:

```bash
php -S 127.0.0.1:8088 -t public public/router.php
```

Run the isolated regression tests with `php tests/store.php`, `python tests/test_parallel_writes.py` and `python tests/smoke.py`. See [POC-001](docs/POC_001.md). No deployment is authorized.
