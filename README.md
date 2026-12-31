# wp-mem

wp-mem is an open source alternative to Notion. It's a WordPress plugin that turns your site into a private workspace for you, your colleagues and your AI agents.

If you have already documented a project, you shouldn't have to explain it all over again every time you start a new conversation with an agent.

You can ask the agent to read the project page and, when you are done, to update it with what you decided and why. That way, the next person to pick up the work (quite possibly you) doesn't have to go through your chat history.

You own the data. Your pages, databases and discussions live on your WordPress site, which you can move to another host. You can also export individual pages as Markdown or HTML, and databases or saved views as CSV.

[Try wp-mem in WordPress Playground](https://playground.wordpress.net/?plugin=https://github.com/WEELO-Factory/wp-mem/releases/latest/download/wp-mem.zip). You don't need a site of your own.

## Get started

> [!WARNING]
> wp-mem is in early development. Don't use it for critical data. Try it on a separate site with data you can afford to lose. Keep backups outside wp-mem.

You'll need WordPress 6.9 or later, PHP 8.1 or later and permission to install plugins. You can host the site yourself or use [WordPress.com Personal](https://wordpress.com/pricing/) ($4/month, billed annually).

**Back up your database before activating or upgrading wp-mem.** The plugin makes published and scheduled posts and pages private, which cancels existing publication schedules. [Deactivating it won't undo those changes](docs/wp-admin.md#before-activating-or-upgrading).

Your public static homepage and anything you explicitly made public in wp-mem stay public. Schedules you set in wp-mem survive reactivation.

1. Check the [release log](CHANGELOG.md) for upgrade notes and download `wp-mem.zip` from the [latest release](https://github.com/WEELO-Factory/wp-mem/releases/latest).
2. In WordPress, go to **Plugins → Add New Plugin → Upload Plugin**. Upload the ZIP and activate wp-mem.
3. Visit your homepage while signed in. Create a page or [set up a database](docs/databases.md) to track tasks.

The [workspace guide](docs/wp-admin.md) covers sharing, publishing and access to the WordPress dashboard. Before uploading files, check [who can open them](docs/wp-admin.md#protect-private-files).

## Connect your agents

Agents connect through the WordPress.com Model Context Protocol (MCP) server. You'll need WordPress 6.9 or later and wp-mem 0.0.6 or later. If you host your own site, connect it through Jetpack.

[Connect an MCP client](docs/wordpress-com-mcp.md#connect-a-site) that supports tools published by your site (some only support a fixed list). You choose [which tools to enable](docs/wordpress-com-mcp.md#feature-index). Your agent can only do what its WordPress account allows.

Try [creating a private page](docs/wordpress-com-mcp.md#try-a-private-document) with your agent.

## Contributing

[Send us a prompt or a pull request](DEVELOPMENT.md). Tell us what you are trying to do and how we'll know it works.

## License

Like [WordPress](https://wordpress.org/about/license/), wp-mem is free software licensed under the [GNU General Public License, version 2 or later](https://www.gnu.org/licenses/old-licenses/gpl-2.0.html) (`GPL-2.0-or-later`).
