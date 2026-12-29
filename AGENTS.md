# Working on wp-mem

## Choose work from Todo

Use the **Status** field on the [WEELO-Factory project](https://github.com/orgs/WEELO-Factory/projects/1). Leave implementation of issues labeled `samwise` to Samwise in **Backlog**, **Todo** and **In Progress**.

1. **Paolo moves an issue to Todo.** At the next roadmap check, review the whole **Todo** column, including previously seen cards. Start approved work without waiting for another request. Avoid duplicating active work or an existing PR. Leave unrequested **Backlog** items alone.
2. **Paolo requests specific work.** You may create any issues needed for that request and move all issues in scope between lanes, including from **Backlog** to **Todo**, without further approval. If Paolo only asks you to file an issue, leave it in **Backlog**.

For both routes, implement and test the change, push the branch and open a PR against `main`. Resolve conflicts and failing checks, then hand the PR to Paolo **ready to merge**. Stop there unless Paolo asks you to go further.

Read back each board change. During implementation and review, keep **Next step** current. Reread the card before writing. If **Next step** starts with `QA in progress` or `QA paused`, leave both **Status** and **Next step** to QA.

- **Backlog** is where every new issue starts. Check for duplicates, file the issue in `WEELO-Factory/wp-mem`, add it to the project and verify its status is **Backlog**.
- **In Progress** is for active work. Before starting implementation, move the issue from **Todo** to **In Progress** and verify the new status on the board. Keep it there while you work on it.

## Release wp-mem

When Paolo asks to **tag a new version** or **cut a release**, follow the [release checklist](DEVELOPMENT.md#release-checklist). This includes publishing the stable GitHub release with `wp-mem.zip` and verifying `deploy`. If he specifies a narrower scope such as “tag only”, a draft or a pre-release, stop at that step.

When Paolo requests a release, watch the version PR and merge it yourself as soon as it is ready, unless he asks to handle the merge. Resolve conflicts, failing checks and review findings first. Continue through publication and deployment verification without waiting for another request. For a stable release, report the release link, the ZIP download and the verified `deploy` commit.

## Clean up merged branches

After a PR merges into `main`, confirm that its head and base repositories and the fetch and push URLs for `origin` all point to `WEELO-Factory/wp-mem`. Skip fork PRs, protected branches and branches used by another open PR. Keep long-lived branches such as `main`, `deploy`, `parity` and `test-builds`.

Delete the PR’s source branch locally and on `origin` after verifying each copy separately. Its tip must be an ancestor of the latest `origin/main` or match the PR head SHA recorded at merge time, which covers squash and rebase merges. Keep any copy whose tip changes during cleanup or cannot be verified.

- **Local.** If the branch is checked out, switch to `main` or detach at the current commit only in a clean, idle worktree. Keep branches still in use or tracking another repository. Use the verified local SHA as the expected old value when deleting the ref.
- **Remote.** Read the live tip with `git ls-remote --heads origin "refs/heads/$branch"`. Use the verified SHA for that exact ref as `$sha` in `git push --force-with-lease="refs/heads/$branch:$sha" origin ":refs/heads/$branch"`. If the lease fails, leave the branch in place.

## Run QA

Test every issue in **Needs QA**, including those labeled `samwise`. Keep the label. Use one coordinating session for the board and queue overlapping QA requests there. Only that session writes QA updates. It tests each issue itself or assigns one tester at a time.

1. **Check ownership.** Read the issue and card. Start unclaimed checks only in **Needs QA**. For both `QA in progress` and `QA paused` in **Needs QA** or **In Progress**, confirm that the recorded coordinator run has ended and any assigned tester has stopped before resuming. Skip active runs. Flag claims with missing or unverifiable run details for review. This includes `samwise` checks.
2. **Prepare.** Preserve the PR, remaining check and notes in **Next step**. If the PR number or a concrete next check is missing, supply it from the change merged into `main` and the issue’s acceptance criteria. If either is unclear, flag the gap and leave the card unchanged.
3. **Claim or resume.** Immediately before writing, reread the issue and card. Compare the issue state, labels, **Status** and full **Next step** with the values used to check ownership. If anything changed, discard the edit and recheck ownership. Otherwise, add any missing details and set the prefix to `QA in progress | tester | unique coordinator run ID` in one edit. Verify the full note, move to **In Progress** if needed and reread both fields. Confirm the expected status and full note before testing and before each subsequent write. Stop on any mismatch. Continue from the recorded remaining check.
4. **Pause.** Stop testing. Save and verify the remaining check under the active claim. Move to **Needs QA** and verify the move. If the move fails or is uncertain, keep the claim and reread the card. Only after confirmation, change `QA in progress` to `QA paused`. Verify that the tester, run ID, PR, remaining check and notes are intact. The run retains ownership through this verification and until it ends.
5. **Finish.** Record the evidence on the issue. Replace the claim with the outcome in **Next step** only after verifying the destination below.

- If it passes, close the issue as completed, then verify **Done** on the board.
- If it needs work, keep it open and include reproduction steps. Return `samwise` issues to **Backlog** for Samwise to fix. Return other issues to **Todo**.

## Build on WordPress core

Use core primitives and components wherever possible. Start with posts, metadata, revisions, capabilities and the block editor. For UI, compose WordPress components, icons, DataViews and DataForm using their existing props and styles.

Justify every extension in the issue or pull request. Name the core option you tried, the requirement it cannot meet and the smallest addition that closes the gap. See the [workspace UI guidance](docs/wp-admin.md#ui-development) and [database index rationale](docs/databases.md#why-one-sql-table) for examples.

## Make every feature accessible through WordPress.com MCP

For each new feature, describe how an agent can discover and complete the same task through WordPress.com MCP. Reuse an existing WordPress ability when it covers the workflow. Otherwise register the missing operations in [includes/abilities/](includes/abilities/) with [`wp_mem_mcp_register()`](includes/abilities.php).

Use the same underlying WordPress operations and permission checks as the UI. Enforce access on each object, including in search results and exports. Keep the [MCP feature index](docs/wordpress-com-mcp.md#feature-index) aligned with registered abilities. A feature is incomplete until an authorized agent can perform it through WordPress.com MCP.

## Test every change in behavior

Every feature and bug fix needs **both unit and end-to-end tests**. Cover the expected result, failure cases and relevant permission boundaries. For a bug, reproduce the failure in a regression test and confirm the fix.

- Add [unit tests](tests/README.md) for the underlying behavior. Roadmap tests keep the `#N ` issue-number prefix.
- Exercise the user workflow in [Chromium against WordPress](tests/e2e/README.md#run-locally). [Rebuild the assets](docs/databases.md#build-and-verify) first when workspace sources change.
- Exercise the agent workflow through [WordPress Abilities REST and MCP](docs/wordpress-com-mcp.md#verify-the-integration). Check discovery, execution and the resulting state. Test denied access too.

Run the [CI checks](.github/workflows/e2e.yml) and report what passed, failed or remains unverified. Distinguish local adapter tests from live WordPress.com verification.
