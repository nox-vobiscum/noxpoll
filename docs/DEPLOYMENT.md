# NoxPoll — GitHub Actions FTPS deployment

**Current checkpoint (2027-01-02).** Production and staging run on MariaDB and contain everything up to the language addresses (PR #46, `e421e35`). The link preview image (PR #47, `e618de4`) is live as well. Public-pilot release gates remain open.

The redesign needed no data migration: the new poll and answer fields are optional. The runtime inventory is defined in [package.sh](../tools/deploy/package.sh) and now includes `poll.js` and `rank.js`.

## Standard release path

Used for every release since 2026-12-30. The Product Owner approves staging and production, together or separately; merges and workflow starts run in their terminal.

1. **Build** on a feature branch with docs and tests. Include the record of the previous release, so that no separate documentation pull request is needed.
2. **One-time staging branch** `ops/noxpoll-<topic>-staging`, one commit on top of the candidate. Choose a name that does not exist on GitHub yet: the upload only starts when the branch is created. Copy from [`tools/deploy/staging-template/`](../tools/deploy/staging-template/):
   - `staging-redesign-upload.yml` to `.github/workflows/`, with the candidate SHA (twice), topic and branch name.
   - `redesign-staging-upload.py` to `tools/deploy/`, with `BASELINE` = the candidate uploaded last, the changed and new files, and a text that only the new version contains. `index.php` is uploaded last. New runtime files also belong in `package.sh`.
3. **Rehearse:** `verify-staging.sh` on the clean candidate, then `dry_run.py` from the same folder. It simulates FTPS but asks a real PHP server.
4. **Push** the feature branch first, then the staging branch. The second push starts the upload.
5. **Production:** fill in `release-block.sh` and hand it over as one block. Split into single steps, parts were skipped once. It waits for the staging run of exactly this commit, merges only the reviewed commit, opens the gate, starts the workflow with the merge SHA, and closes the gate again even after an error.
6. **Afterwards:** fetch `main`, write the record here, delete the feature and staging branch on GitHub.

**Last staging baseline:** `2802fe9f7aedf354de436f78f9ad6796de807308`.

Never touch poll data on production: real polls with real votes exist since 2026-12-31. Private files such as `src/store.php` are never requested over HTTPS as an upload check; an early script did that and turned a good run red.

## Link preview image — 2027-01-02

- [PR #47](https://github.com/nox-vobiscum/noxpoll/pull/47), merge commit `e618de4`. Changed runtime files: `public/assets/share.png` and `public/index.php`. The slogan is gone from the image because it was unreadable in the small square of messengers (Product Owner, from a WhatsApp screenshot). New address `?v=2`, so that messengers fetch it again.
- Staging from the one-time branch `ops/noxpoll-share-image-staging` (`496af48`). The Product Owner approved staging and production together. They confirmed production with a WhatsApp screenshot of the new image. The run logs were not read here.
- **Way back** (`e421e35`, subject to separate Owner authorization): no effect on polls.

## Language addresses (NP-228) — 2027-01-02

- [PR #46](https://github.com/nox-vobiscum/noxpoll/pull/46), merge commit `e421e35`. Changed runtime files: `public/.htaccess`, `public/index.php`, `public/sitemap.xml`, `public/assets/app.js` and `src/info.php`. No new files, no change to stored data.
- Staging from the one-time branch `ops/noxpoll-language-addresses-staging` (`d4dfe7f`), with `.htaccess` uploaded before `index.php`. Its script checks the new addresses, the redirects and the application's 404 on the real web server. The Product Owner released staging and production together; production was set to start only after a green staging run. They reported the release as complete. The run logs and the live site were not read here.
- **Open:** submit `https://noxpoll.at/sitemap.xml` again in Search Console, and check one shared link to `https://noxpoll.at/` in a messenger, because the preview now follows a redirect.
- **Way back** (`2893649`, subject to separate Owner authorization): polls are not affected. Links to `/de/…` and `/en/…` that were shared or indexed in the meantime would then answer 404. Keeping the new `.htaccess` avoids that: the old version then shows its start page there.
- The finished branches on GitHub were deleted on 2027-01-02 at the Product Owner's request. Branch names in older records may therefore no longer exist.

## Times (NP-218) — 2027-01-02

- [PR #45](https://github.com/nox-vobiscum/noxpoll/pull/45), merge commit `2893649`. Changed runtime files: `public/index.php`, `app.js`, `poll.js`, `styles.css`, `src/store.php`, `src/database.php` and `src/info.php`.
- Staging from the one-time branch `ops/noxpoll-times-staging`. The Product Owner released staging and production together; production was set to start only after a green staging run. They confirmed it as running. The run logs were not read here, and the final position of `NOXPOLL_PRODUCTION_DEPLOY_ENABLED` was not confirmed separately.
- No database change: `time_zone`, `starts_at` and `ends_at` exist since the move to MariaDB.
- **Way back** (`d7a6ee8`, subject to separate Owner authorization): versions before this one do not know times. They would show several times of a day as the same day and could not store answers to them. After the first poll with times, fix forward instead of going back; polls with whole days are not affected.

## Search engine basics — 2027-01-01

- [PR #43](https://github.com/nox-vobiscum/noxpoll/pull/43), merge commit `15a8a85`. New runtime files: `public/robots.txt`, `public/sitemap.xml`. Changed: `public/.htaccess`, `public/index.php`, `app.js`, `styles.css` and `src/info.php`. No stored data changed, no migration.
- Staging in two steps from the one-time branches `ops/noxpoll-seo-basics-staging` and `ops/noxpoll-hero-staging` (slogan back as the large claim). The Product Owner reported the first run as successful; it checks that `robots.txt` and `sitemap.xml` are served and that unknown polls get the application's own 404.
- The Product Owner confirmed production as live. Their check after the release showed `robots.txt` and `sitemap.xml` with 200 and an unknown poll with 404, all with `X-Robots-Tag: noindex`, and the gate variable was updated at the end of the run. The run logs were not read here.
- Rollback target, subject to separate Owner authorization: `3a034c4`. A rollback does not remove the two new files from the server.

## Tighter voting card — 2027-01-01

- [PR #42](https://github.com/nox-vobiscum/noxpoll/pull/42), merge commit `3a034c4`. Changed runtime files: `public/index.php`, `app.js`, `poll.js` and `styles.css`. No stored data changed, no migration.
- Staging in two steps from the one-time branches `ops/noxpoll-phone-finetuning-staging` (accepted by the Product Owner) and `ops/noxpoll-code-sample-staging` (neutral sample code, automatic footer year). The Product Owner released the second step for staging and production together.
- The Product Owner confirmed the production release as finished. The run logs were not read here, and the final position of `NOXPOLL_PRODUCTION_DEPLOY_ENABLED` was not confirmed separately.
- Rollback target, subject to separate Owner authorization: `94f198b`.

## Airy layout and one favourite — 2027-01-01

- [PR #41](https://github.com/nox-vobiscum/noxpoll/pull/41), merge commit `94f198b`. Changed runtime files: `public/index.php`, `app.js`, `poll.js`, `styles.css` and `src/info.php`. No stored data changed, no migration.
- The Product Owner chose the "Großzügig" variant from an interactive preview and released the step for deployment. Staging upload from the one-time branch `ops/noxpoll-airy-layout-staging`.
- The first production attempt never started: the pull request had not been created, so there was no merge SHA and GitHub rejected the dispatch. Production stayed on `969e11c` until the second attempt.
- The Product Owner confirmed the second run as finished. The run logs were not read here, and the final position of `NOXPOLL_PRODUCTION_DEPLOY_ENABLED` was not confirmed separately.
- Rollback target, subject to separate Owner authorization: `969e11c`.

## Link preview — 2026-12-31

- [PR #40](https://github.com/nox-vobiscum/noxpoll/pull/40), merge commit `969e11c`, adds the preview image, title and invitation for shared links. The runtime inventory grew by `public/assets/share.png` to 18 files; `public/index.php` and the touch icon changed.
- Staging upload from the one-time branch `ops/noxpoll-link-preview-staging`. The Product Owner asked for staging and production in one go.
- Live evidence: the Product Owner's WhatsApp screenshot shows the new image, title and text for a production poll. The run logs were not read here.
- Rollback target, subject to separate Owner authorization: `783f978`.

## Participant code and deleting your own answer — 2026-12-31

- [PR #39](https://github.com/nox-vobiscum/noxpoll/pull/39), merge commit `783f978`, integrated NP-220 and NP-222. Changed runtime files: `public/index.php`, `poll.js`, `styles.css`, `src/info.php` and `src/store.php`. Both stored fields are optional, no migration.
- Two staging rounds from `ops/noxpoll-participant-code-staging` and `-v2`. The Product Owner accepted the function in the first and the overlay in the second, then asked for production.
- The Product Owner has used production since for a first real poll. The run logs were not read here, and the final position of `NOXPOLL_PRODUCTION_DEPLOY_ENABLED` was not confirmed.
- Rollback target, subject to separate Owner authorization: `92d62ca`. That version ignores the new fields; people keep access in the browser that holds their cookie.

## Localized error messages — 2026-12-30

- [PR #38](https://github.com/nox-vobiscum/noxpoll/pull/38) integrated NP-306. Two runtime files changed: `public/index.php` and `src/store.php`. The merge commit has the same tree as the staging candidate.
- **The staging run is red, the upload itself worked.** [Staging run #52639630343](https://github.com/nox-vobiscum/noxpoll/actions/runs/52639630343) from `ops/noxpoll-localized-errors-staging` failed in its last step. The script uploads and verifies `public/index.php` last, and staging served the new texts afterwards. The other live checks (title, one of the four information pages, private paths) passed when repeated from outside. **Corrected 2026-12-31:** the script itself was wrong. It requested every changed file over HTTPS, including `src/store.php`, which is private and must not be reachable. Later upload scripts request only files under `public/assets/`.
- The Product Owner tested a vote on a deleted poll on staging and saw the message in German and English.
- [Production run #52642243336](https://github.com/nox-vobiscum/noxpoll/actions/runs/52642243336) passed, and production served the new texts when read from outside. `NOXPOLL_PRODUCTION_DEPLOY_ENABLED` was set to `true` for the run and back to `false` afterwards.
- The repository has been public since 2026-12-30 (Product Owner decision). A pattern search over all branches and their history found no keys, passwords or poll data; old Actions logs were not reviewed.
- Rollback target, subject to separate Owner authorization: `210315fc7fc1cca2b3b48b8d521a86b35775e136`.

## Information pages — 2026-12-29

- [PR #36](https://github.com/nox-vobiscum/noxpoll/pull/36) integrated the rewritten About, FAQ, Imprint and Privacy pages and the back button that scrolls along. The runtime inventory grew by one file, `src/info.php`, to 17 files.
- Staging came first, from the one-time branch `ops/noxpoll-info-pages-staging` with baseline `330b35d`. The script allows four changed files: `public/index.php`, `public/assets/app.js`, `public/assets/styles.css` and the new `src/info.php`. The full staging preflight had passed locally on the same candidate.
- The merge commit `210315f` has the same tree as the candidate. The Product Owner ran the production release and confirmed it live.
- Read from outside: the new Privacy, Imprint and FAQ pages on staging and the new Privacy page on production.
- The Product Owner confirmed on 2026-12-29, after the release, that `NOXPOLL_PRODUCTION_DEPLOY_ENABLED` is `false`; the other two deploy variables are `false` as well.
- Not checked for this record: the Actions run logs and a byte comparison of the live assets.
- Rollback target, subject to separate Owner authorization: `330b35d0a16343d183c005816c93fe88feb74596`.

## Contact address and answer headers — 2026-12-29

- [PR #35](https://github.com/nox-vobiscum/noxpoll/pull/35) integrated the header CSS and contact address. [Develop verification](https://github.com/nox-vobiscum/noxpoll/actions/runs/52515963949), [staging upload](https://github.com/nox-vobiscum/noxpoll/actions/runs/52516107971), and [production release](https://github.com/nox-vobiscum/noxpoll/actions/runs/52516535248) passed. The production gate was reset to false.
- Staging imprint and privacy text and mailto links passed in DE and EN. A synthetic poll verified all three answer headings and no horizontal page overflow at 320, 360, 390 and 1440 px in both languages, then was deleted. Production imprint and privacy text and mailto links passed in DE and EN. Both hosts served CSS matching the release SHA-256 `902a84c43989c0868fdb46b2cbca74af2f5a9f98a9f28d0ae71c62415bdccd99`.

## UI redesign, footer and landing page top — 2026-12-28

- Merged with [PR #34](https://github.com/nox-vobiscum/noxpoll/pull/34) and its predecessors (#28 to #33). [Develop verification #52398842832](https://github.com/nox-vobiscum/noxpoll/actions/runs/52398842832), [staging upload #52399027913](https://github.com/nox-vobiscum/noxpoll/actions/runs/52399027913) and [production release #52399557165](https://github.com/nox-vobiscum/noxpoll/actions/runs/52399557165) passed.
- The Product Owner confirmed the release on production and checked it on an iPhone. The small footer links are harder to tap on phones; accepted.
- Not verified: Firefox, screen readers, and a byte comparison of the live assets for this documentation update.

## Menu status release — 2026-12-25

- [PR #27](https://github.com/nox-vobiscum/noxpoll/pull/27) changes one runtime file, `public/assets/styles.css`. A successful in-place language change leaves a visually hidden polite live-region message. Errors remain visible in the menu.
- [Develop verification #51691909994](https://github.com/nox-vobiscum/noxpoll/actions/runs/51691909994) passed. The first upload stopped before transfer because its baseline was older than the installed CSS. [Staging upload #51770701854](https://github.com/nox-vobiscum/noxpoll/actions/runs/51770701854) passed with the exact installed baseline `ff2f208`, a full runtime baseline check and a CSS-only transfer verified over strict FTPS.
- [Production release #51770954507](https://github.com/nox-vobiscum/noxpoll/actions/runs/51770954507) passed SHA authorization, regressions, package verification steps and the FTPS transfer. The production gate was confirmed `false` afterwards. The retired gate was already `false`. Previous production code was `b85d6f5` from [run #51679738420](https://github.com/nox-vobiscum/noxpoll/actions/runs/51679738420).
- Live smoke passed on [staging](https://np.rbsnet.at/) and [production](https://noxpoll.at/) in Chromium at 1440 px and at 390 px with emulated touch. CSS and JavaScript matched the release bytes. The desktop and mobile menus opened and closed. The DE-to-EN switch updated the page without navigation, populated the polite status region and kept that status visually hidden. Physical-device screen-reader evidence remains scoped to the earlier pilot acceptance.

**Historical deployment status (2026-11-25):** Experimental POC deployment of commit `00ab16889b8caabeb0cc4fc0e6a717881b3ab38f` to `https://noxpoll.at/`, performed by the owner (see [Deployment evidence](#deployment-evidence-2026-11-25)). Public reachability is **not** MVP release approval; the release gates in [MVP_001.md](MVP_001.md) and [TECHNICAL_DEBT.md](TECHNICAL_DEBT.md) remain in force.

## Moving polls to MariaDB (STORAGE-001)

**State 2027-01-01:** staging and production run on MariaDB. Without `database.conf` the application uses `polls.json` exactly as before; the file is the only switch.

| Part | Place |
| --- | --- |
| Tables | `tools/storage/schema.sql`, imported once into an empty database |
| Settings | `tools/storage/database.conf.example`, copied to `var/database.conf` (staging: `var/staging/database.conf`) |
| Conversion | `tools/storage/convert.php` on the owner's computer: `import`, `restore` (way back), `count` |
| Maintenance | file `maintenance` next to `polls.json` |

**Rules.** Both storages run the same domain code; only loading and saving one poll differs (`with_poll`). A broken or unreachable database, missing tables and unreadable settings answer 503. There is no fallback to the file. Messages and logs contain neither server, user nor SQL.

**Switching**

1. Create the database (access from `localhost` only), import `schema.sql`, prepare `database.conf` locally. Credentials never go into Git, chats or tickets.
2. Upload `maintenance` with a random key of at least 16 characters. Everybody sees the 503 text, information pages stay available. Wait one minute for running requests.
3. Download `polls.json` and run `php tools/storage/convert.php import polls.json import.sql`. The program compares the result with the original and stops at anything unknown.
4. Import `import.sql` in phpMyAdmin. Its last line shows the numbers of polls, dates, people and answers; they must equal the report.
5. Rename `polls.json` on the server to `polls.json.before-database`, then upload `database.conf`. The renaming matters: if the settings ever got lost, NoxPoll would otherwise silently continue with the old file.
6. Open `/?maintenance=KEY` and check an existing poll and a complete test poll. Other visitors still see the 503 text.
7. Delete `maintenance`. Delete the local copies of `polls.json` and `import.sql`; they contain real names.

**Way back before step 7:** delete `database.conf` and rename the file back; nothing is lost. **After step 7** new answers exist only in the database: switch maintenance on, export all tables as JSON in phpMyAdmin, run `convert.php restore export.json polls.json`, upload the result, delete `database.conf`. This works until polls with times exist, and only while the result stays below 16 MiB.

**Tests.** `tests/test_database.py` runs the HTTP, concurrency and database scenarios, with `--browser` also the browser suites, against a disposable MariaDB (`NOXPOLL_TEST_MARIADB_PORT`). Run locally on MariaDB 11.8 and in GitHub Actions on 10.11; the release workflow repeats them before every production upload.

**Staging switch, 2027-01-01.** The code was uploaded first with the file still in use (`ops/noxpoll-mariadb-code-staging`, candidate `1b0e535`; run reported as successful by the Product Owner). The Product Owner then created the database in the staging account (MariaDB 10.11.20, access from `localhost`) and followed the steps above: 5 polls, 13 dates, 10 people and 28 answers converted. A poll created during maintenance appeared in the table `polls`. The Product Owner confirmed the remaining checks: an imported poll with its answers, a change by participant code, and access after maintenance ended.

**Production switch, 2027-01-01.** Code released first with the file still in use ([PR #44](https://github.com/nox-vobiscum/noxpoll/pull/44), merge commit `d7a6ee8`, [run 53209544821](https://github.com/nox-vobiscum/noxpoll/actions/runs/53209544821), upload step successful). The Product Owner then followed the steps above with a separate database: 3 polls, 16 dates, 7 people and 51 answers converted. A poll created during maintenance appeared in the production database. After maintenance ended, the Product Owner confirmed normal operation and access to a real, imported poll.

**Lesson.** The check link did not work at first, because the uploaded `maintenance` was not the one that belonged to the link; uploading the files again solved it. A matching key redirects to `/`. If `?maintenance=…` stays in the address bar, the key on the server is missing or different. Check this before looking for database problems.

**Restore test waived.** A restore of all tables from the provider's backup was planned before production. The Product Owner knowingly released the production switch without it on 2027-01-01, based on successful restores at the same provider in other projects. At the switch itself the renamed `polls.json.before-database` remains as a complete copy.

## STAGING-001 — target-host verification (2026-12-23)

- **First staging deployment:** The [verification-only workflow](https://github.com/nox-vobiscum/noxpoll/actions/runs/51279233438) passed on `bb7add81db4c3dbe161cb6695f634081449e04e8`. The [one-time staging upload](https://github.com/nox-vobiscum/noxpoll/actions/runs/51283327119) confirmed the dedicated FTPS account, HTTPS document root `/public/` and private staging paths before uploading the same candidate. All 12 runtime files matched their uploaded SHA-256 digests. The regular `develop` workflow remains verification-only.
- **STG-08 — live JSON smoke:** The staging title, header and menu passed in Chromium at 390 px with emulated touch and at 1440 and 1920 px. A synthetic poll and vote were visible in a fresh browser session, and the share links used the staging origin. The test poll was deleted and its participant view was gone. PHP could read/write the private JSON and session paths. Direct HTTPS requests to the private configuration, poll file and source returned HTTP 403 or 404 as expected.
- **STG-07 — scoped PHP filesystem isolation passed:** [NoxPoll staging](https://np.rbsnet.at/) and [EasyTimer staging](https://et.rbsnet.at/) reported the same worker host with different effective PHP user IDs. Each account held a different non-sensitive synthetic test file with mode `0644` outside its document root. Each PHP process read its own file and failed to read the other account's file. The exact attempted peer paths matched the paths from the successful own-account reads. `open_basedir` was unset in both accounts. The evidence covers both read directions between these two staging accounts in the tested configuration.
- **Cleanup:** Both synthetic test files and both fixed-path PHP probes were removed. Both probe URLs returned HTTP 404 after cleanup and both staging apps continued to return HTTP 200. No production service or repository branch was changed for the isolation test.

## STAGING-001 — historical hosting bootstrap (2026-12-22)

- `np.rbsnet.at` moved from the main All-Inkl account to the separate **NoxPoll Staging** account with webroot `/public/`. DNS and TLS passed. The application has not been uploaded. The latest HTTPS GET returned HTTP 403 with a valid certificate.
- The synthetic check failed in the former shared-account layout and its test artifacts were removed. The separate-account result above supersedes that evidence for the tested topology. Removal of `np-isolation.rbsnet.at` and its test-only resources remains a separate operation.
- The six-file JSON staging package passed local storage, concurrency, HTTP smoke and packaging checks. The Owner also verified local poll creation, voting and result display. Target-host JSON acceptance under STG-08 remains pending. No production files or deployment gates changed during the staging setup.

## STAGING-001 — accepted concept (2026-12-09)

**PO accepted STG-01 through STG-08.** Discovery complete; implementation proceeds in separately reviewed slices. The Owner created `np.rbsnet.at`, empty directory `/noxpoll-staging/public/` and document-root mapping. DNS, TLS and PHP version for staging remain to be verified. No staging files or database provisioned.

| ID | Accepted decision |
| --- | --- |
| STG-01 | develop is the staging integration branch; main remains production. |
| STG-02 | Automatic staging deployments for relevant develop changes after explicit initial activation. |
| STG-03 | Production deployment is manual, Owner- and SHA-bound, including re-run safeguards. Disable the existing automatic production transfer before integrating runtime changes. |
| STG-04 | Separate FTPS accounts restricted to project roots, data, sessions, limiter state/keys, retention markers, deployment states and environment credentials. |
| STG-05 | Explicit trusted server-side environment configuration outside the webroot, canonical origin and host validation; never select environment from request/forwarded headers. Bind private paths to project root; invalid configuration fails closed. |
| STG-06 | Compact visible staging indicator and [STAGING] browser title, DE/EN, mobile/theme/accessibility, absent in production; see [shared convention](https://github.com/nox-vobiscum/nox-playbook/blob/c7066c4d90f005434b5b196856e430caa371bb3e/PRODUCT_STRATEGY.md#staging-identification-po-decision-2026-12-09). |
| STG-07 | Evaluate effective PHP filesystem isolation before staging acceptance. FTP jail and document root alone do not prove PHP isolation. Any insufficient isolation requires explicit separate PO disposition. |
| STG-08 | Establish and accept staging with existing JSON backend before MariaDB transition. |

Staging initially public with synthetic data only; noindex is not access control. Later hosting-side access protection. Preserve production data and secrets; no copying production state to staging. Use existing strict FTPS, allowlist, serialized transfers and non-destructive sync conventions, adapted from EasyTimer without PWA-specific mechanisms. Separate GitHub Environments and branch restrictions where available; verify effective plan capabilities, do not assume protection rules are supported. Separate session directory and host-bound cookies, preserve existing security properties. Initialize staging JSON deliberately once; missing storage remains fail-closed. No shared symlinks.

Slices: 01 discovery accepted; 02 production release protection (reviewed and PO-accepted, Actions acceptance pending); 03 environment configuration and isolation; 04 staging pipeline; 05 initial JSON deployment and functional/isolation acceptance. Before Slice 02 integration, reconfirm permanent legacy-gate retirement, the disabled independent production gate and active/queued runs, and review safeguards. The STG concept itself authorizes no production upload or dispatch; the later bounded Slice 02 authorization above permits only one disabled-gate verification dispatch. The release procedure below applies after reviewed integration; historical evidence remains dated.

### Staging runtime configuration — STG-04–08

The staging account uses the same runtime package as production. Point the domain at the project's `public/` directory and configure HTTPS in the hosting account. In the **staging project root only**, provision the following private paths outside `public/`:

| Path | Purpose |
| --- | --- |
| `var/environment` | Plain-text marker containing the single value `staging`. Created by the operator on the host. |
| `var/staging/polls.json` | Staging JSON store. Initialize with `[]` only for a new staging installation. The app creates its lock, rate-limit and retention files alongside it. |
| `var/staging/sessions/` | Writable PHP file-session directory. The staging session cookie is named `NOXPOLLSTAGINGSESSID` and is bound to the staging host. |

Use permissions that let the staging PHP user read the marker and write its private storage and sessions. Keep private paths, credentials and poll data out of Git and the runtime package. Use synthetic data, independent directories and no shared symlinks. The staging profile uses its own JSON path even if a generic `NOXPOLL_DATA_PATH` is set. Restore missing or corrupt data from the appropriate staging backup if the installation already held polls.

Without a marker the conventional production and loopback behavior applies. Staging requires the exact Host `np.rbsnet.at` and HTTPS as reported by PHP. Share links use the fixed `https://np.rbsnet.at/` origin. The application marks staging on every page and sends `X-Robots-Tag: noindex, nofollow`. Invalid configuration or unavailable session storage returns HTTP 503. A missing poll file remains unavailable until deliberately provisioned.

`robots.txt` and `sitemap.xml` are static and identical on both hosts. They name only `https://noxpoll.at` addresses. Staging allows crawling as well, so that crawlers can read the `noindex, nofollow` header of each page. `.htaccess` keeps the two files themselves out of search results. After a release, check on the host that `/robots.txt` and `/sitemap.xml` answer 200 with `X-Robots-Tag: noindex`, and that an unknown `/p/` address shows the application's page with status 404.

Run `python3 tests/test_staging.py` for the isolated loopback checks before the initial deployment. The checks use a synthetic PHP HTTPS context. Verify the actual host's PHP boundary (STG-07), runtime configuration, and JSON persistence (STG-08) separately. The staging workflow, first upload and target-host acceptance are separate steps.

### Staging verification pipeline — transfer disabled

The [staging workflow](../.github/workflows/staging.yml) checks out the exact pushed revision on `develop` when runtime, test, packaging or staging workflow files change. Run the same preflight from a clean Git checkout:

```bash
bash tools/deploy/verify-staging.sh /path/to/new/output-directory
```

The preflight runs syntax, storage, HTTP, staging and release-policy checks. It builds the allowlisted runtime package and lists the SHA-256 digest of each packaged file. The candidate of 2026-12-23 packaged 12 files, including the approved logo and icons; [package.sh](../tools/deploy/package.sh) owns the current list. The workflow has read-only repository access. This verification-only version reads no FTPS secrets, does not use a deployment environment, and contains no transfer step. `NOXPOLL_STAGING_DEPLOY_ENABLED` is reserved for the separate activation step and cannot enable a transfer in this version. Authorize the first push for GitHub execution and approve any future transfer separately.

## Target environment strategy — PO direction 2026-12-08

Establish an All-Inkl staging subdomain for NoxPoll. Initially openly reachable, with synthetic data only, separate document roots, credentials, data storage (including limiter/session state), environment-specific URL/Host configuration and clear staging labeling. Exclude indexing; this is not access protection. Prepare later server-side access protection before wider discovery; do not make test-environment access an application account feature.

The EasyTimer-like staging flow, hostname `np.rbsnet.at` and branch `develop` are now approved in STAGING-001 above. Confirm availability, DNS/TLS, host policy, cookie isolation, deploy targets, secrets, environment isolation and verification in the subsequent slices. Establish JSON staging first under STG-08, then stage the approved MariaDB/PDO transition, with distinct environment databases and credentials; production database access localhost-only. See [PRODUCT_VISION.md](PRODUCT_VISION.md) (ARC-01–10). Prefer provider-managed backups subject to isolated restore verification. Existing JSON installation/recovery instructions below remain applicable until an authorized transition replaces them. Production release requires explicit authorization. At the historical 2026-12-08 checkpoint no staging, DNS, credentials or workflows had changed; subsequent Owner provisioning is recorded above.

Monitoring follows shared OBS-001 and the Playbook product strategy; provider and cadence remain open.

## Reference and triggers

The [production workflow](../.github/workflows/deploy.yml) reuses EasyTimer's manual dispatch, Owner/re-run validation, strict FTPS, dedicated account, release allowlist and non-destructive sync conventions. NoxPoll binds a release to the current trusted main revision rather than selecting an arbitrary historical ancestor. Only `workflow_dispatch` is present; pushes, merges, tags and schedules cannot start this workflow after integration.

Dispatch must select `main`. Both `release_sha` and `confirm_release_sha` must contain the same Owner-approved full lowercase 40-character SHA. The job admits only the repository Owner as both original actor and triggering/re-run actor. [Release validation](../tools/deploy/validate-release.py) also checks these contexts, the exact workflow path on main, and equality of the expected SHA, dispatch SHA, workflow SHA, checked-out HEAD and freshly queried GitHub main ref. Checkout is pinned to the dispatch SHA with credential persistence disabled. No revision-switching command is used. A stale dispatch, older workflow revision, unexpected checkout or advanced main fails closed; submit a fresh approved dispatch instead of re-running an old release.

Authorization runs before PHP/JS syntax, isolated storage/20-process/HTTP tests, package tests and [release safeguard tests](../tests/test_release_workflow.py). The [packager](../tools/deploy/package.sh) permits only explicitly reviewed runtime files and excludes persistent/private state. A new runtime file fails packaging until deliberately allowlisted. Authorization and current main are checked again immediately before the credential/FTPS steps. Any failed check or unavailable GitHub main evidence prevents transfer. This final main query is a freshness check, not an atomic lock on future repository updates; the package always comes from the pinned authorized revision. Production concurrency remains `noxpoll-production`, without cancellation of an active run.

**GitHub Free capability check (2026-12-09):** GitHub API confirms this repository is private and main is unprotected. [GitHub's environment reference](https://docs.github.com/en/actions/reference/deployments-and-environments) limits required reviewers to public repositories on Free/Pro/Team and private environment branch restrictions/secrets to paid plans. Slice 02 therefore relies on workflow checks, existing repository secrets and separate gates, with no Environment configuration or paid dependency. The account's actual subscription was not independently queried. [F-001 below](#production-gate-separation--f-001-2026-12-09) prevents production activation from enabling the historical gate and records the remaining trusted-repository-write boundary.

## Secrets and variables

Under repository **Settings → Secrets and variables → Actions** configure:

| Kind | Name | Value |
| --- | --- | --- |
| Secret | `NOXPOLL_FTPS_HOST` | All-Inkl FTPS host with a valid TLS certificate |
| Secret | `NOXPOLL_FTPS_USER` | Dedicated technical FTP user limited to the NoxPoll directory |
| Secret | `NOXPOLL_FTPS_PASSWORD` | Strong, unique password |
| Variable (retired) | `NOXPOLL_DEPLOY_ENABLED` | Permanently **false or unset**. Never re-enable; historical workflows still reference it. Owner-confirmed false on 2026-12-09; connector cannot independently read the value. Historical enablement was not general MVP release approval. |
| Variable (production) | `NOXPOLL_PRODUCTION_DEPLOY_ENABLED` | Independent gate used exclusively by the new production workflow's credential/FTPS conditions. **False or unset** during acceptance; absent defaults to disabled. Only enable after separate production authorization. PO screenshot confirms explicitly false on 2026-12-09; not independently read or changed by the contributor. |
| Variable (proposed staging) | `NOXPOLL_STAGING_DEPLOY_ENABLED` | Name reserved for a future independent staging gate. No staging workflow or variable configuration implemented in Slice 02. |

The dedicated FTP account is restricted to the NoxPoll **project root**, so the workflow uses the constant `server-dir: /`. No destination-path variable is needed. Confirm that `/` in this FTP login contains or can contain `public/`, `src/`, and server-writable `var/` as siblings. **If `/` is already the public web document root instead, do not enable deployment:** the current runtime package would make `src/` web-accessible. The domain document root must point only at the project's `public/` child. Verify the FTP user cannot reach other hosted projects. The upload deliberately excludes `var/`, development documentation, tests, and all secrets.

## Production gate separation — F-001 (2026-12-09)

PO-approved correction: permanently retire `NOXPOLL_DEPLOY_ENABLED`; use only `NOXPOLL_PRODUCTION_DEPLOY_ENABLED` in the new production workflow, without a legacy fallback. [GitHub's re-run reference](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/re-run-workflows-and-jobs) states that re-runs retain the original SHA/ref and original actor privileges. Historical workflow revisions therefore retain their legacy conditions. Enabling the new gate cannot enable those conditions while the retired gate stays false/unset; enabling the retired gate alone cannot enable the new workflow. Missing new-gate values resolve to an empty string and skip both credential access and FTPS transfer. The skip summary names the production gate.

**Required Owner-side configuration:** in Settings → Secrets and variables → Actions → Variables, keep the retired variable false or remove it permanently; never reuse its name. PO screenshot confirms both variables explicitly false at acceptance; keep the production variable false during the authorized non-deploying Actions verification. Future production authorization may enable only the production variable. Reserve the staging name for its separately scoped pipeline. This correction changes no GitHub variables, secrets or Environment settings; retain the confirmed disabled values throughout integration/verification and reconfirm before any separately authorized live release. Historical pre-correction evidence remains unchanged.

**Remaining trust boundary:** repository/Actions-settings writers and administrators can modify workflows, restore or enable the retired gate, or alter credentials. Gate separation does not constrain those trusted write privileges. Keep gate/configuration and workflow changes within Owner authorization and review; permanently disabled/unset legacy configuration is the required invariant. Local [regression tests](../tests/test_release_workflow.py) evaluate the pinned historical gate and actual new conditions independently; they do not execute historical workflows or prove current GitHub variable values.

## Safety and first activation

### Production promotion review — 2026-12-23

- The retired, production and staging transfer variables were confirmed inactive. No production run was active or queued, and the current public endpoint responded with HTTP 200. The [disabled-transfer production workflow run](https://github.com/nox-vobiscum/noxpoll/actions/runs/48315944723) passed at `62c437d49d144b23d830e04a040c4f02d8fa5968`; it skipped FTPS configuration access and transfer.
- Obtain separate approvals for the merge and for the exact production release scope and SHA. After an approved merge, compare the selected package byte-for-byte with the staging candidate. Before any transfer approval, recheck the production FTPS destination, private storage permissions, absence of the staging marker and backup/restore or rollback readiness. Dispatch only the unchanged manual workflow from trusted `main` with both inputs set to the approved SHA. Keep the retired transfer variable inactive.
- The staged results do not resolve the public scheduling pilot gates. Applicable DE/EN legal and privacy information, hosting/data-processing and retention obligations, backup and isolated restore evidence, operational limit/abuse and data-integrity checks, and final browser acceptance on the exact pilot build remain subject to [MVP-001](MVP_001.md#4-operational-release-gates--no-silent-exceptions) and [technical debt](TECHNICAL_DEBT.md#release-blockers-must-resolve-before-unrestricted-public-hosting). Explicitly confirm whether a future request covers only the existing POC update or the public pilot.

### Production procedure

1. Review the intended release and F-001. Reconfirm retired `NOXPOLL_DEPLOY_ENABLED` false/unset, independent `NOXPOLL_PRODUCTION_DEPLOY_ENABLED` false/unset and absence of active or queued deployments, then obtain separate integration authorization. The current production workflow is manual-only.
2. The initial authorized disabled dispatch succeeded at the revision recorded above. For any separately authorized disabled verification on a later `main` revision, keep both transfer gates false or unset and set both inputs to the reviewed current SHA. Confirm authorization, regression and packaging success, skipped FTPS steps and the skip summary. Preserve run/attempt evidence. Negative or non-Owner dispatch checks need separate authorization.
3. Before enabling live transfer, verify actual All-Inkl FTP root and TLS behavior, PHP version, persistent data permissions, HTTPS, backups/restore, poll deletion and retention, and applicable MVP-001 privacy/security release gates.
4. For an explicitly authorized production release, reconfirm the exact main SHA and release scope, original/re-run Owner identity, permanent legacy-gate retirement and absence of conflicting runs. Only then separately authorize enabling **only** `NOXPOLL_PRODUCTION_DEPLOY_ENABLED` and a fresh main dispatch with duplicate SHA confirmation. A true production gate alone does not trigger deployment. Record the run, SHA, verified transfer and actual delivery; disable the production gate again after authorized use. Rollback requires its own approved main revision and fresh dispatch. Never enable `NOXPOLL_DEPLOY_ENABLED`.
5. **New FTP account only:** before the first enabled run, create an empty, zero-byte `/.noxpoll-ftps-state.json` in the dedicated FTP account root (see [evidence](#deployment-evidence-2026-11-25)). Never empty or replace an existing populated state file.
6. The FTP action uses strict explicit FTPS on port 21 with `dangerous-clean-slate: false` and excluded `var/**`. Previously **tracked runtime files** can still be removed by incremental synchronization; `var/**` must never enter the tracked release artifact. Do not use a shared FTP directory.
7. Roll back code only after explicit Product Owner authorization for the rollback, merge and deployment, via a separately reviewed revert of runtime files. Never reset or delete actual poll data during deployment.

## First installation of poll storage

NoxPoll never creates poll storage on its own. If `polls.json` or its directory is missing, poll pages, poll creation and voting respond with HTTP 503 ("Poll data is currently unavailable"), and automatic retention cleanup does not run. The start page, FAQ and About remain available. This prevents a lost or not-yet-restored data file from silently being replaced by an empty database.

For a genuine first installation only, create the storage once by FTP:

1. Create the directory `var/` as a sibling of `public/` and `src/` (outside the web document root), unless it already exists.
2. Upload a file named `polls.json` into `var/` whose entire content is exactly `[]` (valid JSON, no BOM). If `NOXPOLL_DATA_PATH` is configured, use that path instead of `var/polls.json`.
3. Ensure PHP can read and write the file and create files in `var/` (lock file, temporary replacement files, cleanup marker and rate-limit state).
4. Open `/p/Unknown1?lang=en`: it must show "Poll not found." (HTTP 200), not the unavailable message. Without `lang=en` the localized German text "Die Umfrage wurde nicht gefunden." is expected.

`polls.json` is runtime data: it is excluded from Git (`/var/*`) and from the deployment package (`var/**`) and must stay that way.

**Never overwrite an existing `polls.json` with `[]`** — not during upgrades, redeployments, troubleshooting or recovery. If the application reports unavailable poll data on an installation that previously held polls, the storage was lost or damaged: restore `polls.json` from a backup (see NP-005 in `docs/BACKLOG.md`) instead of re-initializing it. Upload a restored file under a temporary name first and then rename it to `polls.json`, so the application never reads a partially transferred file.

## Deployment evidence (2026-11-25)

Initially deployed commit: `00ab16889b8caabeb0cc4fc0e6a717881b3ab38f`; last deployed revision evidenced in this record: `a7111534fa2188a874bf7a7d630aec6b25103e1e` (workflow #13). The agent could not open the workflow runs (GitHub API/web returned 404 for its credentials); the following is **owner-reported** evidence with run links.

**Initial FTPS deployment — [workflow #11](https://github.com/nox-vobiscum/noxpoll/actions/runs/45607242893):**

- The first enabled attempt failed with `ECONNRESET (data socket)` after trying to retrieve the not-yet-existing state file `/.noxpoll-ftps-state.json`.
- Write permissions of the dedicated FTP account were verified manually.
- After the owner created an empty, zero-byte `/.noxpoll-ftps-state.json` in the FTP account root, a subsequent enabled deployment succeeded with unchanged workflow and application code. The action then populated the state file (observed size 1832 bytes).
- Strict FTPS, port 21, certificate validation and non-destructive synchronization were not changed.
- This is an **empirically successful workaround**, not a proven root cause of the underlying protocol failure. Related upstream report: [SamKirkland/FTP-Deploy-Action#489](https://github.com/SamKirkland/FTP-Deploy-Action/issues/489).

**Storage initialization:** `https://noxpoll.at/` was reachable, but the first poll creation failed because poll storage did not exist yet (expected fail-closed behaviour). The owner created `/var/polls.json` containing `[]` once, following [First installation](#first-installation-of-poll-storage); the application then created its own lock, rate-limit and retention-marker files, and poll creation and persistence worked. This was a genuinely new installation; it is not a pattern for missing or damaged storage on an installation that held polls.

**Repeat deployment — [workflow #12](https://github.com/nox-vobiscum/noxpoll/actions/runs/45624838421):** successful FTPS run reporting Local Files 9, Server Files 9, 0 changed files/folders, 0 B uploaded, deleted and replaced, and an updated state file. (The allowlisted package has six files; the reported count presumably includes directories — not verified.) An existing test poll (one participant, three Yes answers) remained available in a fresh incognito browser afterwards. This proves a **no-op synchronization that preserved `var/`**; the first incremental deployment with changed runtime content followed in workflow #13 (below).

**Incremental deployment — [workflow #13](https://github.com/nox-vobiscum/noxpoll/actions/runs/45656996986) ([FTPS job](https://github.com/nox-vobiscum/noxpoll/actions/runs/45656996986/job/139356242886)):** triggered automatically by merging [PR #17](https://github.com/nox-vobiscum/noxpoll/pull/17) (NP-011 to NP-013; merge commit `a7111534fa2188a874bf7a7d630aec6b25103e1e`). Syntax, regression and packaging checks passed; the strict FTPS deployment succeeded and replaced exactly the two changed runtime files `public/index.php` and `src/store.php` (55.2 kB) while the four other runtime files stayed unchanged, with zero deletions and an updated state file (FTPS step 7.9 s). The existing test poll and its responses remained intact afterwards (Product Owner confirmed). Run details were verified in the independent review; the agent still could not open the run (API 404). Together with workflows #11 and #12 this verifies the **initial deployment, a no-op synchronization and an incremental synchronization** of the experimental POC; it is not MVP release approval. The Node.js runtime warning persists (TD-013).

**Public resource isolation:** the owner reported HTTP 404 for `/src/`, `/src/store.php`, `/var/`, `/var/polls.json`, `/.noxpoll-ftps-state.json` and `/var/polls.json.ratelimit.key`. This is targeted evidence that the document root is not the FTP root, not a comprehensive security audit.

**Manual restore drill:** see NP-005 in [BACKLOG.md](BACKLOG.md). The local backup copy is kept outside the Git repository and must never be committed.

**Runtime warning:** GitHub Actions reported that `actions/checkout@v4` and `SamKirkland/FTP-Deploy-Action@v4.3.5` target Node.js 20 and were forced to run on Node.js 24; the deployment succeeded regardless (TD-013).

## MVP-001F deployment evidence (2026-11-29)

The PO separately authorized integration and its automatic production deployment. [PR #18](https://github.com/nox-vobiscum/noxpoll/pull/18) merged approved feature revision `e2e84e8e34881c688f2555f7269f2021553016d0` into main as `f32e6a2b4f5788e2039e63bd77da22dacce596e9`; the merge tree matched the feature tree, including runtime and tests. The [migration/regression and review record](PROJECT_STATUS.md#devenv-001-and-mvp-001f-local-verification) remains applicable.

- **Verified GitHub Actions deployment: PASS.** [Run 46307800213](https://github.com/nox-vobiscum/noxpoll/actions/runs/46307800213) ([job 141487064418](https://github.com/nox-vobiscum/noxpoll/actions/runs/46307800213/job/141487064418)) completed successfully for that main SHA. PHP/JS syntax, isolated storage/concurrency/HTTP regression, and deployment-package checks (4/4) passed before transfer.
- Strict explicit FTPS on port 21 with certificate validation and `dangerous-clean-slate: false` replaced only `public/.htaccess` and `public/index.php` (34.8 kB); the other four allowlisted runtime files were unchanged. Zero deletions; persistent `var/` data was excluded from the package and synchronization tracking. The existing Node.js action-runtime warning remains TD-013.
- Post-deployment HTTPS reachability passed (HTTP 200, verified TLS); subsequent acceptance checked actual application behavior below. No rollback or repeat deployment was performed. The feature branch and old Windows checkout were preserved.

**Accepted pre-integration backup (PO-provided):** complete manual FTPS download of production `var/`, created 2026-11-29 approximately 20:57 CET at `D:\dev\noxpoll-BACKUP-2026-11-29\var\`, outside Git. The PO confirmed all six files present with matching local/remote byte sizes: `polls.json` 2597; `polls.json.lock` 0; `polls.json.ratelimit.json` 141; `polls.json.ratelimit.json.lock` 0; `polls.json.ratelimit.key` 65; `polls.json.retention-cleanup-date` 11. Recovery is a controlled manual FTPS restore following the storage recovery procedure, preserving restrictive permissions and coordinating concurrent access. This was a sequential, non-atomic backup, without independently verified byte-for-byte server comparison; it does not close [NP-005](BACKLOG.md)'s broader backup/recovery gates. No additional restore drill was performed.

## Confirmed hosting evidence and outstanding acceptance

This section owns hosting facts and remaining platform checks. Historical PO-reported evidence is preserved; the separately authorized MVP-001F deployment and agent-observed HTTPS acceptance are recorded in their dated sections.

- HTTP redirects to HTTPS; certificate verification passed.
- HSTS `max-age=600000`, restrictive CSP, `Referrer-Policy: no-referrer`, `X-Content-Type-Options: nosniff` and `Cache-Control: no-store` were confirmed.
- Private resources were not publicly accessible (targeted paths are recorded in the [deployment evidence](#deployment-evidence-2026-11-25)).
- `var/` has permissions `0700` with functional PHP read/write access; sensitive files have `0600`, lock files `0644`.
- Configurable KAS access logs and visitor statistics are disabled. This does not establish the behavior or retention of provider-internal logs.
- Initial, no-op and incremental FTPS deployments passed as recorded above. The manual storage restore drill passed for its limited scope; [NP-005](BACKLOG.md) owns the drill details and broader backup lifecycle gaps.
- **Additional PO hosting evidence (2026-11-29):** document root `/noxpoll/public/`; domain targets webspace rather than a configured domain redirect; SSL enforcement and HSTS enabled; PHP `8.5.13-nmm1`, SAPI `fpm-fcgi`, with `HTTPS=on` for a normal HTTPS request. PHP runtime diagnostics also confirmed `display_errors=off`, `display_startup_errors=off`, `log_errors=on` and no configured `open_basedir`. The actual PHP error-log destination, contents and retention remain unverified, as do alternative hosting-isolation mechanisms and their effectiveness. The temporary diagnostic PHP file was removed by the PO. These observations do not establish arbitrary-Host routing or complete hosting isolation.

**Remaining release questions:** alternative hosting-isolation mechanisms/effectiveness (`open_basedir` is confirmed not configured), provider-internal logs, live rate limiting, target-host concurrency and broader backup lifecycle. [TD-005 / TD-007](TECHNICAL_DEBT.md) retain isolation/logging questions for reassessment before public release. The scoped acceptance below and [PO-accepted residual risks](TECHNICAL_DEBT.md#mvp-001f-accepted-residual-risks-2026-11-30) supersede the former pending cookie/body-limit/hostname acceptance wording; they do not prove unknown infrastructure behavior or approve general MVP release.

The following platform verification also remains outstanding on the target host; the confirmed evidence above does not settle these checks:

- Actual PHP error-log destination, contents and retention remain unverified; the diagnostic settings above are confirmed. PHP error logging is distinct from configurable KAS access logs/statistics and provider-internal logs.
- FTPS jail confinement to the NoxPoll project and file ownership. Confirmed restrictive permission values and functional PHP read/write access do not establish ownership or account confinement.
- Target-host `flock`, `rename` and `fsync` semantics: cooperative locking, atomic replacement and durability, including behavior under concurrent HTTP requests. Local checks and the limited restore drill do not establish these target-host semantics.

## Target-host acceptance — MVP-001F security hardening (SEC-01/02/03/05)

### Acceptance results (2026-11-29; PO consolidation 2026-11-30)

The PO authorized SEC-01/02/03/05 and full-cycle acceptance on the deployed main revision above, using dedicated disposable polls. The procedures were read at that exact revision; existing deployment, local regression and accepted backup evidence were reused. HTTPS tests verified TLS, captured actual response headers and did not follow probe redirects. No hosting/runtime configuration was changed. Raw tokens, CSRF values, cookies and private poll data remain outside documentation, Git and shared logs.

| Criterion | Verified result | Acceptance boundary |
| --- | --- | --- |
| SEC-01/02 — issued cookies and usability | **PASS:** actual `PHPSESSID`, `noxpoll_lang` and `noxpoll_v_<poll-id>` Set-Cookie headers had Secure, HttpOnly, SameSite=Lax, Path=/ and no Domain. PHP session cookie had session lifetime; persistent language/voter cookies had approximately one-year expiry. Language persisted without a language parameter; sessions supported create/vote/management; vote edits retained one recognized participant with updated name/answers. | HTTP behavior/issued attributes verified; no claim of a complete browser/accessibility pass or exhaustive session-fixation audit. |
| Session strict mode — focused HTTPS check | **PASS:** fresh baseline issued a session; a separate request supplying a syntactically valid, previously unused random session ID received a different PHPSESSID. Verified TLS and Secure/HttpOnly/SameSite=Lax retained. | Behavioral strict-mode evidence; session IDs/cookie values were not disclosed. |
| SEC-03 — exact body boundaries | **PASS:** non-creating Content-Length bodies of 65535/65536 bytes reached normal validation (200); 65537 returned 413 without Set-Cookie. Valid 65535/65536-byte creates returned 303 and stored the submitted title/date. Valid 65537-byte forms, with and without an existing session, returned 413 without Set-Cookie. HTTP/1.1 chunked decoded sizes 65535/65536/65537 returned 200/200/413 respectively. | Oversize responses lacked the PHP-specific rejection marker; exact rejecting/buffering layer was not independently established. Private poll/session/rate-limit/retention state invariants and an isolated due-cleanup case were not verified on production. The PO accepts these limitations for this package based on regression and functional evidence. |
| SEC-05 — canonical origin and forwarded headers | **PASS:** canonical HTTPS accepted; actual participant and management share values used exactly `https://noxpoll.at/p/<id>` and its `?manage=<token>` variant. Manipulated X-Forwarded-Host/X-Forwarded-Proto/Forwarded headers changed neither those values nor newly issued session/language/voter cookie attributes. Voter isolation used a successful authorized edit and preserved identity. | Each cookie was actually issued under the manipulated headers; existing cookie storage alone was not used as evidence. |
| Full cycle and dedicated test-data cleanup | **PASS at HTTP level:** two polls created at the valid size boundaries; one reused for vote, identity-preserving edit and close/reopen. Authorized DELETE confirmation succeeded for both; their participant and management pages then showed Poll not found. | PO additionally inspected current production `polls.json` and confirmed absence of test-title fragments `size` and `accept`; exact ID-level storage verification was not performed. No existing polls were modified. Backup deletion and production due-cleanup invariants were not tested. |

### Focused Host-header observations

Five bounded GET comparisons used canonical DNS; HTTPS SNI/certificate verification stayed tied to `noxpoll.at`, while only the HTTP Host changed. No redirects were followed and no alternate virtual-host access was attempted.

| Request | Status | Sanitized Location | Application evidence / cookies |
| --- | --- | --- | --- |
| Normal canonical HTTPS | 200 | None | Application form; PHPSESSID issued. |
| Normal canonical HTTP | 301 | `https://noxpoll.at/` | No application rejection marker or cookie. |
| HTTPS, Host `attacker.invalid` | 301 | `http://attacker.invalid/` | No NoxPoll form, application-specific rejection marker or cookie; reproduced without forwarded headers. |
| HTTPS, Host `www.noxpoll.at` | 400 | None | `Bad Request: Invalid Host header.`; no cookie. |
| HTTPS, Host `noxpoll.at:443` | 200 | None | Application form; PHPSESSID issued. |

All responses advertised `Server: nginx`, which does not identify the component generating each response. Canonical HTTPS, the www rejection and explicit-port acceptance included HSTS `max-age=600000`; both redirects lacked an observed HSTS header. Both 200 responses carried restrictive CSP, no-referrer, nosniff and no-store/no-cache headers. No application rejection is inferred from the invalid-Host redirect. The mechanism behind explicit-port acceptance was not independently established; the PO accepts the observed behavior as default HTTPS port normalization. Remaining invalid/missing-Host variants were **NOT RUN** after the initial unexpected redirect.

**PO acceptance (2026-11-30):** the observed redirect, default-port behavior, functional body-limit evidence without layer attribution and remaining private-state limitations are accepted for the current scheduling MVP. They are explicit exceptions, not new verification claims. [TECHNICAL_DEBT.md](TECHNICAL_DEBT.md#mvp-001f-accepted-residual-risks-2026-11-30) owns residual risk and pre-release reassessment. No further infrastructure investigation/provider support request is required now. The PO formally closed MVP-001F on 2026-11-30 with these documented residual risks and evidence limitations; broader MVP release gates remain open.

### Reusable acceptance procedures

The following preserves the prepared procedures used for this acceptance, including stronger evidence requirements that were not fully achieved. The dated results and explicit PO exceptions above govern this package. Future live checks, merge, deployment or rollback require their own PO authorization; this consolidation authorizes none. Use only authorized disposable data, keep secrets private, and record unavailable evidence rather than infer it.

### SEC-01/02 — Complete cookie policy

After authorized hardening deployment, inspect actual `Set-Cookie` responses and browser storage in a fresh HTTPS session at `https://noxpoll.at/`:

| Cookie | Trigger | Required policy |
| --- | --- | --- |
| `PHPSESSID` | First admissible page request | `Secure`, `HttpOnly`, `SameSite=Lax`; PHP uses strict session mode. Lifetime/path/domain are inherited from PHP session configuration (usual defaults: session lifetime, `Path=/`, no Domain). Record actual target settings and verify appropriate lifetime and application scope without an unnecessarily broad domain. |
| `noxpoll_v_<poll-id>` | Successful vote, including edit; opening an answer with its participant code. Withdrawing the answer removes it | `Secure`, `HttpOnly`, `SameSite=Lax`, `Path=/`, host-only (no Domain), expiry approximately 31536000 seconds (one year) from issuance. Poll ID is the eight-character public ID, not a UUID. |
| `noxpoll_lang` | Explicit `?lang=de` / `?lang=en`, including the language switch; since NP-228 also a page below `/de/` or `/en/` whose language differs from the stored one | `Secure`, `HttpOnly`, `SameSite=Lax`, `Path=/`, host-only (no Domain), expiry approximately 31536000 seconds (one year) from issuance. |

Create a poll, vote from a separate participant session, then edit the response. Verify one participant remains with updated answers and the same identity; cookie proof values may be refreshed. Switch language and verify persistence after navigation without a `lang` parameter. Confirm the session remains usable through create, vote and management requests; strict mode alone is not a complete session-fixation test.

For local CLI-server HTTP, all three cookies retain `HttpOnly` and `SameSite=Lax`, but have no `Secure` attribute; the persistent cookie scope/lifetimes stay as above. This is intentional local behavior, already covered by the reported regression evidence. PHP's `HTTPS` server variable controls cookie Secure flags; arbitrary forwarded headers are ignored. Canonical production link generation alone does not prove HTTPS detection is correct. Escalate a target mismatch; do not automatically roll back.

### SEC-03 — Exact encoded request sizes (scheduling MVP only)

The 65536-byte / 64 KiB limit is exclusively for the current scheduling MVP. Future image/file uploads require a separate approved request, format, validation, storage, quota, retention, privacy and abuse policy.

The PHP guard checks `CONTENT_LENGTH` before session initialization, retention cleanup and request handling. Apache's `LimitRequestBody 65536` is configured in `public/.htaccess`; its actual target-host enforcement is not yet verified. A 413 response alone cannot identify the rejecting layer.

**Linux/WSL preparation (Python 3 and curl):** use a private temporary directory. Generate URL-encoded bytes with an asserted final length; do not pad JSON or count unencoded characters. The following only prepares files:

```bash
umask 077
probe_dir=$(mktemp -d)
export PROBE_DIR="$probe_dir"
python3 - <<'PY'
import os
from pathlib import Path
from urllib.parse import urlencode
root = Path(os.environ['PROBE_DIR'])
for size in (65535, 65536, 65537):
    base = urlencode({'probe': '', 'padding': ''}).encode('ascii')
    body = base + b'x' * (size - len(base))
    assert len(body) == size
    (root / f'probe-{size}.form').write_bytes(body)
PY
wc -c "$probe_dir"/*.form
```

**Non-creating request-limit probes:** after live-test authorization, send each file without `action`, CSRF token or cookies. Do not follow redirects. This avoids create/vote attempts and their rate counters, but admissible requests can still initialize sessions and trigger due retention cleanup. Record this side effect; these are not wholly state-free requests.

```bash
for size in 65535 65536 65537; do
  curl --http1.1 --silent --show-error --max-time 30 \
    -H 'Content-Type: application/x-www-form-urlencoded' -H 'Expect:' \
    --data-binary "@$probe_dir/probe-$size.form" \
    -D "$probe_dir/headers-$size.txt" -o "$probe_dir/response-$size.html" \
    -w "$size bytes: HTTP %{http_code}, uploaded %{size_upload} bytes\n" \
    'https://noxpoll.at/'
done
```

65535 and 65536 must pass the size guard; without valid CSRF/action these probes normally render HTTP 200 with a validation error and create no poll. That is not functional poll-creation evidence. 65537 must return HTTP 413. Validate actual body length/Content-Length using a private request capture if needed; early upstream rejection can stop transmission before all bytes are uploaded.

**Valid functional boundary cases:** use a fresh cookie jar, GET the form, extract its actual hidden `csrf` value, and prepare `application/x-www-form-urlencoded` fields `csrf`, `action=create`, a test `title`, and `dates` containing a JSON array of 1–24 valid future dates. Add `padding=''`, encode using `urlencode`, append ASCII `x` padding to that final field and assert final byte length as above. Keep the CSRF value paired with its cookie jar. The following prepares all three functional bodies and sends only the two admissible cases; it creates two disposable polls and requires corresponding live-test authorization:

```bash
curl --silent --show-error --max-time 30 -c "$probe_dir/session.cookies" \
  -o "$probe_dir/form.html" 'https://noxpoll.at/'
python3 - <<'PY'
import json, os, re
from datetime import datetime, timedelta, timezone
from pathlib import Path
from urllib.parse import urlencode
root = Path(os.environ['PROBE_DIR'])
page = (root / 'form.html').read_text(encoding='utf-8')
csrf = re.search(r'name="csrf" value="([a-f0-9]+)"', page)
assert csrf, 'No CSRF field; stop and investigate the GET response'
date = (datetime.now(timezone.utc) + timedelta(days=7)).date().isoformat()
for size in (65535, 65536, 65537):
    fields = {'csrf': csrf[1], 'action': 'create', 'title': f'Size acceptance {size}',
              'dates': json.dumps([date]), 'padding': ''}
    base = urlencode(fields).encode('ascii')
    assert len(base) <= size
    body = base + b'x' * (size - len(base))
    assert len(body) == size
    (root / f'create-{size}.form').write_bytes(body)
PY
for size in 65535 65536; do
  curl --http1.1 --silent --show-error --max-time 30 \
    -b "$probe_dir/session.cookies" -c "$probe_dir/session.cookies" \
    -H 'Content-Type: application/x-www-form-urlencoded' -H 'Expect:' \
    --data-binary "@$probe_dir/create-$size.form" \
    -D "$probe_dir/create-headers-$size.txt" -o "$probe_dir/create-response-$size.html" \
    -w "$size bytes, valid create: HTTP %{http_code}\n" 'https://noxpoll.at/'
done
```

Expect HTTP **303**, a valid poll Location and exactly one created poll per request. Follow each Location separately with the same jar and verify stored title/dates and share links. Respect existing create quotas/rate limits; a 429, CSRF failure or invalid date is not successful boundary acceptance.

Send a 65537-byte valid-form body both with its existing session and without cookies: expect 413, no `Set-Cookie`, no poll/session/rate-limit/retention state changes. Verify via authorized private state observation, including a due cleanup case with isolated fixtures. Never alter live retention markers or unrelated records for a probe. If safe observation is unavailable, report state invariants unverified rather than infer them from HTTP alone. A later admissible request may perform due cleanup.

```bash
for mode in existing-session no-session; do
  cookie_args=()
  if [ "$mode" = existing-session ]; then
    cookie_args=(-b "$probe_dir/session.cookies")
  fi
  curl --http1.1 --silent --show-error --max-time 30 "${cookie_args[@]}" \
    -H 'Content-Type: application/x-www-form-urlencoded' -H 'Expect:' \
    --data-binary "@$probe_dir/create-65537.form" \
    -D "$probe_dir/rejected-$mode.txt" -o "$probe_dir/rejected-$mode.html" \
    -w "65537 bytes, $mode: HTTP %{http_code}\n" 'https://noxpoll.at/'
done
```

**Prove webserver enforcement separately:** retain effective Apache configuration / provider confirmation and server-side request evidence that an oversized body was rejected before PHP. The application-specific body `Payload Too Large: Request body exceeds 64 KiB limit.` identifies the PHP guard; it does not prove `LimitRequestBody` worked. Status/body style alone is insufficient proof of upstream enforcement.

For HTTP/1.1 chunked requests, omit Content-Length and let curl frame the same bodies:

```bash
for size in 65535 65536 65537; do
  curl --http1.1 --silent --show-error --max-time 30 \
    -H 'Content-Type: application/x-www-form-urlencoded' -H 'Expect:' \
    -H 'Transfer-Encoding: chunked' -H 'Content-Length:' \
    --data-binary "@$probe_dir/probe-$size.form" \
    -D "$probe_dir/chunked-headers-$size.txt" \
    -o "$probe_dir/chunked-response-$size.html" \
    -w "$size decoded bytes, chunked: HTTP %{http_code}\n" \
    'https://noxpoll.at/'
done
```

The sizes refer to decoded entity bytes, excluding chunk framing. Record whether upstream accepts chunked transfer and whether it buffers/reframes before PHP. PHP's Content-Length-only guard cannot independently cover a body reaching it without Content-Length. 65537 decoded bytes must be rejected by the webserver limit; accepted boundary bodies should reach normal validation if chunked transfer is supported. An upstream blanket rejection of chunked requests proves only that transport policy, not the size boundary. If layer attribution is unavailable, webserver acceptance remains pending even with a 413. Do not disable the PHP guard, change hosting configuration or add diagnostic runtime code to obtain evidence under this procedure.

### SEC-05 — Host validation, actual share origins and forwarded isolation

Application policy is exact `noxpoll.at` under non-CLI-server SAPIs: aliases, explicit ports and missing/invalid Hosts are rejected if PHP receives them unchanged. Target observations differ for unknown Host routing and default-port acceptance, as recorded above and explicitly accepted by the PO. CLI-server development accepts only `localhost` or `127.0.0.1`, optionally with a port from 1 through 65535. This historical acceptance did not select a staging hostname; see the 2026-12-08 target strategy above.

After authorized deployment, GET the valid production origin, create a disposable poll, and inspect the actual participant and management share values on its created page. Expect exactly `https://noxpoll.at/p/<id>` and `https://noxpoll.at/p/<id>?manage=<token>`; management secrets must remain private. Repeat GET of that created-page URL with `X-Forwarded-Host: attacker.invalid`, `X-Forwarded-Proto: http` and `Forwarded: host=attacker.invalid;proto=http`. The exact share values must remain unchanged. Inspect real generated values, not just absence of the attacker's text on the start page. Local equivalents use exactly `http://localhost:<port>` or `http://127.0.0.1:<port>` according to the accepted Host; forwarded claims of HTTPS must not change them.

For forwarded-header cookie isolation, capture baseline `Set-Cookie` response headers without manipulated forwarded headers, then repeat the corresponding cookie-issuing requests with `X-Forwarded-Host: attacker.invalid`, `X-Forwarded-Proto: http` and `Forwarded: host=attacker.invalid;proto=http`, keeping the actual HTTPS origin and valid Host unchanged:

| Cookie | Required cookie-issuing request under manipulated forwarded headers |
| --- | --- |
| `PHPSESSID` | An admissible page request in a fresh session, without an existing session cookie, that actually issues `Set-Cookie: PHPSESSID=...`. Use a separate fresh session for the baseline. |
| `noxpoll_lang` | A request with an explicit `?lang=de` or `?lang=en` parameter that actually issues the language `Set-Cookie` header; use the same language parameter for the baseline. |
| `noxpoll_v_<poll-id>` | A successful authorized vote or vote edit on disposable test data, with valid CSRF and participant proof as applicable, that actually issues the participant-identity `Set-Cookie` header. Use the corresponding successful baseline operation and verify identity-preserving edits. |

Compare the attributes of each actual issued cookie with its baseline and the [SEC-01/02 policy](#sec-0102--complete-cookie-policy): Secure, HttpOnly, SameSite, Path, Domain/host-only scope and lifetime/expiry. Allow expected value changes and issuance-time shifts in expiry; forwarded headers must not alter policy. Existing browser cookie attributes alone are insufficient evidence, and a response without the respective `Set-Cookie` header does not verify that cookie's isolation. For the local HTTP equivalent, use forwarded claims of HTTPS and compare newly issued cookies with the local HTTP baseline; Secure must remain absent. These procedures require live-test authorization; the completed cookie-issuing checks are recorded in the acceptance results above.

Use the canonical HTTPS URL so DNS/TLS/SNI stay valid while testing HTTP Host separately:

```bash
curl --http1.1 --silent --show-error --max-time 30 \
  -H 'Host: attacker.invalid' -D - 'https://noxpoll.at/'
curl --http1.1 --silent --show-error --max-time 30 \
  -H 'Host: www.noxpoll.at' -D - 'https://noxpoll.at/'
curl --http1.1 --silent --show-error --max-time 30 \
  -H 'Host: noxpoll.at:443' -D - 'https://noxpoll.at/'
```

If a request reaches NoxPoll, expect HTTP 400 with `Bad Request: Invalid Host header.` before sessions, cleanup or mutations. Confirm no cookie or relevant state changes using authorized observation. Also verify missing/empty Host and invalid ports where the upstream permits such requests to reach PHP. HTTP/1.1 may reject missing Host upstream; use an appropriate raw client or HTTP/1.0 for layer-specific investigation without treating upstream behavior as PHP evidence.

A different virtual host, upstream 400/403/421, redirect, DNS failure or TLS failure does not demonstrate application Host rejection. Calling `https://www.noxpoll.at/` tests separate DNS/certificate/virtual-host behavior; do not expect PHP 400 merely because DNS resolves. Do not bypass certificate validation. Record upstream isolation separately and keep application acceptance pending if PHP was not reached. Valid forwarded headers must never rescue an invalid Host.

### Full-cycle acceptance and rollback gates

With authorized disposable fixtures, verify create, vote, identity-preserving edit, close/reopen and explicitly confirmed host deletion. Verify unexpired records survive cleanup; follow [NP-005](BACKLOG.md) for backup/restore acceptance rather than assuming active-data deletion changes backups.

If any check fails, report exact request, observed layer and failure to the Product Owner, preserving private evidence. Investigate within authorized scope and record unresolved acceptance. A revert requires separate review and **explicit Product Owner authorization for rollback, merge and deployment** before any action; after Slice 02 integration production delivery requires a fresh manual release. Never reset/delete actual poll data. Redeploy only after the proposed correction and delivery are authorized. All release decisions remain subject to [MVP_001.md](MVP_001.md) and [TECHNICAL_DEBT.md](TECHNICAL_DEBT.md).
