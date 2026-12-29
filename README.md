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

Connect your agents through the WordPress.com Model Context Protocol (MCP) server. Choose a client that supports tools published by your site. Some clients offer only a curated set of tools. You control which tools to enable, and each agent works within the permissions of its connected WordPress account.

The wp-mem abilities are included starting with **version 0.0.6**. Use WordPress 6.9 or later on WordPress.com or a self-hosted site connected through Jetpack.

[Connect an MCP client](docs/wordpress-com-mcp.md#connect-a-site), then [try creating a private document](docs/wordpress-com-mcp.md#try-a-private-document). The [feature index](docs/wordpress-com-mcp.md#feature-index) lists the tools for each task.

## [CONTRIBUTING](DEVELOPMENT.md)

## License

Like [WordPress](https://wordpress.org/about/license/), wp-mem is free software licensed under the [GNU General Public License, version 2 or later](https://www.gnu.org/licenses/old-licenses/gpl-2.0.html) (`GPL-2.0-or-later`).
