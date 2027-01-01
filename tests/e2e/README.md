# Frontend end-to-end tests

These tests use Chromium to exercise the [73 user-facing must-haves](../../FEATURES.md#1-user-facing-must-haves) through WordPress, Gutenberg and wp-mem. Each title begins with the **original feature issue** number. The separate test issues track the browser workflows. They do not change the Notion parity score.

## Run locally

Use Node.js 22.13 or newer, npm, PHP CLI 8.1 or newer with PDO SQLite, mbstring, GD and ZIP, plus curl and unzip. The first run downloads pinned WordPress 7.2 and SQLite Database Integration archives and checks their SHA-256 digests. The archives are cached in this directory under `.cache/`.

From the repository root, install Playwright and its browser once.

```sh
npm --prefix tests/e2e ci --ignore-scripts
(cd tests/e2e && npx playwright install --only-shell chromium)
```

The tests use the plugin’s compiled assets. After changing workspace sources, [rebuild the bundles](../../docs/databases.md#build-and-verify) first.

```sh
# Check that each feature has 2–5 distinct runnable tests.
npm --prefix tests/e2e run coverage

# Run the whole suite.
npm --prefix tests/e2e test

# Run one area or one feature. Keep the space after the number.
npm --prefix tests/e2e test -- portability.spec.mjs
npm --prefix tests/e2e test -- --grep "#4 "
```

On Linux, use `npx playwright install --with-deps --only-shell chromium` inside this directory if the browser's system libraries are missing. To inspect a failure, use the trace command Playwright prints from this directory. Screenshots, traces and error context are kept in `test-results/`.

## GitHub Actions

The [workflow](../../.github/workflows/e2e.yml) runs PHP syntax, unit, parity, integration and Blue Finch checks on every branch push except the generated `parity` branch. To run the full suite before opening a pull request, select the branch under **Actions → Frontend E2E → Run workflow**.

Pull requests and manual runs start two [required checks](https://github.com/WEELO-Factory/wp-mem/settings/rules) in parallel.

- **Unit and parity tests** also runs the [WordPress Abilities REST and MCP suites](../../docs/wordpress-com-mcp.md#verify-the-integration) on GitHub-hosted Ubuntu. A failure in either suite blocks merging.
- **Frontend E2E (Chromium)** rebuilds the frontend, verifies committed bundles and feature coverage, and runs all browser tests on an 8-vCPU Blacksmith x64 runner with six Playwright workers.

Each push to `main` runs the full suite with Chromium split across four GitHub-hosted Ubuntu runners. Each shard uses the [CI default](playwright.config.mjs) of two workers and finishes even if another shard fails. Failed browser jobs retain traces and screenshots for seven days.

A new commit on a pull request cancels its previous run. Each push to `main` and each manual run completes independently.

## How isolation works

The [setup script](setup.mjs) installs the checked-out plugin on a temporary WordPress site. Each test uses a copy of the clean database, a separate uploads directory, a loopback PHP server on a dynamically assigned port and fresh browser contexts. No existing WordPress site or account is used. WordPress handles authentication and permissions. A [local mailbox](wordpress/mail.php) captures messages at `wp_mail`, so the suite checks recipients, links and contents without sending mail or testing SMTP delivery.

Use the [fixtures](fixtures.mjs) to create prerequisites through the real REST API. Perform the action being tested in the browser and verify the outcome a person would see. Use a second account for access checks. Avoid fixed sleeps and shared data between cases. A saved change should survive reopening the page.

## Compare WordPress core with the workspace

Issues #723–745 cover the [23 workflows already in core](../../FEATURES.md#nice-to-have---already-in-wordpress-core). Run both variants of one scenario with `npm --prefix tests/e2e test -- --grep "#724 "` or all pairs with `npm --prefix tests/e2e test -- 'core-.*\.spec\.mjs'`.

[Each pair](core-workflows.mjs) starts with two copies of the same WordPress 7.2 database, captured before plugin activation. Both copies use Ipsum and the SQLite drop-in. The second activates only wp-mem. For pages, the pair compares the standalone block editor and site template with the embedded editor and workspace reader. Site administration stays in wp-admin. The public-site tests also use signed-out browser contexts.

The [service fixtures](wordpress/core-services.php) replay provider responses and directory metadata. The installer uses the pinned Two Factor archive in a separate plugin directory for each test. External HTTP stays blocked in WordPress. No live connections or credentials are required.

The tests check the saved result in WordPress and the workspace reader, including layout, MathML and interactive blocks. Check the linked issues for the comparison with Notion. Passing these tests alone doesn't establish parity.

## Launch settings

[Launch issues](../launch.json) map GitHub issue numbers to the settings marked **Launch** in the catalog.
For issue N, add `tests/launch-N.test.mjs`, `tests/e2e/launch-N.spec.mjs` and `tests/abilities/launch-N.php` in the same change.
Use `#N ` at the start of unit and browser test names. Add 2–5 runnable browser cases.
Register the issue number in the relevant abilities and call `mcp_feature( N )` in the PHP suite after testing those abilities.
Run `node tests/abilities/run.mjs --write-index` and include the updated [MCP index](../../docs/wordpress-com-mcp.md#launch-settings).
Coverage checks apply independently as each feature arrives. A partial set of suites fails the build.

## Feature index

Focused suites also cover empty Inbox recovery (#485), wiki root selection (#493), page ownership (#494), review after edits (#495), wiki inventory search (#497), rule invariants (#535), concurrent last-owner role changes (#553), wrapped search excerpts (#614), sidebar keyboard order (#615) and HTTPS login redirects (#637). Run them with `npm --prefix tests/e2e test -- --grep '#(485|493|494|495|497|535|553|614|615|637) '`.

The [workspace appearance tests](appearance.spec.mjs) cover [#452](https://github.com/WEELO-Factory/wp-mem/issues/452) separately from the Notion catalog. Run them with `npm --prefix tests/e2e test -- appearance.spec.mjs`.

Follow the feature name for its original issue, the test prefix for the suite, or the last column for the browser test issue. The [abilities suite](abilities.spec.mjs) also checks that documents, media, links, database rows and share links created through WordPress Abilities work in Gutenberg and the workspace.

| Catalog | Feature | Test prefix | Test issue |
| --- | --- | --- | --- |
| 003 | [Create a page inside a collection](https://github.com/WEELO-Factory/wp-mem/issues/4) | [#4](./editing.spec.mjs) | [#175](https://github.com/WEELO-Factory/wp-mem/issues/175) |
| 041 | [Headings, lists, checklists, toggles, quotes, dividers and callouts](https://github.com/WEELO-Factory/wp-mem/issues/5) | [#5](./editing.spec.mjs) | [#176](https://github.com/WEELO-Factory/wp-mem/issues/176) |
| 251 | [Inline text styles, links and code](https://github.com/WEELO-Factory/wp-mem/issues/6) | [#6](./editing.spec.mjs) | [#177](https://github.com/WEELO-Factory/wp-mem/issues/177) |
| 281 | [Insert blocks with a slash menu](https://github.com/WEELO-Factory/wp-mem/issues/7) | [#7](./editing.spec.mjs) | [#178](https://github.com/WEELO-Factory/wp-mem/issues/178) |
| 175 | [Type Markdown to format a block](https://github.com/WEELO-Factory/wp-mem/issues/8) | [#8](./editing.spec.mjs) | [#179](https://github.com/WEELO-Factory/wp-mem/issues/179) |
| 042 | [Actions on individual blocks](https://github.com/WEELO-Factory/wp-mem/issues/9) | [#9](./editing.spec.mjs) | [#180](https://github.com/WEELO-Factory/wp-mem/issues/180) |
| 305 | [Convert one block type to another](https://github.com/WEELO-Factory/wp-mem/issues/10) | [#10](./editing.spec.mjs) | [#181](https://github.com/WEELO-Factory/wp-mem/issues/181) |
| 043 | [Drag blocks into a new order](https://github.com/WEELO-Factory/wp-mem/issues/11) | [#11](./editing.spec.mjs) | [#182](https://github.com/WEELO-Factory/wp-mem/issues/182) |
| 193 | [Select several blocks together](https://github.com/WEELO-Factory/wp-mem/issues/12) | [#12](./content.spec.mjs) | [#183](https://github.com/WEELO-Factory/wp-mem/issues/183) |
| 060 | [Formatted code snippets](https://github.com/WEELO-Factory/wp-mem/issues/13) | [#13](./content.spec.mjs) | [#184](https://github.com/WEELO-Factory/wp-mem/issues/184) |
| 291 | [Simple grids inside documents](https://github.com/WEELO-Factory/wp-mem/issues/14) | [#14](./content.spec.mjs) | [#185](https://github.com/WEELO-Factory/wp-mem/issues/185) |
| 124 | [Attach files to pages](https://github.com/WEELO-Factory/wp-mem/issues/15) | [#15](./content.spec.mjs) | [#186](https://github.com/WEELO-Factory/wp-mem/issues/186) |
| 178 | [Display images, files, audio and video in the page](https://github.com/WEELO-Factory/wp-mem/issues/16) | [#16](./content.spec.mjs) | [#187](https://github.com/WEELO-Factory/wp-mem/issues/187) |
| 157 | [Keyboard navigation and editing commands](https://github.com/WEELO-Factory/wp-mem/issues/17) | [#17](./content.spec.mjs) | [#188](https://github.com/WEELO-Factory/wp-mem/issues/188) |
| 073 | [High-contrast reading and editing](https://github.com/WEELO-Factory/wp-mem/issues/18) | [#18](./content.spec.mjs) | [#189](https://github.com/WEELO-Factory/wp-mem/issues/189) |
| 299 | [Reusable page templates](https://github.com/WEELO-Factory/wp-mem/issues/19) | [#19](./content.spec.mjs) | [#190](https://github.com/WEELO-Factory/wp-mem/issues/190) |
| 223 | [Create, organize and manage pages](https://github.com/WEELO-Factory/wp-mem/issues/20) | [#20](./pages.spec.mjs) | [#191](https://github.com/WEELO-Factory/wp-mem/issues/191) |
| 197 | [Nest pages under one another](https://github.com/WEELO-Factory/wp-mem/issues/21) | [#21](./pages.spec.mjs) | [#192](https://github.com/WEELO-Factory/wp-mem/issues/192) |
| 192 | [Move a page to a new parent](https://github.com/WEELO-Factory/wp-mem/issues/22) | [#22](./pages.spec.mjs) | [#193](https://github.com/WEELO-Factory/wp-mem/issues/193) |
| 106 | [Make a copy of a page](https://github.com/WEELO-Factory/wp-mem/issues/23) | [#23](./pages.spec.mjs) | [#194](https://github.com/WEELO-Factory/wp-mem/issues/194) |
| 222 | [Links between pages](https://github.com/WEELO-Factory/wp-mem/issues/24) | [#24](./pages.spec.mjs) | [#195](https://github.com/WEELO-Factory/wp-mem/issues/195) |
| 162 | [Standalone page references in a document](https://github.com/WEELO-Factory/wp-mem/issues/25) | [#25](./pages.spec.mjs) | [#196](https://github.com/WEELO-Factory/wp-mem/issues/196) |
| 038 | [Backlinks to pages that cite the current page](https://github.com/WEELO-Factory/wp-mem/issues/26) | [#26](./pages.spec.mjs) | [#197](https://github.com/WEELO-Factory/wp-mem/issues/197) |
| 074 | [Copy a link to a specific block](https://github.com/WEELO-Factory/wp-mem/issues/27) | [#27](./pages.spec.mjs) | [#198](https://github.com/WEELO-Factory/wp-mem/issues/198) |
| 047 | [Show the path to parent pages](https://github.com/WEELO-Factory/wp-mem/issues/28) | [#28](./pages.spec.mjs) | [#199](https://github.com/WEELO-Factory/wp-mem/issues/199) |
| 274 | [A sidebar for browsing pages](https://github.com/WEELO-Factory/wp-mem/issues/29) | [#29](./navigation.spec.mjs) | [#200](https://github.com/WEELO-Factory/wp-mem/issues/200) |
| 276 | [Separate personal and shared areas in the sidebar](https://github.com/WEELO-Factory/wp-mem/issues/30) | [#30](./navigation.spec.mjs) | [#201](https://github.com/WEELO-Factory/wp-mem/issues/201) |
| 120 | [Pin frequently used pages](https://github.com/WEELO-Factory/wp-mem/issues/31) | [#31](./navigation.spec.mjs) | [#202](https://github.com/WEELO-Factory/wp-mem/issues/202) |
| 242 | [Reopen recently visited pages](https://github.com/WEELO-Factory/wp-mem/issues/32) | [#32](./navigation.spec.mjs) | [#203](https://github.com/WEELO-Factory/wp-mem/issues/203) |
| 238 | [Capture a note or task immediately](https://github.com/WEELO-Factory/wp-mem/issues/33) | [#33](./navigation.spec.mjs) | [#204](https://github.com/WEELO-Factory/wp-mem/issues/204) |
| 125 | [Find text in the current document](https://github.com/WEELO-Factory/wp-mem/issues/34) | [#34](./navigation.spec.mjs) | [#205](https://github.com/WEELO-Factory/wp-mem/issues/205) |
| 322 | [Search across the workspace](https://github.com/WEELO-Factory/wp-mem/issues/35) | [#35](./navigation.spec.mjs) | [#206](https://github.com/WEELO-Factory/wp-mem/issues/206) |
| 261 | [Narrow search by person, date or content type](https://github.com/WEELO-Factory/wp-mem/issues/36) | [#36](./navigation.spec.mjs) | [#207](https://github.com/WEELO-Factory/wp-mem/issues/207) |
| 240 | [Jump to a page from the keyboard](https://github.com/WEELO-Factory/wp-mem/issues/37) | [#37](./navigation.spec.mjs) | [#208](https://github.com/WEELO-Factory/wp-mem/issues/208) |
| 316 | [A shared wiki for team knowledge](https://github.com/WEELO-Factory/wp-mem/issues/38) | [#38](./navigation.spec.mjs) | [#209](https://github.com/WEELO-Factory/wp-mem/issues/209) |
| 143 | [In-product help and documentation](https://github.com/WEELO-Factory/wp-mem/issues/39) | [#39](./navigation.spec.mjs) | [#210](https://github.com/WEELO-Factory/wp-mem/issues/210) |
| 095 | [Store records as pages in a database](https://github.com/WEELO-Factory/wp-mem/issues/40) | [#40](./database.spec.mjs) | [#211](https://github.com/WEELO-Factory/wp-mem/issues/211) |
| 092 | [Typed fields and automatic metadata](https://github.com/WEELO-Factory/wp-mem/issues/41) | [#41](./database.spec.mjs) | [#212](https://github.com/WEELO-Factory/wp-mem/issues/212) |
| 134 | [Open a database as its own page](https://github.com/WEELO-Factory/wp-mem/issues/42) | [#42](./database.spec.mjs) | [#213](https://github.com/WEELO-Factory/wp-mem/issues/213) |
| 151 | [Place a database inside a document](https://github.com/WEELO-Factory/wp-mem/issues/43) | [#43](./database.spec.mjs) | [#214](https://github.com/WEELO-Factory/wp-mem/issues/214) |
| 163 | [Show a linked view of an existing database](https://github.com/WEELO-Factory/wp-mem/issues/44) | [#44](./database.spec.mjs) | [#215](https://github.com/WEELO-Factory/wp-mem/issues/215) |
| 293 | [View records in an editable table](https://github.com/WEELO-Factory/wp-mem/issues/45) | [#45](./database.spec.mjs) | [#216](https://github.com/WEELO-Factory/wp-mem/issues/216) |
| 164 | [Compact list of records](https://github.com/WEELO-Factory/wp-mem/issues/46) | [#46](./database.spec.mjs) | [#217](https://github.com/WEELO-Factory/wp-mem/issues/217) |
| 045 | [Kanban board grouped by status](https://github.com/WEELO-Factory/wp-mem/issues/47) | [#47](./database.spec.mjs) | [#218](https://github.com/WEELO-Factory/wp-mem/issues/218) |
| 056 | [Plot dated records on a calendar](https://github.com/WEELO-Factory/wp-mem/issues/48) | [#48](./database.spec.mjs) | [#219](https://github.com/WEELO-Factory/wp-mem/issues/219) |
| 312 | [Save view layouts, sorting and grouping](https://github.com/WEELO-Factory/wp-mem/issues/49) | [#49](./views.spec.mjs) | [#220](https://github.com/WEELO-Factory/wp-mem/issues/220) |
| 097 | [Filter operators for database fields](https://github.com/WEELO-Factory/wp-mem/issues/50) | [#50](./views.spec.mjs) | [#221](https://github.com/WEELO-Factory/wp-mem/issues/221) |
| 239 | [Apply common filters in one click](https://github.com/WEELO-Factory/wp-mem/issues/51) | [#51](./views.spec.mjs) | [#222](https://github.com/WEELO-Factory/wp-mem/issues/222) |
| 234 | [Choose the fields shown in each view](https://github.com/WEELO-Factory/wp-mem/issues/52) | [#52](./views.spec.mjs) | [#223](https://github.com/WEELO-Factory/wp-mem/issues/223) |
| 093 | [Find a record within one database](https://github.com/WEELO-Factory/wp-mem/issues/53) | [#53](./views.spec.mjs) | [#224](https://github.com/WEELO-Factory/wp-mem/issues/224) |
| 244 | [Link records across databases](https://github.com/WEELO-Factory/wp-mem/issues/54) | [#54](./views.spec.mjs) | [#225](https://github.com/WEELO-Factory/wp-mem/issues/225) |
| 307 | [Show a relationship from both ends](https://github.com/WEELO-Factory/wp-mem/issues/55) | [#55](./views.spec.mjs) | [#226](https://github.com/WEELO-Factory/wp-mem/issues/226) |
| 096 | [Templates for recurring database entries](https://github.com/WEELO-Factory/wp-mem/issues/56) | [#56](./views.spec.mjs) | [#227](https://github.com/WEELO-Factory/wp-mem/issues/227) |
| 254 | [Use a template for a new record’s page](https://github.com/WEELO-Factory/wp-mem/issues/57) | [#57](./views.spec.mjs) | [#228](https://github.com/WEELO-Factory/wp-mem/issues/228) |
| 091 | [Optimize loading for large database views](https://github.com/WEELO-Factory/wp-mem/issues/58) | [#58](./views.spec.mjs) | [#229](https://github.com/WEELO-Factory/wp-mem/issues/229) |
| 270 | [Share a page through a permission-aware link](https://github.com/WEELO-Factory/wp-mem/issues/59) | [#59](./collaboration.spec.mjs) | [#230](https://github.com/WEELO-Factory/wp-mem/issues/230) |
| 141 | [Invite an outside collaborator to one page](https://github.com/WEELO-Factory/wp-mem/issues/60) | [#60](./collaboration.spec.mjs) | [#231](https://github.com/WEELO-Factory/wp-mem/issues/231) |
| 165 | [Edit the same page together in real time](https://github.com/WEELO-Factory/wp-mem/issues/61) | [#61](./collaboration.spec.mjs) | [#232](https://github.com/WEELO-Factory/wp-mem/issues/232) |
| 228 | [Show other editors’ presence on the page](https://github.com/WEELO-Factory/wp-mem/issues/62) | [#62](./collaboration.spec.mjs) | [#233](https://github.com/WEELO-Factory/wp-mem/issues/233) |
| 064 | [Discuss a page in comments](https://github.com/WEELO-Factory/wp-mem/issues/63) | [#63](./collaboration.spec.mjs) | [#234](https://github.com/WEELO-Factory/wp-mem/issues/234) |
| 150 | [Attach comments to selected text](https://github.com/WEELO-Factory/wp-mem/issues/64) | [#64](./collaboration.spec.mjs) | [#235](https://github.com/WEELO-Factory/wp-mem/issues/235) |
| 063 | [Resolve and reopen discussion threads](https://github.com/WEELO-Factory/wp-mem/issues/65) | [#65](./collaboration.spec.mjs) | [#236](https://github.com/WEELO-Factory/wp-mem/issues/236) |
| 183 | [Mention people, pages and dates in text](https://github.com/WEELO-Factory/wp-mem/issues/66) | [#66](./collaboration.spec.mjs) | [#237](https://github.com/WEELO-Factory/wp-mem/issues/237) |
| 201 | [Notify people about mentions and replies](https://github.com/WEELO-Factory/wp-mem/issues/67) | [#67](./collaboration.spec.mjs) | [#238](https://github.com/WEELO-Factory/wp-mem/issues/238) |
| 148 | [One inbox for updates](https://github.com/WEELO-Factory/wp-mem/issues/68) | [#68](./collaboration.spec.mjs) | [#239](https://github.com/WEELO-Factory/wp-mem/issues/239) |
| 111 | [Deliver important alerts by email](https://github.com/WEELO-Factory/wp-mem/issues/69) | [#69](./collaboration.spec.mjs) | [#240](https://github.com/WEELO-Factory/wp-mem/issues/240) |
| 326 | [Bring in a ZIP archive](https://github.com/WEELO-Factory/wp-mem/issues/70) | [#70](./portability.spec.mjs) | [#241](https://github.com/WEELO-Factory/wp-mem/issues/241) |
| 174 | [Read Markdown and plain-text files](https://github.com/WEELO-Factory/wp-mem/issues/71) | [#71](./portability.spec.mjs) | [#242](https://github.com/WEELO-Factory/wp-mem/issues/242) |
| 077 | [Turn CSV files into databases](https://github.com/WEELO-Factory/wp-mem/issues/72) | [#72](./portability.spec.mjs) | [#243](https://github.com/WEELO-Factory/wp-mem/issues/243) |
| 218 | [Download individual pages in usable formats](https://github.com/WEELO-Factory/wp-mem/issues/73) | [#73](./portability.spec.mjs) | [#244](https://github.com/WEELO-Factory/wp-mem/issues/244) |
| 090 | [Download a database or view as CSV](https://github.com/WEELO-Factory/wp-mem/issues/74) | [#74](./portability.spec.mjs) | [#245](https://github.com/WEELO-Factory/wp-mem/issues/245) |
| 303 | [Recover deleted pages from the trash](https://github.com/WEELO-Factory/wp-mem/issues/75) | [#75](./portability.spec.mjs) | [#246](https://github.com/WEELO-Factory/wp-mem/issues/246) |
| 310 | [Inspect and restore earlier page revisions](https://github.com/WEELO-Factory/wp-mem/issues/76) | [#76](./portability.spec.mjs) | [#247](https://github.com/WEELO-Factory/wp-mem/issues/247) |
