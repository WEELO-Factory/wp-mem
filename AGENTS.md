# Working on wp-mem

## Choose work from Todo

Use the **Status** field on the [WEELO-Factory project](https://github.com/orgs/WEELO-Factory/projects/1). Leave implementation of issues labeled `samwise` to Samwise in **Backlog**, **Todo** and **In Progress**.

1. **Paolo moves an issue to Todo.** At the next roadmap check, review the whole **Todo** column, including previously seen cards. Start approved work without waiting for another request. Avoid duplicating active work or an existing PR. Leave unrequested **Backlog** items alone.
2. **Paolo requests specific work.** You may create any issues needed for that request and move all issues in scope between lanes, including from **Backlog** to **Todo**, without further approval. If Paolo only asks you to file an issue, leave it in **Backlog**.

For both routes, implement and test the change, push the branch and open a PR against `main`. Resolve conflicts and failing checks, then hand the PR to Paolo **ready to merge**. Stop there unless Paolo asks you to go further.

Read back each board change and keep **Next step** current during implementation and review.

- **Backlog** is where every new issue starts. Check for duplicates, file the issue in `WEELO-Factory/wp-mem`, add it to the project and verify its status is **Backlog**.
- **In Progress** is for active work. Before starting implementation, move the issue from **Todo** to **In Progress** and verify the new status on the board. Keep it there while you work on it.

## Run QA

Include every issue in **Needs QA**, even if it has the `samwise` label. Keep the label. To claim a check, write `QA in progress` with the PR and specific check in **Next step**, then move the card to **In Progress** and verify the move. The tester still owns the check after the move.

On each QA pass, also look for **In Progress** cards marked `QA in progress`. Resume interrupted checks, including those labeled `samwise`. Skip checks another tester is running. If you pause, return the card to **Needs QA** and record the remaining check in **Next step**.

Record the result on the issue. Replace the QA marker in **Next step** once the card leaves **In Progress**.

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
