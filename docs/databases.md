# Databases in wp-mem

Open **Databases** in the workspace and create a database. Choose a named view from the sidebar or the tabs. Each row, card and calendar entry opens the same record in the WordPress block editor.

## How views work

On WordPress 7.2, table, list and gallery use WordPress DataViews. Choose **Layout** to change your own presentation. **Reset view** clears personal changes. The **Saved layout** selector changes the named view for everyone who can see it. Use **Add view** to create a private view or, with edit permission, a shared one. WordPress Views stores presentation changes in the current user's site preferences, scoped to the database, schema version, saved view and layout. Search and page position are temporary.

Use **New record** or the row action **Edit properties** to open a DataForm generated from the database schema. The same property definitions drive the table columns. Inline edits, template defaults, relation choices, optimistic revision checks and the **Copy record links** bulk action work with the original WordPress post IDs. The WordPress entity registry exposes a read-only database name and an **Open in wp-mem** action. Database-specific properties are delivered with the permission-checked database response.

Boards and calendars reuse DataViews search, filter and view controls. Advanced filters support additional operations such as “is me”, empty values and links to records. Earlier WordPress releases retain the original table, list, board, calendar and property controls.

## Why one SQL table

WordPress stores a database as a non-public `wp_mem_db` post and each record as a non-public `wp_mem_record` post. The post owns its title, author, block content, revisions and trash lifecycle. Database metadata holds the schema, schema version, templates, presets and named views. Record metadata holds database membership (`_wp_mem_db`) and the authoritative property values (`_wp_mem_fields`).

The property map is serialized. A normal postmeta index cannot answer “priority above 10, ordered numerically” or “linked to record 317” inside that map. The previous implementation loaded and formatted every record in PHP before sorting and slicing it.

wp-mem creates one rebuildable table per site, named `{$wpdb->prefix}wp_mem_values`. Its primary key is `(record_id, field_key, slot)`. The database ID and field key lead two lookup indexes, one for text including ISO dates, the other for numbers including people, booleans and relation targets. A single property uses slot zero. Tags and relations use one slot per value. An empty field key marks membership even for a record with no properties. A separate relationship table would duplicate the same lookup and lifecycle.

One SQL query returns the matching record IDs in order, together with the status or date needed for boards and calendars. The post ID breaks ties. wp-mem keeps this list in memory and loads posts and metadata into WordPress caches in batches of 200. It checks each record's permissions, including the parent database and any grants, before counting or paging. Broad queries still require per-record permission checks. Substring searches can scan text.

- Table, list and gallery use one page of matching rows.
- A board pages each status independently, including unassigned cards.
- A calendar includes the entire visible Sunday-to-Saturday grid, including adjacent months. Undated records have their own pager.
- An export of a saved view includes all matching records across pages and months.

## Upgrade and recovery

Back up the site database before testing an upgrade. The first request by an administrator migrates existing record pages linked to a valid database. It changes the post type in place and preserves IDs, content, metadata, revisions and timestamps. Ordinary pages stay in Pages. Old public record permalinks stop working. Use workspace record links. Deactivation keeps the data and the index. To roll back to the page-based plugin, restore the pre-upgrade backup along with the old plugin.

The initial index build runs in batches of 100, continuing via WP-Cron. Record metadata changes refresh that record. Schema changes trigger a database-specific rebuild so default values stay correct. Permanent deletion removes index entries. While a rebuild is pending or the index is unavailable, reads fall back to post metadata. To request a site-wide rebuild on a site with WP-CLI, run the following from the WordPress root.

```sh
wp eval 'wp_mem_index_rebuild();'
wp cron event run wp_mem_reindex
```

WP-Cron continues any remaining batches. For multisite, pass the desired site URL to both commands with `--url`. Restoring a backup that omits the index table also requires clearing its installation marker with `wp option delete wp_mem_index_version` and loading the dashboard as an administrator to recreate it.

## Build and verify

The plugin includes the compiled assets. To rebuild with Node.js 22.13 or newer, run these commands from the repository root.

```sh
npm --prefix scripts/dataviews ci --ignore-scripts
npm --prefix scripts/dataviews run build
node --test tests/*.test.mjs
```

Run the following command to test the upgrade in disposable WordPress Playground with SQLite. The fixture creates 203 legacy records and an unrelated page before activating the plugin. It verifies that one ordered lookup spans two cache batches, with private records on both sides of the boundary. It also exercises the real REST routes, indexed and fallback queries, the 41-card pagination regression, schema and record conflicts, permissions, deletion and resumable rebuilds.

```sh
npx --yes @wp-playground/cli@latest run-blueprint --wp=7.2 \
  --mount="$PWD:/wordpress/wp-content/plugins/wp-mem" \
  --blueprint=tests/integration/records.json
```
