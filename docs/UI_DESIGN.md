# NoxPoll — UI design: create, vote and results

**Status:** accepted by the Product Owner on 2026-12-28 as the first implementation step. Fine-tuning follows after it. Released on 2026-12-28 ([status](PROJECT_STATUS.md#ui-redesign-2026-12-28)). This document owns the look and behaviour of the create page and the poll page. Product scope stays in [PRODUCT_VISION.md](PRODUCT_VISION.md), delivery rules in [BRIEFING.md](BRIEFING.md).

## Reference mockups

The repository keeps mockups of the **current implementation** only. All other previews and concepts are ephemeral: after implementation the Product Owner is asked for each one whether to persist it, outside the repository in the dedicated archive folder (shared preview rule P-017). PO decision of 2026-12-28.

**Deviation from P-017:** the shared rule (not yet released) keeps all previews outside project repositories. NoxPoll keeps the mockups of the current implementation in the repository on the Product Owner's instruction.

| File | Role |
| --- | --- |
| [mockups/experiment/results.html](mockups/experiment/results.html) | Current poll page, host view with drawer. `?theme=dark` |
| [mockups/experiment/create.html](mockups/experiment/create.html) | Current create page. `?theme=dark` |

The earlier fallback design and its viewport switcher were discarded on 2026-12-28 (not archived; Git history keeps them).

The two current mockups are static, self-contained snapshots generated from the application with sample data (stylesheet and scripts inline, German, light or dark). Interaction in the browser works as in the application; saving, navigation, language switching and everything else that needs the server does not. They show one state each: an open poll with responses, and an empty create form. Regenerate them when the pages change. Their inline styles and scripts are not allowed in the application (CSP).

## Frame (keep as live on noxpoll.at)

- Application header with brand, "New poll" link and menu (language, appearance, About, FAQ).
- **Switching the language never reloads the start page or a poll page** (PO requirement, confirmed 2027-01-02): typed text, chosen dates, answers and comments stay, even if the request fails. Only info and error pages, which hold no input, follow a plain link. `tests/language_browser.mjs` covers this.
- Shared Toolbox footer (PO decision 2026-12-28): "Toolbox:" with easyTimer, NoxPoll and Planning Poker (favicons, grey until hover, current app in accent colour), then credit, Imprint and Privacy. One line on wide screens; on phones the label is dropped and the footer uses two to three short lines. The heart is a Unicode character in the text colour. The copyright year follows the current date in Vienna. FAQ and About are in the menu only. The name "Facilitator Toolbox" is not shown. Links to the other two apps and the two external credit sites open in a new tab. Internal links stay in the current tab.
- Shared landing page top (PO decision 2026-12-28, common to easyTimer, NoxPoll and Planning Poker): transparent header with a bottom line, content up to 1152 px, logo 32 px, name 26 px (22 px on phones) followed by a dot in the accent colour. Below it, centred and in English in either interface language: the slogan "Great minds think alike." (43 px, 28 px on phones, weight 750) and "Calendars don’t." as the second line (18 px, 16 px on phones, weight 400, muted). Below 360 px the slogan shrinks with the window so it keeps one line. The main heading (`h1`) "Terminumfrage erstellen" / "Create a date poll" is the bold start of the explanation line inside the create card ("Pick dates, share a link …", translated), left-aligned above the form (PO decision 2027-01-01, NP-225: the slogan stays the visual hero; it was replaced once for search engines and brought back the same day, so do not replace it). No eyebrow line. On wide screens up to 760 px high only the vertical spacing is tighter. The poll page keeps its 1320 px header width to match its content. Start page, FAQ and About have their own browser title and description in both languages; the language switch updates them.
- No "POC" or "Proof of concept" wording anywhere in the application.
- DE and EN in full parity. Light, dark and system theme.

## Desktop target

Room to breathe comes before fitting everything on one screen (PO decision 2027-01-01, replaces the earlier target of ten dates in 1366×650). A poll with five dates still shows its save button without scrolling in a 1536×800 window; longer polls and lower windows scroll. No horizontal page scrolling from 320 px upwards.

## Create page

1. **What is it about?** Title, description (optional), location (optional free text, max 160), then switches:
   - "Allow 'If needed' as an answer" (default on)
   - "Participants may answer 'online only'" (default off)
     - "Prefer on site" (only shown while the previous switch is on, default off), with an **i** button that opens the explanation on click: two "online only" answers weigh as much as one "No"; an online-only day comes first only when more people would be missing on site.
2. **Which dates work?** Five-week calendar starting with the current week, paged by five weeks, with a "Today" button next to the arrows that returns to the current weeks (disabled while they are shown), month labels (small, turned upright at the left edge of their day), a very faint tint on Saturdays and Sundays (no tint by month, so that shading only ever means weekend). Drag to select with mouse or pen, click for touch and keyboard. A weekday header selects the visible column. Neighbouring days join visually. 1–24 dates, none in the past: the current day on the creator's device is the first selectable one. The server accepts that device date if it is at most one day away from its UTC date, otherwise UTC counts; it is sent with the form and not stored.
   - Selected days appear grouped by month. Each has its name (click removes it) and a ring **○** ("takes place online only"). Online-only days are blue in the calendar. This works independently of the participant switch.
- Footer bar: what is still missing, or "All set", plus what it costs each participant ("10 dates, 1 online only · everyone gives 10 answers"), and the create button.

### Times (NP-218)

- The switch "Ask about times" (default off) sits below "online only". Off means whole days, exactly as without the feature; typed times are kept in this tab.
- On: a block below the calendar takes the times **once for all days**. Start is required, end is optional and on the same day ("14–18 Uhr", "ab 19 Uhr"). Below it each day has its own row, where times can be added or removed; "same as all days" undoes that.
- A day without a time is called "ohne feste Uhrzeit" / "no set time", never "all day". A day has times or no set time, not both.
- At least one time is needed. At most 24 days, 8 times per day and 40 dates. A typed time that was not added stops the form once.
- "Online only" (the ring) applies to the day and all its times.

### Explanation below the form (NP-226)

- Start page only, after the complete form: three steps, "Good to know", four folded questions and a link to the FAQ. Plain text on the page background; the form stays the only card and keeps its position.
- The footer bar of the form is part of the card, not sticky, so it scrolls away with the form.
- Every statement must be covered by the FAQ or privacy text in `src/info.php`; change both together.

## Poll page

### Result field (top)

Tinted field, no coloured side bar. Green if the favourite has no "No", very soft amber otherwise. Three lines: "In the lead · N answers", the favourite date, one dot per person. The dots stand alone; the FAQ explains them and screen readers get the sentence.

**One favourite only** (PO decision 2027-01-01): on a tie it is the earliest date, and "+N equally good" next to the dots says that it is not the only one. Few answers on many dates otherwise named most of the poll as favourites. The list, the calendar and the table mark the same single date.

The whole field is the button; a chevron shows it. Opened, it says "All N can" or "N of M can", how many of them online only, who cannot, "N comments to consider" on its own line, and all other dates in ranking order, equally good ones outlined. It starts closed and stays open while answering.

Open answers are shown apart from "No": while anyone included has not answered, the details say "N of M confirmed" and "K open" instead of "All N can". The other dates count all included people and name their open answers.

The field follows the visitor's selection **immediately**. While unsaved it has a dashed border and says so.

### "Vote now" card (left)

- The name field sits at the top, prefilled when this browser already voted (editable). The host chooses who has to attend in the table only.
- Phones: name, code entry, views, dates, one below the other. Wider screens: the code entry (or "saved") stands beside the heading, the views beside the name.
- Views in this order: **Chronological** (default, also without JavaScript), **Best first**, **Calendar**.
- One row per date: date, result bar, count, answer buttons. The bar segment of the own answer is outlined.
- The answer buttons form one tinted lane headed "Your answer →" with the labels Yes / If needed / No, and **Online** in its own slightly separated column.
- A second click on the chosen answer takes it back.
- "Online" says *how*, "If needed" says *whether*: they combine. Choosing online on an open or declined date also sets Yes. "No" switches online off. On a host's online-only day the ring is fixed.
- Rows keep their place while answering. Only Best first re-sorts, when the attendance filter changes, with a visible movement. Saving reloads the page in the default view.
- Keyboard: J = yes, W = if needed, N = no, O = online.
- Below the list: comment (optional, max 200, visible to everyone), "× N open to 'No'" (only while some are answered and some open), save button.

**With times (NP-218):** the times stand below their day, smaller and in 80 % of the text colour, so the day leads. A day with several times has a heading with dashed buttons that answer all its times at once; a second click takes them back. "Best first" lists single dates with day and time. The calendar shows the best time of each day, and a click shows the times of that day below it. The result names day and time. If the clock of the device differs from the time zone of the poll on any of its days, a note says so; times are never converted.

### "Who can when" card (right)

With times and more than ten dates the table starts with the six best, in chronological order; "Show all" opens the rest. The selection follows the stored answers, so columns do not jump while answering.


- Own row "Du / You" is there from the start, so nothing shifts while answering.
- One column per date, one row per person, with tile spacing of 4 px horizontal and 3 px vertical.
- The favourite column gets a closed frame with a filled head, the same favourite as in the result field.
- Tiles: ✓ green, ? amber, × red, ○ blue (online), ○? amber with a blue outline, · open.
- **Host only, open and closed:** clicking a name means "has to attend" and changes the favourite in the host's view. It is a way to compare combinations; nothing is stored and participants neither see the control nor the result of it. While the poll is open, the host's own row is not selectable. Keyboard focus stays on that person. Comments are listed below the table with the name.

### Phones

Phones scroll anyway, so up to 560px the poll page gets more air (rows, cards, comments) and the comment list is never cut into its own scroll area. Comments are separate blocks with the name on its own line. Long names end with an ellipsis in the table and stay complete in the comments. The retention note with its FAQ link sits below the board, not next to the poll title.

### Live updates (NP-109)

- An open, visible poll page asks for news every 5.6 to 8.4 seconds, a hidden one not at all. Returning to the tab asks at once. Everyone with the link gets the updates.
- New answers appear silently in result, bars, table and comments. A toast at the top says "1 new answer" for 4 seconds; further answers in that time are added up. The new row glows and fades within 3 seconds, or is tinted for 3 seconds with reduced motion.
- Changed answers stay unmarked. A withdrawn answer disappears and the existing note counts it. Whoever is watching can therefore see whose row went away.
- The form, its draft, the order of the rows, keyboard focus, scroll position and the host's "must attend" selection are never changed by an update.
- A lasting notice at the bottom with "Reload" says that the poll was closed or reopened, or that the own answer was changed in another window or on another device. A deleted poll has no "Reload". Saving is blocked while the poll is closed or deleted.
- Failures are not shown; the page asks again after 30, 60 and 120 seconds.
- Title, description and location are not updated live.

### Unsaved answers

Name, answers and comment that are not saved yet stay in sessionStorage of the tab and come back when the visitor returns to the poll; a successful save drops them. They are filled in only while the server recognises the same stored answer in the same state; otherwise (vote cookie gone, answer changed elsewhere) the stored values stay and the draft is offered with "Use it" and "Discard". Deleting a poll removes its entries from the deleting tab. The create page shows "Back to the poll" once a poll has been seen in the tab.

### Participant code and withdrawing an answer

- Every new answer gets a code such as `K7QM-4XPD` (capital letters and digits without 0/O and 1/I). When a code is issued, an overlay shows it large with a copy button and the explanation; it opens once and closes with its button or Escape. After that, and after later changes, it stands above the form with a copy button; on later visits in the same browser it is below the form. "What is the code for?" opens the explanation; below the form it shares one line with "Delete my answer", and only one of the two is open at a time. Only the owner of the answer sees it, not the host. That box pushes the save button down once, right after saving.
- A browser without an own answer offers "Already voted? Enter your code" as an outlined button beside the heading (below the name on phones) as soon as somebody has answered. Case, hyphen and spaces do not matter. The code opens the own answer for changing and deleting.
- "Create your own poll" is a plain text link below the actions of the own answer, above the visibility notice (NP-227). It appears while the poll is open and this browser has an answer, never in the host view, and moves nothing above it.
- "Delete my answer" opens a warning and needs a second click. It works while the poll is open, also for answers without a code.
- Everyone sees "1 answer was withdrawn" below the comments: a counter without name or time.
- Answers saved before codes existed keep their long browser secret and have no code.

### Sharing and administration

Both are secondary, also for the host, and must not push result or board down.

- Only sharing stays on the page: **Copy participant link** as a small action in the poll title row, for everyone. On phones it is a share icon beside the title that opens the system's share sheet; where there is none, it copies. There is no share block below the board.
- All host administration lives in a side drawer, the Facilitator Toolbox pattern (Planning Poker round history, EasyTimer Facilitator Panel): private host link with its keep-it-safe warning and copy, close/reopen, delete with `DELETE` confirmation.
- From 1000 px wide the drawer opens from an edge tab on the right ("Manage"), which does not cover content; below that from a header button. Scrim, rounded left corners, heading, close button; Escape and scrim close it; focus moves in and back; modal dialog.
- Right after creation a small filled hint in the title row says "Poll created — save your host link now" and opens the drawer. A failed host action reopens the drawer with its message.
- Without JavaScript the same controls are rendered below the board. The delete page of an expired poll is unchanged.
- No URL is visible on the page by default; if the clipboard refuses, the copy action shows the link.
- The "answers saved" confirmation stands in the heading of the "Vote now" card. The visibility notice is the last, small line of that card.

### Spacing

- All distances on the poll and create pages are multiples of one step, `--u` in `styles.css`; `--row` is the height of a date row, `--cell` of an answer button.
- The step follows the window: 5 px by default and on phones, 4.25 px in desktop windows up to 900 px high, 3.5 px up to 700 px. Phones have the tallest rows. Touch devices keep targets of at least 40 px, 44 px for most controls.

### Link previews

Shared links show `public/assets/share.png` (1200×630, only logo and name, because messengers often show it as a small square; raise `?v=` in `public/index.php` when it changes, since they keep known images), the poll title and a short invitation in the page language. The poll description, names and answers are left out. The Apple touch icon fills the whole square because iOS rounds it itself; transparent corners turned white in messengers.

### Search engines

- Every `/p/…` response and every address with a `manage` parameter sends `X-Robots-Tag: noindex`, including errors and redirects. `robots.txt` does not block `/p/`, because crawlers could then not read that header. Link previews are unaffected.
- Unknown polls and unknown addresses answer 404 with the same page as before. An expired poll opened with its host link stays 200, since it can still be deleted there. On poll pages the language switch loads its texts from `/?i18n=1` and therefore works for unknown polls too; on other unknown addresses it leads to the start page of that language.
- Every page outside `/p/…` has one address per language (NP-228): `/de/` and `/en/` for the start page, `/de/faq/`, `/en/about/` and so on for the info pages. `/` redirects temporarily (302) by the language cookie, German without one. The addresses used before (`/?lang=en`, `/?page=faq&lang=de`) and spellings without the last slash redirect permanently (301). All of these answers carry `no-store`, so browsers do not remember them and a way back stays open. A submitted form is never redirected; old addresses still accept it.
- Poll links stay without a language in the path and keep `?lang=`. Opening a language address stores the language only if it differs from the stored one, so a poll created on `/en/` opens in English, and a German first visit sets no language cookie.
- Start page, About and FAQ name these addresses as canonical, hreflang, `og:url` and in the sitemap. `x-default` is `/` for the start page and the German address for About and FAQ. Imprint, Privacy, polls, error pages and all of staging have no canonical.
- A new page for search engines belongs in `public/sitemap.xml` as well; `tests/smoke.py` compares the sitemap with the canonical addresses.

### Back from the info pages

- FAQ, About, Imprint and Privacy have one button that scrolls along: back to the last viewed poll, or back to the new poll when the visitor came from the create page. Without a page viewed before, it leads to the start page. It stays while moving between info pages and follows the language switch.
- The create page keeps everything entered (title, description, location, switches, dates, online days) in sessionStorage and restores it. The draft is dropped once the poll is created.
- The button target lives in sessionStorage of the tab, so a host returns with host rights. The manage token never appears in server-rendered info pages. Without JavaScript the server session offers the way back without the token.

### Imprint and privacy

- Own pages in DE and EN (`/de/imprint/`, `/en/privacy/`). The imprint holds the disclosure that section 25 of the Austrian Media Act requires. They are linked in the menu and in the footer, so they stay reachable without JavaScript, where the menu does not open.
- The menu information block follows EasyTimer: two columns, About | FAQ and Imprint | Privacy.
- The texts of all four info pages are static HTML in `src/info.php`, one version per language. Each address shows one of them; the language switch is a plain link to the other address. Only the start page and poll pages switch without loading again, because they can hold unsaved input. `tests/smoke.py` checks that both have the same structure. Layout and order are shared with easyTimer and Planning Poker.
- The privacy text describes the code. Changes to stored data, cookies, browser storage, retention or rate limiting need a matching change there.

### Editing the poll details

- The host drawer has "Edit details": title (mandatory), description and location, with the limits of the create form. It also works while the poll is closed and without JavaScript.
- Dates, online-only days and answer switches cannot be edited; dates are to be discussed separately.
- Votes and retention timestamps stay untouched, earlier versions are not kept.
- "Save changes" is the primary action of the drawer; closing and deleting keep their distance below it.
- A failed save reopens the drawer with the typed values; success shows "Changes saved" next to the title.

## Ranking

Compare dates in this order; dates equal in all of them share first place.

1. Fewest **required** people answering "No".
2. Lowest weight. Weight = number of "No". With "prefer on site", add half the number of "online only" answers, except on online-only days.
3. With "prefer on site": on-site days before online-only days. To keep the order consistent, an online-only day gets the largest weight of any on-site day that at least as many can attend (open answers do not count as attending).
4. Fewest "No".
5. Most on-site "Yes".
6. Most online "Yes".

An open answer is not a "No". "Online only" is an acceptance. There are no other scores.

## Host settings and existing data

- Settings are chosen when the poll is created.
- Polls stored before this design have no settings: "If needed" allowed, online off, no online-only days, no location, no comments.
- Stored answers are never converted.

## Kept from the current application

Participant and host links, close and reopen, delete with confirmation, retention note and FAQ link, visibility notice at the end of the voting card (names, answers and comments are visible to anyone with the link), capacity and rate limits, CSRF, strict CSP. A closed poll shows the result and the matrix without answer controls. A poll without responses says so in the result field.

## Not part of this step

Visual fine-tuning; editing settings after creation; several locations with per-date availability (considered and dropped in favour of the comment field and "online only").
