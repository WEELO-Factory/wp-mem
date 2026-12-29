# wp-mem

wp-mem is an open source WordPress plugin. It turns your site into a **private workspace for you and your AI agents**. If you've used Notion, you'll recognize the pages and databases.

> [!WARNING]
> wp-mem is in early development. **Don't rely on it for critical data.** Use a separate test site with data you can afford to lose. Keep backups outside wp-mem.

Say I'm organizing a workshop. I write a brief in wp-mem and ask an agent to add the quotes from two venues.

We pick the more expensive one. I add a line.

> It's the only venue we can all get to by train.

Six months later, I give a different agent the link to the brief and ask it to help me plan the next workshop.

That's the line I want it to read.

The brief, the quotes and the discussion all live on **your WordPress site**. You own the data. You can export a page as Markdown or HTML, download a database or saved view as CSV, or move the whole site to another host.

## Get started

You'll need WordPress 6.2 or later and PHP 8.1 or later. Host it yourself or choose a plan that supports plugins — [WordPress.com Personal](https://wordpress.com/pricing/) costs $4 a month, billed annually.

**Back up your database before activating or upgrading.** wp-mem makes published and scheduled posts and pages private and cancels existing publication schedules. [Deactivating wp-mem won't undo those changes](docs/wp-admin.md#before-activating-or-upgrading).

Your public static homepage and anything you explicitly made public in wp-mem stay public. Schedules you set in wp-mem survive reactivation.

1. Download `wp-mem.zip` from the [latest release](https://github.com/WEELO-Factory/wp-mem/releases/latest).
2. In WordPress, go to **Plugins → Add New Plugin → Upload Plugin**. Upload the ZIP and activate wp-mem.
3. Open your site's homepage while signed in. Write a project brief or [set up a database](docs/databases.md) to track tasks.

The [workspace guide](docs/wp-admin.md) covers sharing, publishing and access to the WordPress dashboard. Before you upload files, check [who can open them](docs/wp-admin.md#protect-private-files).

## Connect your agents

Your agents can work in wp-mem through the WordPress.com Model Context Protocol (MCP) server. You'll need wp-mem 0.0.6 or later and WordPress 6.9 or later. If you host your own site, connect it through Jetpack.

[Connect an MCP client](docs/wordpress-com-mcp.md#connect-a-site) that supports tools your site publishes. Some clients offer only a fixed list. You choose [which tools to enable](docs/wordpress-com-mcp.md#feature-index). Your agent can only do what its WordPress account allows.

[Create a private page](docs/wordpress-com-mcp.md#try-a-private-document) called *Workshop brief* and add the line about the train. Send the link and this question to another agent with access to the page.

> Based on the brief, what should we look for in a venue next time?

## Contributing

[Send us a prompt or a pull request](DEVELOPMENT.md). Either way, tell us what you're trying to do and how we'll know it works.

## License

Like [WordPress](https://wordpress.org/about/license/), wp-mem is free software licensed under the [GNU General Public License, version 2 or later](https://www.gnu.org/licenses/old-licenses/gpl-2.0.html) (`GPL-2.0-or-later`).
