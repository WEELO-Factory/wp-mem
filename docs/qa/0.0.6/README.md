# wp-mem 0.0.6 · QA coverage audit

19 December 2026 · [Release source at df5e26eb](https://github.com/WEELO-Factory/wp-mem/tree/df5e26eb83ceac39272f92984b576d5d59625272) · [Release CI](https://github.com/WEELO-Factory/wp-mem/actions/runs/50440915820) · [Parity dashboard](https://github.com/WEELO-Factory/wp-mem/blob/parity/README.md)

**All 73 features have passing tests. Of 195 acceptance criteria, 84 have sufficient local evidence, 76 need stronger automated checks and 35 call for comparison, observation or a live setup.** The 76 partial checks span 51 features. A gap in the evidence does not establish a defect.

[Open the 195-row QA worksheet](criteria.csv) to filter by feature, area, assessment or priority. The five reports below link each original criterion to the relevant test source or a specific comparison task.

The [second QA pass](phase-2/README.md) records the follow-up browser tests, hosted checks and Notion comparisons for 0.0.6. Both reports describe that release.

## Coverage by area

| Report | Features | Criteria | Covered | Partial | Notion | Hands-on | Live setup |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| [Writing and editing](writing.md) | 16 | 48 | 13 | 20 | 13 | 2 | 0 |
| [Pages, navigation and search](pages.md) | 20 | 52 | 29 | 14 | 8 | 1 | 0 |
| [Databases and project tracking](databases.md) | 19 | 47 | 21 | 26 | 0 | 0 | 0 |
| [Collaboration and sharing](collaboration.md) | 11 | 29 | 12 | 11 | 4 | 0 | 2 |
| [Portability and recovery](portability.md) | 7 | 19 | 9 | 5 | 2 | 2 | 1 |
| **Total** | **73** | **195** | **84** | **76** | **27** | **5** | **3** |

Each row receives one assessment, based on the most important remaining step.

- **Covered** means passing assertions exercise the requested behavior and outcome. Several tests can contribute evidence, including WordPress integration tests that read back saved state or check permissions.
- **Partial** means a material step, user role, data shape or expected outcome still needs an assertion. A model test alone cannot establish that the same interaction works in WordPress. The report names the missing check.
- **Notion** marks the 27 issue checkboxes that explicitly request a side-by-side comparison. Compare all 73 workflows before claiming full parity. Record whether each matches, comes close or falls short, with steps for any meaningful difference.
- **Hands-on** covers focus after closing menus (#17.2), contrast and selection (#18.2), following the help as a new user (#39.2), and opening exported documents and CSV files in independent tools (#73.1 and #74.2).
- **Live setup** covers actual mail receipt and recipient privacy (#69.1–2) and a genuine Notion export with files and links (#70.1). Local mail interception and a generated archive already cover parts of these flows.

## Where to start

The worksheet marks 19 checks **First**. This suggested order puts access, lost changes and data integrity ahead of lower-risk gaps. The order does not change the project board.

1. **Access and revocation** · #35.2, #53.2, #60.1–2, #67.2. Give a guest access to one page with a private parent, sibling and child. Check links, workspace and database search, counts, inbox and notifications before and after revocation.
2. **Concurrent editing and recovery** · #61.2–3, #75.1–2. Have two editors type in the same paragraph. Disconnect one with pending changes, reconnect and compare both sessions with the saved revision. Separately, restore a private nested page with a link and attachment as a non-admin.
3. **Database consistency and scale** · #44.2, #47.2–3, #48.2, #58.1 and #58.3. Track one record across two linked pages, the board, table and calendar. The browser pagination fixture has 26 rows. For a large import, record row count, bytes, index state and the elapsed time until the first row opens. Compare all IDs after changing sort or filter and record interaction latency. Test duration alone cannot answer this.
4. **Transfer and mail** · #69.1–2, #70.1, #73.2. Use a fresh Markdown and CSV export from a disposable Notion project. Include a child page, database, image, non-image attachment and a link. Verify exports omit private feedback. Use controlled mailboxes to check delivery, recipient selection, previews and link destinations.

### Evidence for sign-off

Use one row per criterion. For example, #61.3 is the third checkbox in [issue 61](https://github.com/WEELO-Factory/wp-mem/issues/61). Record the build, role, steps, result and a redacted screenshot, trace or other reproducible evidence. Keep private notes, credentials and invitation tokens out of the report. The worksheet leaves observation and sign-off fields blank.

For the hosted agent pass, follow the [WordPress.com MCP feature index](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md#feature-index). Check read and write discovery separately. Run authorized actions on test content, verify the resulting state in WordPress and repeat the relevant denial as a restricted account. Record discovery and execution separately. This is a separate project requirement outside the 195 issue checkboxes.

At collection time all 73 original issues were closed as completed, with **0 of 195 checkboxes marked** and no parity sign-offs. The [dashboard rules](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/scripts/parity/model.mjs#L53-L68) require completed issues and checklists, passing linked tests without failures or skips and the `parity:verified` label. Leave unobserved checks open. Use `parity:gap` only for a demonstrated mismatch. This audit changed no issue, label or dashboard entry.

## What ran

The baseline was a clean export of tag `0.0.6` at `df5e26eb83ceac39272f92984b576d5d59625272`, using its committed plugin assets. The tests used disposable WordPress 7.2 installations with SQLite Database Integration 3.2.1, Node.js 26.15.0, PHP 8.6.0 and Playwright 1.66.0. Every browser case used an isolated database and uploads directory. No hosted site, real inbox or live Notion workspace was used.

| Local run | Result | Scope |
| --- | --- | --- |
| [Node unit and parity tests](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/README.md) | 355 passed, 0 skipped | 297 tagged to these 73 features, 51 other roadmap tests and 7 tracker tests |
| [Chromium](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/README.md) | 177 passed, 0 skipped or flaky | 2–5 cases per feature on real WordPress, four workers |
| [WordPress Abilities REST](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/runner.php) | 5,378 assertions passed | 110 abilities mapped to all 73 features |
| [Local MCP adapter](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/run.mjs) | 6,569 assertions passed | The same 110 abilities through adapter 0.7.4 |

REST and MCP run many of the same scenarios. Each acceptance criterion counts once in this audit, regardless of how many tests exercise it. The [feature index checks](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/coverage.mjs) require successful calls and an up-to-date mapping. The [browser coverage check](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/coverage.mjs) verifies issue coverage and distinct runnable titles. The assessment above also examined the fixtures, actions and assertions against each original checklist item.

### Reproduce locally

From the release source, with the [browser prerequisites](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/README.md#run-locally) installed, run the following.

```sh
npm --prefix tests/e2e ci --ignore-scripts --no-audit --no-fund
npm --prefix tests/e2e run coverage
node --test tests/*.test.mjs scripts/parity/*.test.mjs
node tests/abilities/run.mjs
node tests/abilities/run.mjs --mcp
npm --prefix tests/e2e test -- --workers=4
```

The worksheet preserves the original issue wording, issue update times and the pinned test sources. Feature-level test counts and mapped abilities repeat on each criterion for filtering. Count each feature only once when aggregating those columns.
