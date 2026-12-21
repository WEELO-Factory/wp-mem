# wp-mem 0.0.6 · Acceptance and parity QA

19 December 2026 · [Release source](https://github.com/WEELO-Factory/wp-mem/tree/df5e26eb83ceac39272f92984b576d5d59625272) · [73 features](features.csv) · [195 acceptance criteria](criteria.csv) · [Supplemental tests](evidence/browser.csv) · [Hosted MCP operations](evidence/hosted.csv)

**Hold parity sign-off.** Start with the Notion importer. A genuine export of three nested pages and one database became five top-level pages and two databases, without a warning. A user could accept a migration that silently changed their workspace.

## Results

The checks below use the original issue wording. Each criterion has one result. A test may exercise several criteria, and a single criterion may need multiple tests.

| Scope | Results |
| --- | --- |
| 168 wp-mem acceptance criteria | 154 passed, 10 failed and 4 have incomplete evidence |
| 73 features, grouped by the wp-mem checks alone | 62 passed all those checks, 9 had a failure and 2 have only incomplete evidence remaining |
| 19 priority checks from phase one | 16 passed, 2 failed (#67.2 and #70.1) and 1 is partial (#69.1) |
| 27 explicit Notion comparison criteria | 5 matched, 2 came close, 1 fell short, 18 were partial and 1 remains pending |

The feature summary keeps comparison results separate. A passing wp-mem check establishes the tested outcome on this release. Full parity still requires the outstanding comparison work and hosted evidence. No GitHub checkboxes, labels or project statuses were changed.

## Nine reproducible failures

The priorities below reflect impact observed in this run. They are recommendations for triage. The [browser ledger](evidence/browser.csv) provides test file locations, durations and links to local evidence. The two import failures share one test.

### 1. High · Notion import changes the page tree and duplicates content · #70.1 and #70.2

1. Import [the anonymized test export](fixtures/atlas.zip) using Markdown and CSV. It contains Atlas → Review → Schedule, a two-row task database, an image and a PDF.
2. Open each imported page and inspect its parent. Inspect the database list, the page list, and the headings inside Atlas and Review.
3. All three parent IDs were zero. There were two versions of Atlas Tasks and two extra standalone pages named after the task rows. Atlas and Review both displayed their title twice. The import reported zero warnings.
4. Both child links navigated correctly, the two task rows were present and both downloaded assets matched the original bytes.

The original run used a real Notion export from a disposable project. The shared fixture replaces six Notion object IDs consistently in filenames and links. The CSV data and both attachments are unchanged. A replay of all 57 supplemental tests on 21 December 2026 with this fixture reproduced the same 48 passes and nine failures on 0.0.6.

The export pairs an ordinary CSV with an `_all.csv` file and includes separate record Markdown. The [importer](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/includes/transfer.php#L1547-L1650) processes file paths separately. Inspect how it matches folder names to filenames carrying Notion IDs and distinguishes records from ordinary pages. Rerun against the same archive after any change. [Imported content](evidence/imported-pages.png)

### 2. High · Saved database links reopen the wrong view · #42.2

Select a named private board with status lanes and a priority sort. Copy its address and open a fresh tab as the same user. The database opens in its default table. The board remains available in the picker. This loses the shared view context without losing the saved configuration. [Selected board](evidence/saved-board.png) · [Reopened table](evidence/reopened-table.png)

### 3. Medium · The copied block link leaves the target off screen · #27.2

Copy the link to a paragraph below 48 other paragraphs. Open it as a different reader, insert another paragraph above it and reopen the same link. The target still exists and retains its identifier, but its top was 1,809 and then 1,842 pixels down in a 1,000-pixel viewport. The hosted resolver independently found the same block after its index changed. [Reader after navigation](evidence/block-arrival.png)

### 4. Medium · Inbox alerts stop at the article · #67.2

Post two discussions and mention the second account in the second one. Follow its Inbox alert. The intended article opened with Discuss closed and no matching thread visible. Reproduced locally and on staging. Revoking the grant removed the alert and blocked both the article and the discussion. [Recipient view](evidence/inbox-destination.png)

### 5. Medium · Workspace search loses comment context · #35.1

Place a shared phrase in a page, a comment and a record. Search for it and open all three. The page and record open correctly. The comment result opens its parent article, leaving the discussion closed and the matching text hidden. [Search destination](evidence/search-destination.png)

### 6. Medium · A reading note cannot return to its quoted text · #64.2

Select “budget” in the reader, add an anchored editorial note and reply. Edit nearby words and reload. The quote and reply survive, but the discussion provides no way to return to the selected words. In the corresponding Notion check the inline marker and thread remained together. [Reopened note](evidence/note-quote.png)

### 7. Medium · Active writers appear as viewers · #62.1

Open the same page in two accounts. In Edit together, modify the first block, wait for the save and move focus to block two. The other account’s roster showed “editor · viewing · Block 1” and then “editor · viewing · Block 2”. The participant disappeared on explicit exit. The status was wrong while the block numbers were correct.

### 8. Usability · Find clears a reader’s selection · #34.2

Select “here”, open Find, search for another word, search for an absent term and press Escape. The no-match state and saved text were correct. The selection was empty after dismissal. This finding applies to the reader. It does not establish a lost editor caret or lost edits.

### 9. Usability · An invalid tag disappears without feedback · #41.1

On a record with Docs already selected, type an unlisted tag, press Enter, then Tab. Save stays disabled and the input disappears without an explanation. The existing value remains. Separately, the API rejected invalid writes for all six tested field types and preserved previous data. [Tag control](evidence/tag-message.png)

## Hosted checks

WordPress.com staging ran the authorized release with separate Administrator, Editor and Author accounts. The hosted MCP checks used the Administrator and Author. The Editor also exercised the browser workflow. Local tests used fresh Administrator, Editor and Subscriber sessions as appropriate.

- **Discovery** covered all 110 mapped abilities, with 44 read and 66 write schemas described.
- **Execution** included 107 successful calls across 38 distinct abilities and 13 expected permission denials. One additional ability, `update-document`, was exercised only through a denial. The remaining 71 were described only. The [hosted ledger](evidence/hosted.csv) separates actual calls by role from local coverage. The per-feature counts in the worksheet describe related operations, not a result for each criterion.
- **Page access** began with zero matches for the Author. Adding four private pages left zero results, excerpts and author facets. A comment-only invitation exposed just the invited page. Direct reads of its parent, sibling and child, an edit and a sibling export were denied. Revocation took access back to zero. A subsequent restore preserved those restrictions.
- **Record access** held the Author’s visible match count at one while the Administrator saw two. A restricted direct read and a write were denied. Board, list, table and calendar agreed on the visible record, status and date. Full and filtered CSV exports returned two and one accessible rows respectively. Neither exposed the private match.
- **Recovery** included an independent non-admin restoration on local WordPress with a working parent link and byte-identical PDF. The staging restore retained the private body and parent. In Edit together, concurrent changes at opposite ends of one paragraph and a pending offline change both converged in separate local accounts and in the latest revision. This covers the tested edits only.

### Mail receipt

The catchall owner supplied the recipient evidence. These times use the mail client’s display. The screenshots are excluded from the package.

| Time | Evidence | Conclusion |
| --- | --- | --- |
| 12:07 | One invitation to the Author, found in Spam | Delivery confirmed. The subject omitted the page title and the generic body contained no private discussion text. The invitation identified the intended page. |
| 12:07 | One mention addressed to the Author and one to the Editor | Both bodies were generic and displayed the route to page 166. No private discussion text or duplicate was visible. |
| 12:10 | One reply addressed to the Author | The generic body displayed the route to page 170. No Editor copy or duplicate was reported. |
| 12:15 | Notion export notification | Confirms an export receipt only. |

The mention and reply subjects included page titles. The [invitation subject](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/includes/sharing.php#L2179-L2209) says “invited you to collaborate on a page” without the page title. The catchall owner found exactly one invitation in Spam. This confirms delivery to the mailbox and separately records the spam classification. The cause of that classification is unknown.

The displayed destinations matched the intended pages. Opening links from the mail client was not observed. The staging invitation was redeemed directly during the test and later revoked.

## Notion comparisons

The [worksheet](criteria.csv) separates observations for each app. Filter **Assessment type** to **Notion comparison**. One private Notion account was available. Work used a disposable project, real page hierarchy, task database, templates, comments, attachments, version history and export.

- **Matched** on slash insertion and cancellation, three-level navigation, retargeting a text link, breadcrumbs and keyboard search.
- **Close** on Markdown shortcuts and reusable agendas. A greater-than sign starts a toggle in Notion and a quote in WordPress. Notion used a database template and wp-mem used an unsynced pattern. Both kept edits independent.
- **Fell short** on returning from an anchored discussion to the quoted text.
- **Partial** means the observed workflows differed in inputs, actions or roles. The worksheet records the specific limit for each. The single pending comparison is Notion mention and reply delivery under comparable settings. It requires a second eligible recipient.

The 27 explicit checkboxes do not cover every workflow across all 73 features. Matching one of these checks does not sign off a whole feature.

## Scale and accessibility

The [500-row tracker](evidence/timing.csv) contained 15,413 CSV bytes. Its first response contained 25 rows and 9,997 bytes. In the initial run the import took 2,543 ms, a row was enabled after 231 ms and the first document was open by 295 ms from opening the database. All 500 memberships were indexed. Sorting both directions returned the expected ordered IDs without gaps or duplicates. Filtering to east returned exactly 250.

The [visible filter check](evidence/filter.csv) timed Apply through the appearance of the expected titles and an enabled first row. The focused run took 246 ms for the first 25 matches. All ten pages together matched the complete expected set. These are local Chromium and SQLite observations, not production performance estimates. Inline edits were paced to let the view refresh. Two exploratory runs encountered a disappearing next popover during faster edits. That timing issue is unconfirmed.

The [keyboard capture](evidence/keyboard-return.png) and [forced-colors review](evidence/contrast.jpg) cover visible focus, selection and controls in Chromium. A physical high-contrast setup and screen-reader testing remain outside this run.

## Reproduce the results

The baseline is tag `0.0.6` at `df5e26eb83ceac39272f92984b576d5d59625272`. The built assets matched the release byte for byte. The local environment used WordPress 7.2, SQLite Database Integration 3.2.1, PHP 8.6, Node.js 26 and Chromium through Playwright 1.66.

| Suite | Outcome |
| --- | --- |
| Unit and dashboard tests | 355 passed |
| [Release browser suite](evidence/baseline.csv) | 177 passed across 73 features |
| WordPress Abilities REST | 5,378 assertions passed across 110 abilities |
| Local MCP adapter | 6,569 assertions passed across the same abilities |
| [Supplemental browser suite](evidence/browser.csv) | 48 passed and 9 failed in the final 57-test run |

The first run and its clean replay each had 47 passes and the same nine failures. The final suite adds a second permalink configuration and strengthens the existing tracker test with a UI filter and pagination check. The supplemental tests live outside the release suite so they can be run against the pinned source without changing the plugin.

With the [release browser prerequisites](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/README.md#run-locally), Pandoc, Python 3 and a clone containing the release commit, run the following from the folder containing this report.

```sh
bash run.sh
```

For a standalone copy, point `WP_MEM_REPO` at the clone. To reproduce only the import result, run the following.

```sh
WP_MEM_REPO=/path/to/wp-mem bash run.sh --grep '#70[.]1'
```

[The runner](run.sh) verifies the archive checksum, creates a temporary release tree and prints the results directory. It uses isolated test databases and intercepted local mail. A failing assertion returns a nonzero exit code. The run leaves local artifacts for inspection. Keep raw traces, tokens and logs private. It does not contact the staging site or live Notion workspace.

## Cleanup and remaining evidence

The test invitation was revoked. Staging showed no remaining grants, active invitation or share link on the test page. Five test documents, three records and their database were moved to Trash. The test query returned zero matches and the Author had no remaining test updates. The Notion test project was moved to Trash. The two staging test accounts were retained. No permanent deletion or plugin changes were made.

The four partial wp-mem checks are direct relation navigation (#54.2), idle presence expiry beyond explicit departure (#62.2), the exact cross-author and email click-through scenario (#69.1), and reporting silent import changes (#70.3). Raw mail, private URLs, live credentials and staging payloads are excluded.
