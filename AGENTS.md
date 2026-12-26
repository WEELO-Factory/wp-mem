# Working on wp-mem

## Choose work from Todo

Use the **Status** field on the [WEELO-Factory project](https://github.com/orgs/WEELO-Factory/projects/1) to decide what to work on.

- **Backlog** is where every new issue starts. Check for duplicates, file the issue in `WEELO-Factory/wp-mem`, add it to the project and verify its status is **Backlog**.
- **When Paolo asks for specific work**, you may create any issues needed for that work and move them through the board as needed, including from **Backlog** to **Todo**, without asking again. Verify each status change. If Paolo only asks you to file an issue, leave it in **Backlog**.
- **Todo** is the queue for agents. When choosing work independently, pick up issues only from **Todo**. If the queue is empty, leave the backlog alone.
- **In Progress** is for active work. Before starting, move the issue from **Todo** to **In Progress** and verify the new status on the board. Keep it there while you work on it.

## Update the roadmap at each handoff

Read the live project **Status** before editing a card. Record one concrete **Next step** and verify the saved fields. The hourly T3 check catches missed updates, but the person or agent doing the work owns the handoff.

- **Pause** — Return approved, unfinished work to **Todo** with the blocker or next action. Keep active reviews in **In Progress**.
- **Merge** — For work awaiting QA, put `Covers #12, #34` on its own line in the PR body. Once the full change reaches `main`, move each covered issue to **Needs QA** with the PR number and a specific check. Leave the issue open.
- **QA** — Move an assigned check to **In Progress** while testing. Return paused checks to **Needs QA** and failed checks to **Todo** with a reproduction. Record the evidence and follow the [parity sign-off steps](README.md#update-parity) where applicable. Close accepted work as completed, then verify **Done**. Moving an open card to **Done** can close the issue.
- **Partial delivery** — When a distinct part passes, keep the evidence on the original issue and file the remaining work separately. Link both ways, retain the Notion feature link where applicable and keep the gap label on the unresolved issue. Verify **Backlog** first. Paolo has approved returning the remaining scope of an existing **Todo** item to **Todo**. Leave any new scope in **Backlog**. Close only the tested part.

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
