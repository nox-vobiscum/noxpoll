# EasyPoll (working title)

**Simple polls. Thoughtful decisions.**

EasyPoll is the working title for a free, independent polling tool being conceived as part of a **Facilitator Toolbox**. It aims to make group decisions simple: no advertising, no artificial premium tiers, and no sign-in requirement unless authentication provides a substantial benefit.

> **Status — concept and experimental local POC (2026-11-19).** A working asynchronous scheduling proof of concept exists on the `poc/initial-scheduling` branch; it has not been approved or deployed as a public application. Product name, technology, domain and release plan remain open.

## Starting point

The first MVP is **asynchronous group scheduling**, in the spirit of a straightforward Doodle-style availability poll. A host proposes dates or time slots, shares a link, and participants can respond **Yes / No / Maybe** without an account. The host retains control of the poll and can configure how participants contribute and whether interim results are visible.

The experimental implementation demonstrates this workflow locally; it is **not a shipped or accepted MVP**. Exact flows and edge cases are still being refined.

## Where it can grow

The longer-term product concept supports multiple questions of different types in one poll—for example, availability, location preferences and music requests. Potential additions include point allocation for prioritization, personally conditional questions and options, and facilitator-controlled live polling with a presentation view.

EasyPoll should remain useful **on its own**, whether a poll is answered over several days or used during a live event. It may also be linked from an EasyTimer workshop rundown. Deeper integrations, such as viewing poll results inside EasyTimer, are future possibilities, not current commitments.

The product direction favors low-friction defaults, a modular but modest design, and a visual language related to EasyTimer while keeping its own identity.

## Documentation

Project knowledge is maintained in the repository rather than relying on past chats.

- **[Product vision and decisions](docs/PRODUCT_VISION.md)** — authoritative product goals, confirmed decisions, MVP boundaries, future directions and open questions.
- **[Developer briefing](docs/BRIEFING.md)** — collaboration rules, language conventions, repository authority, testing expectations and approval gates.
- **[POC-001 technical reference](docs/POC_001.md)** — actual prototype scope, local start and test commands.
- **[Technical debt register](docs/TECHNICAL_DEBT.md)** — known limits, release blockers and mitigations.

The product vision owns **what and why**; the developer briefing owns **how we work**. Implementation, architecture, backlog and release documentation will be added only when needed.

## Related tools

- [EasyTimer](https://easytimer.at/) — workshop rundown planning and timeboxing.
- [RBS' Planning Poker](https://planning-poker.at/) — collaborative estimation.

EasyPoll is an independent project. Other polling tools are used only as functional research references; no proprietary code, branding, copy or distinctive design is to be reused.

---

*“EasyPoll” and “Best of all worlds, sharply consolidated” are provisional working language, not final public branding or claims.*

## Run the experimental POC

Requires PHP 8.1+ and a local terminal in the repository root:

```bash
php -S 127.0.0.1:8088 -t public public/router.php
```

Open `http://127.0.0.1:8088/`. Run the isolated storage regression test with `php tests/store.php`, the 20-process writer regression with `python tests/test_parallel_writes.py`, and the HTTP smoke test with `python tests/smoke.py`; see [POC-001](docs/POC_001.md) for checks and prerequisites. **Do not deploy this POC publicly:** security, retention, recovery and capacity limits remain unresolved.
