# wp-mem 0.0.7 QA results

20 December 2026 · [Release source](https://github.com/WEELO-Factory/wp-mem/tree/9ac7006d6375a79be05e0f829fcea72a1dc3d995) · [Live parity dashboard](https://github.com/WEELO-Factory/wp-mem/blob/parity/README.md) · [195 criteria](criteria.csv) · [Browser results](browser.csv)

**Nine gaps from 0.0.6 reproduced on 0.0.7.** Prioritize [Notion import](https://github.com/WEELO-Factory/wp-mem/issues/70). A three-level project became flat, and the same two task records appeared in two databases and as standalone pages. The importer reported no warning.

## What counts as complete

This review covers the 73 original must-have issues. The 15 newer launch issues ran in the release suite. Their 60 acceptance checks are outside the original worksheet and remain open for review.

| Check type | Completed | Outstanding |
| --- | ---: | --- |
| wp-mem behavior | 154 passed | 10 failed and 4 partial |
| Direct Notion comparison | 8 completed | 18 partial and 1 pending |
| Total | 162 of 195 | 33 |

The comparison check asks for an observed result and a description of any difference. Checking it records that the comparison was performed. Only a match with all other criteria satisfied and passing tests earns [parity sign-off](https://github.com/WEELO-Factory/wp-mem/blob/9ac7006d6375a79be05e0f829fcea72a1dc3d995/README.md#update-parity).

- **Matched** on [slash insertion](https://github.com/WEELO-Factory/wp-mem/issues/7), [page nesting](https://github.com/WEELO-Factory/wp-mem/issues/21), [internal links](https://github.com/WEELO-Factory/wp-mem/issues/24), [breadcrumbs](https://github.com/WEELO-Factory/wp-mem/issues/28) and [keyboard search](https://github.com/WEELO-Factory/wp-mem/issues/37).
- **Close** on [Markdown shortcuts](https://github.com/WEELO-Factory/wp-mem/issues/8) and [reusable agendas](https://github.com/WEELO-Factory/wp-mem/issues/19). The quote shortcut and template scope differ. Both await sign-off.
- **Fell short** on [returning to selected text](https://github.com/WEELO-Factory/wp-mem/issues/64). The quote and reply survived, but the reader could not navigate back to the words.

The [worksheet](criteria.csv) records each observation and remaining limit. The four partial behavior checks concern opening a relation directly, idle presence expiry, the exact cross-author mail workflow, and warnings for silent import changes.

## Reproduced gaps

Each row names one failing browser case. Import affected two acceptance criteria. The other eight cases affected one each.

| Issue | Reproduction and outcome |
| --- | --- |
| [#70 · Import](https://github.com/WEELO-Factory/wp-mem/issues/70) | Import [Atlas](fixtures/atlas.zip). Expect three nested pages, one database and two records. Five standalone pages and two databases appeared. All three document parent IDs were zero. Two titles appeared twice. Links, rows and both assets survived. |
| [#42 · Saved view](https://github.com/WEELO-Factory/wp-mem/issues/42) | Select a named board and open its copied URL in a fresh tab as the same user. The database opens in the default table. The saved board remains available manually. |
| [#27 · Block link](https://github.com/WEELO-Factory/wp-mem/issues/27) | Follow the copied link as another reader before and after inserting a paragraph above the target. Its ID survived, but its top was 1,842 then 1,874 pixels down a 1,000-pixel viewport. |
| [#67 · Inbox](https://github.com/WEELO-Factory/wp-mem/issues/67) | Mention a recipient in the second discussion. The alert opens the article with Discuss closed and the intended thread hidden. |
| [#35 · Search](https://github.com/WEELO-Factory/wp-mem/issues/35) | Search a phrase that appears in a page, a record and a comment. All three appear. Choosing the comment opens only the parent article. |
| [#64 · Anchored note](https://github.com/WEELO-Factory/wp-mem/issues/64) | Select a phrase in reading mode, attach a note, reply, edit nearby text and reload. The preserved quote provides no way to return to the text. |
| [#62 · Presence](https://github.com/WEELO-Factory/wp-mem/issues/62) | Edit together as a second user. The roster follows the current block and removes the departing user, but identifies the active writer as viewing. |
| [#34 · Find](https://github.com/WEELO-Factory/wp-mem/issues/34) | Select text in the reader, find a match, search for a missing term and press Escape. The selection clears. The text itself stays intact. |
| [#41 · Validation](https://github.com/WEELO-Factory/wp-mem/issues/41) | Enter an unsupported tag and press Enter then Tab. The tag disappears without a message. The API rejected all six invalid property types and preserved the original values. |

## Test runs

| Suite on the release commit | Outcome |
| --- | --- |
| Unit and dashboard tests | 451 passed, including the 444 tests the dashboard runs |
| Release Chromium suite | 228 passed across 88 features |
| Local WordPress Abilities REST | 8,299 assertions passed for 150 abilities |
| Local MCP adapter | 10,399 assertions passed for the same abilities |
| Supplemental Chromium suite | 48 passed and 9 failed. A clean replay reproduced the same 9 failures. |

The initial unchanged 0.0.6 suite also encountered two new permission boundaries. In 0.0.7, a reader cannot automatically see unattached media and an Editor cannot automatically reshare another owner’s page. The bundled tests verify both restrictions before checking downloads from an accessible parent and Share on the Editor’s own page. Both passed. The release assets rebuilt byte for byte.

In the clean replay the 500-row CSV took 2,536 ms to import. The first 25 records used 9,997 response bytes. From opening the tracker, the first row was usable after 255 ms and opened by 325 ms. Applying the east filter took 245 ms to show the first 25 results. All ten pages together matched the 250 expected titles. Both full sort orders matched all 500 expected IDs. These timings describe one local Chromium and SQLite run.

## Evidence boundaries

The new runs used isolated WordPress 7.2 installations with SQLite Database Integration 3.2.1, Chromium, Node.js 26 and PHP 8.6. REST and MCP cover overlapping cases. The dashboard reads unit tests and GitHub issue checklists and labels. Supplemental browser failures appear there through the gap labels.

Live Notion observations and WordPress.com mailbox and permission evidence are from 19 December and the 0.0.6 QA pass. The local retest did not repeat hosted actions. Both intended recipients received a mention, one reply reached the intended participant and one separate invitation reached Spam. The invitation omitted the page title. No private discussion text appeared in the bodies. The evidence did not include clicking links from the mail client. Notion discussion delivery still needs a second eligible recipient.

The original import test used an actual export of a disposable project. The shared fixture replaces the workspace object IDs consistently in paths and links. The clean replay with that fixture reproduced the original results. Private URLs, credentials, recipient addresses, raw browser traces and mailbox screenshots are excluded.

## Reproduce the supplemental suite

Use a clone with the release commit available, the [release browser prerequisites](https://github.com/WEELO-Factory/wp-mem/blob/9ac7006d6375a79be05e0f829fcea72a1dc3d995/tests/e2e/README.md#run-locally), Python 3 and Pandoc. From this report directory run the full suite or just the import case.

```sh
bash run.sh
bash run.sh --grep '#70[.]1'
```

[The runner](run.sh) exports the pinned commit to a temporary directory, validates the fixture, copies in the [supplemental cases](tests/) and runs Playwright. A nonzero exit is expected while these gaps remain. The printed directory contains local results. Keep raw traces private. For a standalone copy set `WP_MEM_REPO` to an existing wp-mem clone.
