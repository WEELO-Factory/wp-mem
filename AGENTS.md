# Working on wp-mem

## Choose work from Todo

Use the **Status** field on the [WEELO-Factory project](https://github.com/orgs/WEELO-Factory/projects/1). Leave implementation of issues labeled `samwise` to Samwise in **Backlog**, **Todo** and **In Progress**.

1. **Paolo moves an issue to Todo.** At the next roadmap check, review the whole **Todo** column, including previously seen cards. Start approved work without waiting for another request. Avoid duplicating active work or an existing PR. Leave unrequested **Backlog** items alone.
2. **Paolo requests specific work.** You may create any issues needed for that request and move all issues in scope between lanes, including from **Backlog** to **Todo**, without further approval. If Paolo only asks you to file an issue, leave it in **Backlog**.

For both routes, implement and test the change, push the branch and open a PR against `main`. Resolve conflicts and failing checks, then hand the PR to Paolo **ready to merge**. Stop there unless Paolo asks you to go further.

Read back each board change. During implementation and review, keep **Next step** current. Reread the card before writing and leave **Status** and **Next step** to QA while a check is claimed or paused.

- **Backlog** is where every new issue starts. Check for duplicates, file the issue in `WEELO-Factory/wp-mem`, add it to the project and verify its status is **Backlog**.
- **In Progress** is for active work. Before starting implementation, move the issue from **Todo** to **In Progress** and verify the new status on the board. Keep it there while you work on it.

## Run QA

Test every issue in **Needs QA**, including those labeled `samwise`. Keep the label. Use one coordinating session for the board and queue overlapping QA requests there. Only that session writes QA updates. It tests each issue itself or assigns one tester at a time.

1. **Check ownership.** Pick up new checks only from **Needs QA**. In both **Needs QA** and **In Progress**, inspect **Next step** for `QA in progress` claims. Check the named tester’s run. Skip active runs and flag unknown ones for review. Resume unfinished work only after confirming the old run ended. This applies to `samwise` checks too.
2. **Claim or resume.** Reread the issue and card. Preserve the PR, remaining check and notes in **Next step**. Add or replace only the claim prefix with `QA in progress | tester | unique run ID`. Verify it, move the card to **In Progress** if needed, then reread both fields. Verify the status and exact claim before testing and before each further write. Stop on any mismatch. Start with the recorded remaining check.
3. **Pause.** Save the remaining check under the same claim and verify it. Move the card to **Needs QA** and verify the move before removing only the claim prefix. If the move fails or is uncertain, keep the claim and reread the card.
4. **Finish.** Record the evidence on the issue. Replace the claim with the outcome in **Next step** only after verifying the destination below.

- If it passes, close the issue as completed, then verify **Done** on the board.
- If it needs work, keep it open and include reproduction steps. Return `samwise` issues to **Backlog** for Samwise to fix. Return other issues to **Todo**.

## Build on WordPress core

Use core primitives and components wherever possible. Start with posts, metadata, revisions, capabilities and the block editor. For UI, compose WordPress components, icons, DataViews and DataForm using their existing props and styles.

Justify every extension in the issue or pull request. Name the core option you tried, the requirement it cannot meet and the smallest addition that closes the gap. See the [workspace UI guidance](docs/wp-admin.md#ui-development) and [database index rationale](docs/databases.md#why-one-sql-table) for examples.

## Make every feature accessible through WordPress.com MCP

For each new feature, describe how an agent can discover and complete the same task through WordPress.com MCP. Reuse an existing WordPress ability when it covers the workflow. Otherwise register the missing operations in [includes/abilities/](includes/abilities/) with [`wp_mem_mcp_register()`](includes/abilities.php).

Use the same underlying WordPress operations and permission checks as the UI. Enforce access on each object, including in search results and exports. Keep the [MCP feature index](docs/wordpress-com-mcp.md#feature-index) in sync. A feature is incomplete until an authorized agent can perform it through WordPress.com MCP.

## Test every change in behavior

Every feature and bug fix needs **both unit and end-to-end tests**. Cover the expected result, failure cases and relevant permission boundaries. For a bug, reproduce the failure in a regression test and confirm the fix.

- Add [unit tests](tests/README.md) for the underlying behavior. Prefix roadmap test names with the original feature issue number, such as `#4 `.
- Exercise the user workflow in [Chromium against WordPress](tests/e2e/README.md#run-locally). [Rebuild the assets](docs/databases.md#build-and-verify) first when workspace sources change.
- Exercise the agent workflow through [WordPress Abilities REST and MCP](docs/wordpress-com-mcp.md#verify-the-integration). Check discovery, execution and the resulting state. Test denied access too.

Run the [CI checks](.github/workflows/e2e.yml) and report what passed, failed or remains unverified. Distinguish local adapter tests from live WordPress.com verification.
