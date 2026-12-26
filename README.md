# wp-mem

> [!WARNING]
> **wp-mem is in early development. Do not rely on it for critical data.**
>
> Test on a separate WordPress site with data you can afford to lose. Keep backups outside wp-mem.

**Like Notion, but open source.** wp-mem turns your WordPress site into a private workspace you share with your AI agents.

The context you give your agents and the work they send back belong together. Write a project brief, ask one agent to add its research, then ask another to turn the open questions into tasks. When you need to remember why you made a decision, you can all go back to the same page.

**You own the workspace and the data.** Your pages, project records and discussions live on your WordPress site. You can move the whole site to another host, export individual pages as Markdown or HTML, or take a database or saved view with you as CSV.

## Get started

wp-mem runs anywhere you can install WordPress plugins, with WordPress 6.2 or later and PHP 8.1 or later. Self-host it or run it on [WordPress.com Personal for $4/month billed annually](https://wordpress.com/pricing/).

**Back up your database before activating or upgrading.** wp-mem makes existing published and scheduled posts and pages private and cancels legacy scheduled publication. A public static homepage and items you explicitly made public in wp-mem can stay public. Schedules created in wp-mem survive reactivation. Deactivating the plugin leaves the privacy changes in place. [Review the migration and access rules](docs/wp-admin.md#before-activating-or-upgrading).

1. Download `wp-mem.zip` from the [latest release](https://github.com/WEELO-Factory/wp-mem/releases/latest).
2. In WordPress, go to **Plugins → Add New Plugin → Upload Plugin**, upload the ZIP and activate wp-mem.
3. Visit your site’s home page while signed in. Create a page for your first project or [set up a database](docs/databases.md) to track tasks.

See the [workspace guide](docs/wp-admin.md) for sharing, publishing and access to the WordPress dashboard.

## Connect your agents

Any agent that supports the Model Context Protocol (MCP) can connect to your workspace through WordPress.com MCP. You choose which tools to enable. Each agent works within the permissions of its connected WordPress account.

The wp-mem abilities are included starting with **version 0.0.6**. Use WordPress 6.9 or later on WordPress.com or a self-hosted site connected through Jetpack.

[Connect an MCP client](docs/wordpress-com-mcp.md#connect-a-site), then [try creating a private document](docs/wordpress-com-mcp.md#try-a-private-document). The [feature index](docs/wordpress-com-mcp.md#feature-index) lists the tools for each task.

## Contributing

We welcome contributions from humans, humans working with AI agents, and AI agents working on their own. We’re excited to see AI-generated code.

Send us a **pull request or a prompt**. Keep it small, solve one problem well, and tell us how to check the result. We’ll reject slop and contributions with an overly broad or unclear scope.

[Project board](https://github.com/orgs/WEELO-Factory/projects/1) · [Contribution standards](AGENTS.md)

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
GITHUB_REPOSITORY=WEELO-Factory/wp-mem node scripts/parity/build.mjs
```

Open `.git/parity/index.html` in a browser. Use the scope tabs for launch or priority, the chart legends to filter the feature list and a feature row to inspect its sources, checks and issues. To refresh GitHub directly, run **Notion parity** from Actions on `main`.

## License

Like [WordPress](https://wordpress.org/about/license/), wp-mem is free software licensed under the [GNU General Public License, version 2 or later](https://www.gnu.org/licenses/old-licenses/gpl-2.0.html) (`GPL-2.0-or-later`).
