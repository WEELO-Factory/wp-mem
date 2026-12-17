# The wp-mem workspace

By default, the plugin opens a writing workspace when a signed-in reader visits the site dashboard. A quiet sidebar keeps the current document in context. The **WordPress admin** switch stays within reach even if the workspace fails to load.

## Choose the default dashboard

In WordPress admin, open **Settings → wp-mem**. Leave **Open wp-mem by default** on for the workspace or turn it off for the native WordPress dashboard. Choose **Save Changes**. You need the `manage_options` capability to change this setting.

The setting applies to your next visit to `/wp-admin/` and to people who have no saved preference on this site. Saving clears your own previous switch choice, including the switch you used to reach Settings. Other accounts keep their choices. Anyone can still switch dashboards. The public home page and direct admin links stay unchanged.

## What changes for the user

- The sidebar puts Search, Home, Inbox and page creation above collapsible sections for pages and databases. Use the sidebar button or Ctrl/⌘ + \ to collapse it.
- The top bar shows the path to the current page and contextual actions. The native block editor handles drafts, revisions and publishing.
- Press Ctrl/⌘ + K to find wp-mem pages in the WordPress command palette. The sidebar’s **Search** action also supports type, person and date filters. It handles the shortcut on WordPress versions without the command palette.
- On narrow screens the sidebar opens in a WordPress dialog. Escape closes it and returns focus to the opener.
- Switching to native admin remembers the choice for this account on this site. A return action reopens the workspace. A direct visit to `/wp-admin/index.php?wp_mem_native=1` bypasses the landing route without changing preferences.

## UI development

Use WordPress core components as shipped. Reach for `@wordpress/components` and `@wordpress/icons` first, and let WordPress supply the theme, sizing, interaction states and accessibility behavior. Use core props and composition before adding CSS or a new control. When a workflow needs a custom layout, document the gap and keep the controls inside it native.

The workspace uses the host’s `wp.element` and `wp.components`. The settings toggle uses `ToggleControl` with a standard checkbox fallback. The dashboard switch uses a signed WordPress form so users can always reach the native dashboard, even if scripts fail.

The page hierarchy, embedded editor, board lanes and calendar grid need their own layout. Keep those rules in `assets/admin/frame.css` and use WordPress design tokens where available. See [Databases](databases.md) for DataViews, DataForm and support for earlier WordPress releases.

## Integration boundaries

1. Register a plugin screen with [add_menu_page](https://developer.wordpress.org/reference/functions/add_menu_page/). Handle ordinary dashboard visits on [load-index.php](https://developer.wordpress.org/reference/hooks/load-pagenow/). Preserve direct URLs, forms, AJAX, REST, cron, login, network admin and all other admin screens.
2. Scope [scripts and styles](https://developer.wordpress.org/reference/hooks/admin_enqueue_scripts/) to the workspace and explicitly embedded editor. Deactivation must restore the original dashboard without modifying core files, roles, the theme or saved navigation menus.
3. Post signed mode changes through WordPress. Store [per-site user options](https://developer.wordpress.org/reference/functions/update_user_option/) and derive safe destinations locally. Hiding navigation is a presentation choice. Enforce object permissions again on every read, search result and write.
4. Keep presentation and state transitions separate. WordPress owns content, identity, capabilities and persistence. Individual JavaScript modules calculate view state from supplied records and user actions. Integration tests must also exercise real hooks and persistence.
5. Build each feature in a separate PR. The existing roadmap tests form the shared baseline. Keep changes to administration, page navigation, commands, databases, collaboration and transfer independently reviewable.

## Automated checks

Run `node --test tests/*.test.mjs` with Node.js 22+ and PHP CLI 8.1+. Each issue lists the command to run its own cases. Run `php tests/integration/settings.php /path/to/wordpress` to check the WordPress hooks, dashboard switches, permissions and site defaults. Pass an unpacked copy of WordPress. The harness uses the real hook dispatcher with in-memory settings and redirect capture. It never loads site configuration or connects to a database.

The plugin ships compiled scripts. After editing the workspace, rebuild both bundles and run the integration checks from the repository root with Node.js 22.13 or newer.

```sh
npm --prefix scripts/dataviews ci --ignore-scripts
npm --prefix scripts/dataviews run build
npm --prefix tests/integration ci --ignore-scripts
npm --prefix tests/integration test
node tests/integration/live.mjs
```

The DOM check mounts the compiled workspace with WordPress components and simulated REST responses. It covers navigation, dialogs, keyboard focus, the editor handoff, unsaved changes and the dashboard toggle. The live editing check covers concurrent typing, retries, conflicts and revoked access.

## Verification before deployment

Start with two accounts on the same site, one editor and one reader. Check each landing route, a direct Plugins URL, the no-script escape and the two-way preference. Create a draft, move between nested pages, edit and publish, then use a phone-sized viewport and the keyboard to reopen it. Verify the reader cannot discover a private title through search, breadcrumbs, recents, counts or a direct request. Revoke a grant and check an already-open session. Test deactivation with the workspace mode selected.

Each linked issue records its own automated checks. The browser and WordPress integration checks above are separate from the unit suite.

## Delivery order

- [#78 · Open the wp-mem workspace from the dashboard](https://github.com/p3ob7o/wp-mem/issues/78) · 5 tests
- [#79 · Switch between the workspace and native WordPress](https://github.com/p3ob7o/wp-mem/issues/79) · 5 tests
- [#80 · Build a Notion-style workspace frame and sidebar](https://github.com/p3ob7o/wp-mem/issues/80) · 3 tests
- [#81 · Connect sidebar navigation to accessible WordPress pages](https://github.com/p3ob7o/wp-mem/issues/81) · 4 tests
- [#82 · Read, create and edit pages inside the workspace](https://github.com/p3ob7o/wp-mem/issues/82) · 5 tests
- [#83 · Connect search, quick capture and inbox to the sidebar](https://github.com/p3ob7o/wp-mem/issues/83) · 5 tests
- [#84 · Support narrow screens, keyboard navigation and high contrast](https://github.com/p3ob7o/wp-mem/issues/84) · 4 tests
- [#85 · Open databases and task views from the workspace](https://github.com/p3ob7o/wp-mem/issues/85) · 5 tests
- [#86 · Bring sharing, discussions and live presence into the page header](https://github.com/p3ob7o/wp-mem/issues/86) · 4 tests
- [#87 · Expose import, export and recovery in workspace menus](https://github.com/p3ob7o/wp-mem/issues/87) · 5 tests
