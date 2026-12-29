# wp-mem development

## Contributing

We welcome contributions from humans, humans working with AI agents, and AI agents working on their own. We’re excited to see AI-generated code.

Send us a **pull request or a prompt**. Keep it small, solve one problem well, and tell us how to check the result. We’ll reject slop and contributions with an overly broad or unclear scope.

[Project board](https://github.com/orgs/WEELO-Factory/projects/1) · [Contribution standards](AGENTS.md)

For a prompt, describe the problem, the result you expect and how to verify it. For a pull request, target `main`, link the relevant issue and report what passed, failed or remains unverified.

## What every change needs

- **Build on WordPress core.** Start with native content types, metadata, revisions, capabilities and the block editor. Compose WordPress components, DataViews and DataForm first. For every extension, explain in the issue or PR which core option you tried, where it falls short and why the proposed addition is the smallest one that works.
- **Make every feature accessible through WordPress.com MCP.** Describe how an agent discovers and completes the task. Reuse an existing ability or [register one](includes/abilities.php). Apply the same permissions as the UI to each object, including search results and exports. Update the [feature index](docs/wordpress-com-mcp.md#feature-index).
- **Test every feature and bug fix.** Include unit and end-to-end coverage for success, failure and permission boundaries. For a fix, reproduce the bug with a regression test first. Prefix roadmap test names with the original issue number, such as `#4 `.

## Work on an issue

Check for an existing issue or pull request first. New issues start in **Backlog**. Agents pick up work from **Todo** or follow a specific request from Paolo. Follow the [board rules](AGENTS.md#choose-work-from-todo) for approvals, moves and ownership. Leave implementation of issues labeled `samwise` to Samwise.

Before implementation, move the card from **Todo** to **In Progress** and verify the change. Keep **Next step** current during implementation and review. Reread the card before writing and verify each update. Leave both fields to QA while a claim is active or paused.

Push the branch, open a PR against `main` and resolve conflicts and failing checks. Agents hand the PR to Paolo ready to merge unless he asks them to go further.

## Build and test locally

Use Node.js 22.13+, npm, PHP CLI 8.1+ with DOM, GD, mbstring, PDO SQLite and ZIP, Composer, curl and unzip. Run these commands from the repository root.

```sh
npm --prefix scripts/dataviews ci --ignore-scripts
npm --prefix tests/integration ci --ignore-scripts
npm --prefix tests/e2e ci --ignore-scripts
(cd tests/e2e && npx playwright install --only-shell chromium)
composer install
```

Rebuild after editing workspace sources. Commit any changed bundles under `assets/admin/`. CI rebuilds them and checks for differences.

```sh
npm --prefix scripts/dataviews run build
npm --prefix scripts/dataviews run lint
npm --prefix scripts/dataviews run typecheck
composer lint
node --test tests/*.test.mjs scripts/parity/*.test.mjs
npm --prefix tests/integration test
node tests/integration/live.mjs
node tests/integration/php.mjs
npm --prefix tests/e2e run coverage
node tests/abilities/run.mjs
node tests/abilities/run.mjs --mcp
npm --prefix tests/e2e test
```

The [browser tests](tests/e2e/README.md#run-locally) exercise the UI in Chromium against disposable WordPress sites. The [REST and MCP suites](docs/wordpress-com-mcp.md#verify-the-integration) check discovery, execution, resulting state and denied access. Report local adapter results separately from any live WordPress.com checks.

`composer lint` runs `php -l` on `wp-mem.php`, `includes/`, `scripts/`, and `tests/`, checks `phpcs:ignore` reasons, runs PHPCS, and analyses `wp-mem.php`, `includes/`, `scripts/`, and `tests/` with PHPStan Level 5.

See the workflows for [integration, browser and Blue Finch checks](.github/workflows/e2e.yml), [JavaScript lint and type checking](.github/workflows/js-lint.yml) and [PHP lint](.github/workflows/php-lint.yml). Biome lints `src/`, `scripts/` and `tests/`. TypeScript `checkJs` covers `src/**/*.mjs` and `src/admin/*.jsx`.

## Verify merged work

The [QA coordinator](AGENTS.md#run-qa) owns the **Needs QA** queue, including `samwise` issues. Only that session updates QA status and notes. Follow the linked procedure to claim, pause or resume a check. Record evidence on the issue before closing it and verifying **Done**.

If a check fails, keep the issue open and include reproduction steps. Return `samwise` issues to **Backlog** with the label intact and other issues to **Todo**.

## Release checklist

Check existing release PRs, tags and GitHub releases first. Resume the requested version at the first unfinished step. If an existing tag points to the wrong commit or a published ZIP differs from the tagged files, stop and report the mismatch without replacing either.

1. **Prepare and merge the version PR.** For a new release, increment the patch number unless Paolo specifies a version. Branch from `main` as `release/<version>`. Update both the plugin header and `WP_MEM_VERSION` in [wp-mem.php](wp-mem.php). [Build and test](#build-and-test-locally), then open the version PR against `main`. When Paolo requests a release, merge the version PR yourself as soon as checks pass and conflicts and review findings are resolved, unless he asks to handle the merge.
2. **Tag the merge.** Confirm the PR’s merge commit is on `origin/main` and reports the intended version. If its files differ from the tested tree, rebuild and retest that commit. Push an annotated tag such as `0.0.18` on the merge commit, even if `main` has advanced.
3. **Package and test.** Build `wp-mem.zip` from the tag using [`.deployignore`](.deployignore). Put the plugin under a single `wp-mem/` directory, with `wp-mem.php` directly inside. Compare the archive contents with the tagged files. Test a fresh install and an upgrade from the previous release ZIP through WordPress.
4. **Publish.** Verify that the remote tag resolves to the tested commit and that the current `deploy` branch, if present, can fast-forward to it. Attach the tested ZIP and release notes to the draft before publishing it as a stable GitHub release. Include user-facing changes, installation and upgrade guidance, and a comparison with the previous version.
5. **Verify.** Download the published ZIP and compare it with the tested package. Confirm the [deployment workflow](.github/workflows/deploy.yml) succeeded and the live `refs/heads/deploy` on `origin` matches the tag’s commit. Report any failure. A branch check alone cannot confirm the installed version on a WordPress.com site.

## WordPress.com deployments

Publishing a stable GitHub release or promoting a pre-release advances `deploy` to the tagged commit. Pushes to `main`, tags alone, drafts and pre-releases leave it unchanged. The [release workflow](.github/workflows/deploy.yml) only allows fast-forward updates.

The first stable release creates `deploy`. In [WordPress.com GitHub Deployments](https://wordpress.com/support/github-deployments/), select that branch, choose **Simple** mode, enable **Automatic deployments** and set the destination to `/wp-content/plugins/wp-mem`. Trigger the first deployment manually if the release is already on the branch. [`.deployignore`](.deployignore) excludes development files and `src/` sources, shipping the compiled bundles under `assets/`.

## Notion parity

**[Open the live dashboard](https://github.com/WEELO-Factory/wp-mem/blob/parity/README.md)** · [Download the searchable version](https://github.com/WEELO-Factory/wp-mem/raw/refs/heads/parity/index.html) · [Roadmap](https://github.com/orgs/WEELO-Factory/projects/1) · [Feature catalog](FEATURES.md)

The [workflow](https://github.com/WEELO-Factory/wp-mem/actions/workflows/parity.yml) reads the catalog, checks GitHub issues and runs the roadmap tests after pushes to `main` and changes to issues. It publishes the results to the [parity branch](https://github.com/WEELO-Factory/wp-mem/tree/parity). Refresh the GitHub page to see the latest run. The downloadable HTML works offline and shows the data from the time of download.

The launch view combines user-facing must-haves with settings marked **Launch**. Each Notion card counts once. WordPress core ratings describe the original baseline. The status column tracks wp-mem against the scope defined for that card.

## Update parity

1. Open a feature’s issue from the dashboard. For an untracked feature, **Create issue** opens a draft with its Notion link. Keep that link in the body so the dashboard can match the feature even if the issue title changes. Follow the [project workflow](AGENTS.md#choose-work-from-todo) when filing or picking up an issue.
2. Run the workflow in WordPress and compare it with Notion. Check off the **Acceptance criteria** or **Verification** tasks as you go. Record the comparison and any limitations in the issue.
3. For a confirmed match, add `parity:verified`. If the feature falls short, use `parity:gap` and remove the sign-off. Remove the gap label when the difference is resolved. Leave issue closure to the [QA coordinator](AGENTS.md#run-qa).

The dashboard computes the statuses below from linked issues and tests. Its **Needs QA** means a closed issue lacks parity evidence. The board’s **Needs QA** column holds work awaiting verification.

| Status | Evidence |
| --- | --- |
| Verified | Every linked issue is completed and signed off, has a fully checked checklist and passes at least one linked unit test with no failures or skips. |
| Needs QA | The work is closed and some evidence is still missing. |
| Open | At least one linked issue is open. |
| Gap | A linked test failed or an issue has the gap label. This takes priority over every other status. |
| Untracked | No active issue links to this feature. Issues closed as duplicates or as not planned are excluded. |

[Test names](tests/README.md) start with the GitHub issue number, for example `#4 `. The dashboard counts each test once per scope. The full suite includes WordPress admin work outside the Notion catalog.

## Refresh locally

With Node.js 22+, PHP CLI 8.1+ and GitHub CLI signed in to this repository, run the following from the repository root.

```sh
node --test scripts/parity/*.test.mjs
node scripts/parity/build.mjs
```

Open `.git/parity/index.html` in a browser. Use the scope tabs for launch or priority, the chart legends to filter the feature list and a feature row to inspect its sources, checks and issues. To refresh GitHub directly, run **Notion parity** from Actions on `main`.
