# wp-mem

A private WordPress workspace for writing, organizing posts and pages, and tracking projects. [Download the latest release](https://github.com/p3ob7o/wp-mem/releases/latest) or [read the workspace guide](docs/wp-admin.md).

**Before activating or upgrading this build, back up your database.** Existing published and scheduled posts and pages become private, with exceptions for a public static homepage and deliberate public choices. [Review the migration and access rules](docs/wp-admin.md#before-activating-or-upgrading).

Read [Database views, storage and upgrades](docs/databases.md) for the WordPress DataViews integration and index recovery steps.

## WordPress.com MCP

[Connect an MCP client and explore the feature index](docs/wordpress-com-mcp.md) to work with documents, databases and collaborators through the site’s WordPress abilities.

## WordPress.com deployments

Publishing a stable GitHub release or promoting a pre-release advances `deploy` to the tagged commit. Pushes to `main`, tags alone, drafts and pre-releases leave it unchanged. The [release workflow](.github/workflows/deploy.yml) only allows fast-forward updates.

The first stable release creates `deploy`. In [WordPress.com GitHub Deployments](https://wordpress.com/support/github-deployments/), select that branch, choose **Simple** mode, enable **Automatic deployments** and set the destination to `/wp-content/plugins/wp-mem`. Trigger the first deployment manually if the release is already on the branch. [`.deployignore`](.deployignore) excludes development files and keeps the live editor's modules in `src/`.

## Notion parity

**[Open the live dashboard](https://github.com/p3ob7o/wp-mem/blob/parity/README.md)** · [Download the searchable version](https://github.com/p3ob7o/wp-mem/raw/refs/heads/parity/index.html) · [Roadmap](https://github.com/users/p3ob7o/projects/3) · [Feature catalog](FEATURES.md)

The [workflow](https://github.com/p3ob7o/wp-mem/actions/workflows/parity.yml) reads the catalog, checks GitHub issues and runs the roadmap tests after pushes to `main` and changes to issues. It publishes the results to the [parity branch](https://github.com/p3ob7o/wp-mem/tree/parity). Refresh the GitHub page to see the latest run. The downloadable HTML works offline and shows the data from the time of download.

The launch view combines user-facing must-haves with settings marked **Launch**. Each Notion card counts once. WordPress core ratings describe the original baseline. The status column tracks wp-mem against the scope defined for that card.

## Update parity

1. Open a feature’s issue from the dashboard. For an untracked feature, **Create issue** opens a draft with its Notion link. Keep that link in the body so the dashboard can match the feature even if the issue title changes.
2. Run the workflow in WordPress and compare it with Notion. Check off the **Acceptance criteria** or **Verification** tasks as you go. Record the comparison and any limitations in the issue.
3. For a confirmed match, add `parity:verified` and close the issue as completed. If the feature falls short, use `parity:gap` and remove the sign-off. Remove the gap label when the difference is resolved.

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
